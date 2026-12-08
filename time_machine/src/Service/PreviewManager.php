<?php

namespace Drupal\time_machine\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Session\AccountProxyInterface;

/**
 * Coordinates isolated historical preview environments.
 */
class PreviewManager {

  public const STATUS_STARTING = 'starting';
  public const STATUS_READY = 'ready';
  public const STATUS_FAILED = 'failed';
  public const STATUS_STOPPED = 'stopped';

  public function __construct(
    protected Connection $database,
    protected ConfigFactoryInterface $configFactory,
    protected AccountProxyInterface $currentUser,
    protected TimeInterface $time,
    protected QueueFactory $queueFactory,
    protected SnapshotManager $snapshotManager,
    protected SnapshotVerifier $snapshotVerifier,
    protected PreviewApiClient $apiClient,
    protected AuditLogger $auditLogger,
  ) {}

  /**
   * Launches or reuses an isolated historical preview for a snapshot.
   *
   * @return array{ok: bool, preview?: array, reused?: bool, error?: string}
   */
  public function launchPreview(int $snapshotId): array {
    $snapshot = $this->snapshotManager->loadSnapshot($snapshotId);
    if (!$snapshot) {
      return ['ok' => FALSE, 'error' => 'Snapshot not found.'];
    }

    // Step 1: Verify snapshot integrity before provisioning.
    $verification = $this->snapshotVerifier->verify($snapshot);
    if (!$verification['valid']) {
      $error = 'Snapshot verification failed: ' . implode(' ', $verification['errors']);
      $this->auditLogger->log('preview', $snapshotId, 'failure', $error);
      return ['ok' => FALSE, 'error' => $error];
    }

    // Step 2: Reuse an existing running/starting preview if one exists.
    $existing = $this->getActivePreviewForSnapshot($snapshotId);
    if ($existing !== NULL) {
      return [
        'ok' => TRUE,
        'reused' => TRUE,
        'preview' => $existing,
      ];
    }

    // Step 3: Create preview record and dispatch signed request to service.
    $config = $this->configFactory->get('time_machine.settings');
    $now = $this->time->getCurrentTime();
    $ttlMinutes = max(5, (int) $config->get('preview_ttl_minutes'));
    $expires = $now + ($ttlMinutes * 60);

    $previewId = (int) $this->database->insert('time_machine_previews')
      ->fields([
        'snapshot_id' => $snapshotId,
        'environment_id' => '',
        'preview_url' => '',
        'status' => self::STATUS_STARTING,
        'status_message' => 'Provisioning isolated preview container...',
        'expires' => $expires,
        'created' => $now,
        'created_by' => (int) $this->currentUser->id(),
      ])
      ->execute();

    $response = $this->apiClient->createPreview([
      'preview_id' => $previewId,
      'snapshot_id' => $snapshotId,
      'snapshot_label' => (string) $snapshot->label(),
      'snapshot_date' => $snapshot->getSnapshotDate(),
      'manifest_uri' => $snapshot->getManifestUri(),
      'checksum' => $snapshot->getChecksum(),
      'domain_template' => (string) $config->get('preview_domain_template'),
      'expires_at' => $expires,
      'requested_by' => (int) $this->currentUser->id(),
    ]);

    if (empty($response['ok'])) {
      $error = (string) ($response['error'] ?? 'Failed to start preview environment.');
      $this->database->update('time_machine_previews')
        ->fields([
          'status' => self::STATUS_FAILED,
          'status_message' => mb_substr($error, 0, 500),
        ])
        ->condition('id', $previewId)
        ->execute();

      $this->auditLogger->log('preview', $snapshotId, 'failure', $error);
      return ['ok' => FALSE, 'error' => $error];
    }

    $environmentId = (string) ($response['environment_id'] ?? '');
    $previewUrl = (string) ($response['preview_url'] ?? '');
    $status = (string) ($response['status'] ?? self::STATUS_STARTING);
    $statusMessage = (string) ($response['status_message'] ?? 'Restoring snapshot in isolated container...');

    $this->database->update('time_machine_previews')
      ->fields([
        'environment_id' => $environmentId,
        'preview_url' => $previewUrl,
        'status' => $status,
        'status_message' => mb_substr($statusMessage, 0, 500),
      ])
      ->condition('id', $previewId)
      ->execute();

    if ($status === self::STATUS_STARTING) {
      $this->queueFactory->get('time_machine_preview_status')->createItem([
        'preview_id' => $previewId,
        'attempts' => 0,
      ]);
    }

    $this->auditLogger->log(
      'preview',
      $snapshotId,
      'success',
      sprintf('Launched preview #%d (env: %s).', $previewId, $environmentId)
    );

    return [
      'ok' => TRUE,
      'reused' => FALSE,
      'preview' => $this->loadPreview($previewId),
    ];
  }

  /**
   * Refreshes provisioning status from the external preview service.
   */
  public function refreshPreviewStatus(int $previewId): ?array {
    $preview = $this->loadPreview($previewId);
    if (!$preview || empty($preview['environment_id'])) {
      return $preview;
    }

    if (in_array($preview['status'], [self::STATUS_STOPPED, self::STATUS_FAILED], TRUE)) {
      return $preview;
    }

    $response = $this->apiClient->getPreviewStatus($preview['environment_id']);
    if (empty($response['ok'])) {
      return $preview;
    }

    $newStatus = (string) ($response['status'] ?? $preview['status']);
    $newUrl = (string) ($response['preview_url'] ?? $preview['preview_url']);
    $newMessage = (string) ($response['status_message'] ?? $preview['status_message']);

    $this->database->update('time_machine_previews')
      ->fields([
        'status' => $newStatus,
        'preview_url' => $newUrl,
        'status_message' => mb_substr($newMessage, 0, 500),
      ])
      ->condition('id', $previewId)
      ->execute();

    $updated = $this->loadPreview($previewId);
    if (is_array($updated)) {
      $updated['progress'] = (int) ($response['progress'] ?? ($newStatus === self::STATUS_READY ? 100 : 15));
    }
    return $updated;
  }

  /**
   * Stops an active preview environment and tears down its container.
   */
  public function stopPreview(int $previewId): bool {
    $preview = $this->loadPreview($previewId);
    if (!$preview) {
      return FALSE;
    }

    if (!empty($preview['environment_id'])) {
      $response = $this->apiClient->stopPreview($preview['environment_id']);
      if (empty($response['ok'])) {
        $this->auditLogger->log(
          'stop',
          (int) $preview['snapshot_id'],
          'failure',
          sprintf('Failed to stop preview #%d: %s', $previewId, $response['error'] ?? 'Unknown error')
        );
        return FALSE;
      }
    }

    $this->database->update('time_machine_previews')
      ->fields([
        'status' => self::STATUS_STOPPED,
        'status_message' => 'Preview environment stopped and removed.',
      ])
      ->condition('id', $previewId)
      ->execute();

    $this->auditLogger->log(
      'stop',
      (int) $preview['snapshot_id'],
      'success',
      sprintf('Stopped preview #%d (env: %s).', $previewId, $preview['environment_id'])
    );

    return TRUE;
  }

  /**
   * Cleans up expired preview environments.
   */
  public function cleanupExpiredPreviews(): int {
    $now = $this->time->getCurrentTime();
    $expired = $this->database->select('time_machine_previews', 'p')
      ->fields('p')
      ->condition('status', [self::STATUS_STARTING, self::STATUS_READY], 'IN')
      ->condition('expires', $now, '<')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);

    $cleaned = 0;
    foreach ($expired as $preview) {
      if (!empty($preview['environment_id'])) {
        $this->apiClient->stopPreview($preview['environment_id']);
      }
      $this->database->update('time_machine_previews')
        ->fields([
          'status' => self::STATUS_STOPPED,
          'status_message' => 'Expired and automatically removed.',
        ])
        ->condition('id', (int) $preview['id'])
        ->execute();

      $this->auditLogger->log(
        'cleanup',
        (int) $preview['snapshot_id'],
        'success',
        sprintf('Auto-cleaned expired preview #%d.', (int) $preview['id']),
        0
      );
      $cleaned++;
    }

    return $cleaned;
  }

  /**
   * Loads a preview record by ID.
   */
  public function loadPreview(int $previewId): ?array {
    $row = $this->database->select('time_machine_previews', 'p')
      ->fields('p')
      ->condition('id', $previewId)
      ->execute()
      ->fetchAssoc();

    return is_array($row) ? $row : NULL;
  }

  /**
   * Returns an active (starting/ready, unexpired) preview for a snapshot.
   */
  public function getActivePreviewForSnapshot(int $snapshotId): ?array {
    $now = $this->time->getCurrentTime();
    $row = $this->database->select('time_machine_previews', 'p')
      ->fields('p')
      ->condition('snapshot_id', $snapshotId)
      ->condition('status', [self::STATUS_STARTING, self::STATUS_READY], 'IN')
      ->condition('expires', $now, '>=')
      ->orderBy('id', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();

    return is_array($row) ? $row : NULL;
  }

  /**
   * Returns all active previews indexed by snapshot_id.
   */
  public function getActivePreviewsIndexedBySnapshot(): array {
    $now = $this->time->getCurrentTime();
    $rows = $this->database->select('time_machine_previews', 'p')
      ->fields('p')
      ->condition('status', [self::STATUS_STARTING, self::STATUS_READY], 'IN')
      ->condition('expires', $now, '>=')
      ->orderBy('id', 'DESC')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);

    $indexed = [];
    foreach ($rows as $row) {
      $sid = (int) $row['snapshot_id'];
      if (!isset($indexed[$sid])) {
        $indexed[$sid] = $row;
      }
    }

    return $indexed;
  }

}

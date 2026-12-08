<?php

namespace Drupal\time_machine\Controller;

use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Url;
use Drupal\time_machine\Service\AuditLogger;
use Drupal\time_machine\Service\PreviewManager;
use Drupal\time_machine\Service\SnapshotManager;
use Drupal\time_machine\Service\SnapshotVerifier;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Renders the Website Time Machine dashboard and audit log.
 */
class DashboardController extends ControllerBase {

  public function __construct(
    protected SnapshotManager $snapshotManager,
    protected SnapshotVerifier $snapshotVerifier,
    protected PreviewManager $previewManager,
    protected AuditLogger $auditLogger,
    protected DateFormatterInterface $dateFormatter,
    protected CsrfTokenGenerator $csrfToken,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('time_machine.snapshot_manager'),
      $container->get('time_machine.snapshot_verifier'),
      $container->get('time_machine.preview_manager'),
      $container->get('time_machine.audit_logger'),
      $container->get('date.formatter'),
      $container->get('csrf_token'),
    );
  }

  /**
   * Builds the main Time Machine dashboard.
   */
  public function build(): array {
    $config = $this->config('time_machine.settings');
    $snapshots = $this->snapshotManager->listSnapshots();
    $activePreviews = $this->previewManager->getActivePreviewsIndexedBySnapshot();

    $snapshotItems = [];
    foreach ($snapshots as $snapshot) {
      $id = (int) $snapshot->id();
      $preview = $activePreviews[$id] ?? NULL;
      if ($preview && $preview['status'] === PreviewManager::STATUS_STARTING) {
        $preview = $this->previewManager->refreshPreviewStatus($preview['id']) ?? $preview;
      }

      $snapshotItems[] = [
        'id' => $id,
        'label' => (string) $snapshot->label(),
        'snapshot_date' => $snapshot->getSnapshotDate(),
        'formatted_date' => date('j F Y', strtotime($snapshot->getSnapshotDate()) ?: time()),
        'manifest_uri' => $snapshot->getManifestUri(),
        'checksum' => $snapshot->getChecksum(),
        'status' => $snapshot->getStatus(),
        'is_verified' => $snapshot->isVerified(),
        'metadata' => $snapshot->getDecodedMetadata(),
        'launch_url' => $this->buildCsrfUrl('time_machine.preview_launch', ['snapshot_id' => $id]),
        'verify_url' => $this->buildCsrfUrl('time_machine.snapshot_verify', ['snapshot_id' => $id]),
        'delete_url' => $this->buildCsrfUrl('time_machine.snapshot_delete', ['snapshot_id' => $id]),
        'preview' => $preview ? [
          'id' => (int) $preview['id'],
          'environment_id' => $preview['environment_id'],
          'preview_url' => $preview['preview_url'],
          'status' => $preview['status'],
          'progress' => (int) ($preview['progress'] ?? ($preview['status'] === PreviewManager::STATUS_READY ? 100 : 15)),
          'status_message' => $preview['status_message'],
          'expires_formatted' => $this->dateFormatter->format((int) $preview['expires'], 'short'),
          'status_url' => Url::fromRoute('time_machine.preview_status', ['preview_id' => (int) $preview['id']])->toString(),
          'stop_url' => $this->buildCsrfUrl('time_machine.preview_stop', ['preview_id' => (int) $preview['id']]),
        ] : NULL,
      ];
    }

    return [
      '#theme' => 'time_machine_dashboard',
      '#snapshots' => $snapshotItems,
      '#active_previews' => array_values(array_filter(array_column($snapshotItems, 'preview'))),
      '#production_info' => [
        'label' => (string) ($config->get('production_label') ?: 'Current Live Website'),
        'current_date' => date('F Y'),
        'drupal_version' => \Drupal::VERSION,
        'php_version' => PHP_VERSION,
        'service_configured' => !empty($config->get('service_endpoint')),
      ],
      '#can_manage_snapshots' => $this->currentUser()->hasPermission('manage time machine snapshots'),
      '#can_administer' => $this->currentUser()->hasPermission('administer time machine'),
      '#register_url' => Url::fromRoute('time_machine.snapshot_register')->toString(),
      '#settings_url' => Url::fromRoute('time_machine.settings')->toString(),
      '#logs_url' => Url::fromRoute('time_machine.logs')->toString(),
      '#attached' => [
        'library' => ['time_machine/dashboard'],
      ],
      '#cache' => [
        'max-age' => 0,
      ],
    ];
  }

  /**
   * Triggers integrity verification for a snapshot.
   */
  public function verifySnapshot(int $snapshot_id): RedirectResponse {
    $snapshot = $this->snapshotManager->loadSnapshot($snapshot_id);
    if (!$snapshot) {
      $this->messenger()->addError($this->t('Snapshot @id not found.', ['@id' => $snapshot_id]));
      return $this->redirect('time_machine.dashboard');
    }

    $result = $this->snapshotVerifier->verify($snapshot);
    if ($result['valid']) {
      $this->messenger()->addStatus($this->t('Snapshot "@label" passed integrity verification.', [
        '@label' => $snapshot->label(),
      ]));
    }
    else {
      $this->messenger()->addError($this->t('Snapshot "@label" verification failed: @errors', [
        '@label' => $snapshot->label(),
        '@errors' => implode(' ', $result['errors']),
      ]));
    }

    return $this->redirect('time_machine.dashboard');
  }

  /**
   * Deletes a historical snapshot record.
   */
  public function deleteSnapshot(int $snapshot_id): RedirectResponse {
    if ($this->snapshotManager->deleteSnapshot($snapshot_id)) {
      $this->messenger()->addStatus($this->t('Snapshot removed.'));
    }
    else {
      $this->messenger()->addError($this->t('Unable to delete snapshot (it may have an active preview running).'));
    }

    return $this->redirect('time_machine.dashboard');
  }

  /**
   * Displays the Time Machine audit log table.
   */
  public function logs(): array {
    $logs = $this->auditLogger->getRecentLogs(100);
    $userStorage = $this->entityTypeManager()->getStorage('user');

    $rows = [];
    foreach ($logs as $entry) {
      $uid = (int) $entry['user_id'];
      $account = $uid > 0 ? $userStorage->load($uid) : NULL;
      $rows[] = [
        $this->dateFormatter->format((int) $entry['timestamp'], 'short'),
        $account ? $account->getAccountName() : ($uid === 0 ? $this->t('System (Cron)') : $this->t('User #@uid', ['@uid' => $uid])),
        strtoupper((string) $entry['action']),
        $entry['snapshot_id'] ? '#' . $entry['snapshot_id'] : '-',
        strtoupper((string) $entry['result']),
        (string) ($entry['details'] ?? ''),
      ];
    }

    return [
      '#type' => 'table',
      '#header' => [
        $this->t('Timestamp'),
        $this->t('Administrator'),
        $this->t('Action'),
        $this->t('Snapshot'),
        $this->t('Result'),
        $this->t('Details'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No Time Machine audit events recorded yet.'),
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Builds a route URL with a CSRF token query parameter for POST forms.
   */
  protected function buildCsrfUrl(string $routeName, array $params): string {
    $url = Url::fromRoute($routeName, $params);
    $token = $this->csrfToken->get($url->getInternalPath());
    $url->setOption('query', ['token' => $token]);
    return $url->toString();
  }

}

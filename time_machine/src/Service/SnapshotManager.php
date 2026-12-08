<?php

namespace Drupal\time_machine\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\time_machine\Entity\Snapshot;

/**
 * Manages registration, listing, and retention of historical snapshots.
 */
class SnapshotManager {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected Connection $database,
    protected TimeInterface $time,
    protected AuditLogger $auditLogger,
  ) {}

  /**
   * Lists all registered snapshots ordered newest historical date first.
   *
   * @return \Drupal\time_machine\Entity\Snapshot[]
   */
  public function listSnapshots(): array {
    $storage = $this->entityTypeManager->getStorage('time_machine_snapshot');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->sort('snapshot_date', 'DESC')
      ->sort('id', 'DESC')
      ->execute();

    if (empty($ids)) {
      return [];
    }

    return $storage->loadMultiple($ids);
  }

  /**
   * Loads a single snapshot by ID.
   */
  public function loadSnapshot(int $id): ?Snapshot {
    $entity = $this->entityTypeManager->getStorage('time_machine_snapshot')->load($id);
    return $entity instanceof Snapshot ? $entity : NULL;
  }

  /**
   * Registers a new historical snapshot record.
   */
  public function registerSnapshot(
    string $label,
    string $snapshotDate,
    string $manifestUri,
    string $checksum,
    array $metadata = [],
  ): Snapshot {
    $storage = $this->entityTypeManager->getStorage('time_machine_snapshot');
    /** @var \Drupal\time_machine\Entity\Snapshot $snapshot */
    $snapshot = $storage->create([
      'label' => $label,
      'snapshot_date' => $snapshotDate,
      'manifest_uri' => $manifestUri,
      'checksum' => $checksum,
      'status' => Snapshot::STATUS_PENDING,
      'metadata' => !empty($metadata) ? json_encode($metadata, JSON_UNESCAPED_SLASHES) : '',
    ]);
    $snapshot->save();

    $this->auditLogger->log(
      'register',
      (int) $snapshot->id(),
      'success',
      sprintf('Registered snapshot "%s" (%s).', $label, $snapshotDate)
    );

    return $snapshot;
  }

  /**
   * Deletes a snapshot if it has no active preview environments.
   */
  public function deleteSnapshot(int $id): bool {
    $snapshot = $this->loadSnapshot($id);
    if (!$snapshot) {
      return FALSE;
    }

    $activeCount = (int) $this->database->select('time_machine_previews', 'p')
      ->condition('snapshot_id', $id)
      ->condition('status', ['starting', 'ready'], 'IN')
      ->countQuery()
      ->execute()
      ->fetchField();

    if ($activeCount > 0) {
      $this->auditLogger->log('delete', $id, 'failure', 'Cannot delete snapshot with active preview environments.');
      return FALSE;
    }

    $label = (string) $snapshot->label();
    $snapshot->delete();
    $this->auditLogger->log('delete', $id, 'success', sprintf('Deleted snapshot "%s".', $label));
    return TRUE;
  }

  /**
   * Enforces retention policy by removing snapshots older than N months.
   */
  public function enforceRetention(int $retentionMonths): int {
    if ($retentionMonths <= 0) {
      return 0;
    }

    $cutoffDate = date('Y-m-d', strtotime(sprintf('-%d months', $retentionMonths), $this->time->getCurrentTime()));
    $deleted = 0;

    foreach ($this->listSnapshots() as $snapshot) {
      if ($snapshot->getSnapshotDate() < $cutoffDate) {
        if ($this->deleteSnapshot((int) $snapshot->id())) {
          $deleted++;
        }
      }
    }

    return $deleted;
  }

}

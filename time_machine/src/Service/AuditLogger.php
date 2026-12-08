<?php

namespace Drupal\time_machine\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountProxyInterface;

/**
 * Records audit trail entries for Time Machine actions.
 */
class AuditLogger {

  public function __construct(
    protected Connection $database,
    protected AccountProxyInterface $currentUser,
    protected TimeInterface $time,
  ) {}

  /**
   * Writes an audit log record.
   */
  public function log(
    string $action,
    ?int $snapshotId,
    string $result,
    string $details = '',
    ?int $userId = NULL,
  ): void {
    $this->database->insert('time_machine_logs')
      ->fields([
        'user_id' => $userId ?? (int) $this->currentUser->id(),
        'action' => $action,
        'snapshot_id' => $snapshotId,
        'timestamp' => $this->time->getRequestTime(),
        'result' => $result,
        'details' => $details,
      ])
      ->execute();
  }

  /**
   * Returns recent audit log entries ordered newest first.
   */
  public function getRecentLogs(int $limit = 100): array {
    $query = $this->database->select('time_machine_logs', 'l')
      ->fields('l')
      ->orderBy('l.timestamp', 'DESC')
      ->orderBy('l.id', 'DESC')
      ->range(0, $limit);

    return $query->execute()->fetchAll(\PDO::FETCH_ASSOC);
  }

}

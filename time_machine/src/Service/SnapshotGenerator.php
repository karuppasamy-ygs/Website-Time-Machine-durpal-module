<?php

namespace Drupal\time_machine\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\File\FileSystemInterface;
use Drupal\time_machine\Entity\Snapshot;

/**
 * Automatically creates a full historical snapshot bundle (DB, files, code).
 */
class SnapshotGenerator {

  public function __construct(
    protected Connection $database,
    protected ConfigFactoryInterface $configFactory,
    protected FileSystemInterface $fileSystem,
    protected SnapshotManager $snapshotManager,
    protected SnapshotVerifier $snapshotVerifier,
  ) {}

  /**
   * Generates a complete snapshot bundle and registers it in Time Machine.
   */
  public function generateAndRegister(string $label, string $snapshotDate): Snapshot {
    $projectRoot = dirname(\Drupal::root());
    $storagePath = $this->resolveWritableBackupDir();

    $slug = preg_replace('/[^a-z0-9-]+/', '-', strtolower($label));
    $slug = trim((string) $slug, '-') ?: 'snapshot';
    $bundleDir = $storagePath . '/' . $snapshotDate . '-' . $slug . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
    $this->fileSystem->prepareDirectory($bundleDir, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);

    $dbArchive = $bundleDir . '/database.sql.gz';
    $filesArchive = $bundleDir . '/files.tar.gz';
    $appArchive = $bundleDir . '/application.tar.gz';

    $this->dumpDatabase($dbArchive);
    $this->archiveDirectory($projectRoot . '/web/sites/default/files', $filesArchive);
    $this->archiveApplication($projectRoot, $appArchive);

    $lockFile = $projectRoot . '/composer.lock';
    $manifest = [
      'schema_version' => '1.0',
      'snapshot_date' => $snapshotDate,
      'database' => [
        'path' => basename($dbArchive),
        'sha256' => hash_file('sha256', $dbArchive),
      ],
      'files' => [
        'path' => basename($filesArchive),
        'sha256' => hash_file('sha256', $filesArchive),
      ],
      'application' => [
        'path' => basename($appArchive),
        'sha256' => hash_file('sha256', $appArchive),
      ],
      'environment' => [
        'php_version' => PHP_VERSION,
        'drupal_version' => \Drupal::VERSION,
        'db_version' => $this->database->version(),
        'composer_lock_sha256' => is_file($lockFile) ? hash_file('sha256', $lockFile) : '',
      ],
    ];

    $manifestPath = $bundleDir . '/manifest.json';
    file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    $manifestChecksum = (string) hash_file('sha256', $manifestPath);

    $snapshot = $this->snapshotManager->registerSnapshot(
      $label,
      $snapshotDate,
      $manifestPath,
      $manifestChecksum,
      $manifest['environment']
    );

    $this->snapshotVerifier->verify($snapshot);
    return $snapshot;
  }

  /**
   * Resolves a writable backup directory, falling back to project backups/.
   */
  protected function resolveWritableBackupDir(): string {
    $configured = rtrim((string) $this->configFactory->get('time_machine.settings')->get('backup_storage_path'), '/');
    if ($configured !== '' && !str_starts_with($configured, 's3://')) {
      if ($this->fileSystem->prepareDirectory($configured, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
        return $configured;
      }
    }

    $fallback = dirname(\Drupal::root()) . '/backups/time-machine';
    $this->fileSystem->prepareDirectory($fallback, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
    return $fallback;
  }

  /**
   * Dumps the current Drupal database to a gzipped SQL file.
   */
  protected function dumpDatabase(string $targetGz): void {
    $opts = $this->database->getConnectionOptions();
    $host = (string) ($opts['host'] ?? '127.0.0.1');
    $port = (string) ($opts['port'] ?? '3306');
    $db = (string) ($opts['database'] ?? '');
    $user = (string) ($opts['username'] ?? '');
    $pass = (string) ($opts['password'] ?? '');

    $dumpBin = trim((string) shell_exec('command -v mysqldump || command -v mariadb-dump || true'));
    if ($dumpBin !== '' && $db !== '') {
      $cnfFile = tempnam(sys_get_temp_dir(), 'tm_my_');
      $tmpSql = tempnam(sys_get_temp_dir(), 'tm_sql_');
      if ($cnfFile !== FALSE && $tmpSql !== FALSE) {
        file_put_contents($cnfFile, "[client]\npassword=" . $pass . "\n");
        chmod($cnfFile, 0600);
        $cmd = sprintf(
          'MYSQL_PWD=%s %s --no-defaults --single-transaction --quick --no-tablespaces -h %s -P %s -u %s --result-file=%s %s 2>/dev/null',
          escapeshellarg($pass),
          escapeshellcmd($dumpBin),
          escapeshellarg($host),
          escapeshellarg($port),
          escapeshellarg($user),
          escapeshellarg($tmpSql),
          escapeshellarg($db)
        );
        exec($cmd, $out, $code);
        @unlink($cnfFile);
        if ($code === 0 && is_file($tmpSql) && filesize($tmpSql) > 100) {
          exec(sprintf('gzip -c %s > %s', escapeshellarg($tmpSql), escapeshellarg($targetGz)), $gzOut, $gzCode);
          @unlink($tmpSql);
          if ($gzCode === 0 && is_file($targetGz) && filesize($targetGz) > 100) {
            return;
          }
        }
        @unlink($tmpSql);
      }
    }

    // Pure-PHP fallback if mysqldump/mariadb-dump is unavailable.
    $gz = gzopen($targetGz, 'wb9');
    if (!$gz) {
      throw new \RuntimeException('Unable to write database snapshot archive.');
    }
    gzwrite($gz, "SET SQL_MODE='ANSI_QUOTES';\nSET FOREIGN_KEY_CHECKS=0;\n");
    $tables = $this->database->schema()->findTables('%');
    foreach ($tables as $table) {
      $create = $this->database->query("SHOW CREATE TABLE `{$table}`")->fetchAssoc();
      $ddl = $create['Create Table'] ?? '';
      if ($ddl !== '') {
        gzwrite($gz, "DROP TABLE IF EXISTS `{$table}`;\n{$ddl};\n");
      }
      $rows = $this->database->select($table, 't')->fields('t')->execute();
      foreach ($rows as $row) {
        $vals = [];
        foreach ((array) $row as $val) {
          $vals[] = $val === NULL ? 'NULL' : $this->database->quote((string) $val);
        }
        gzwrite($gz, "INSERT INTO `{$table}` VALUES (" . implode(',', $vals) . ");\n");
      }
    }
    gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
    gzclose($gz);
  }

  /**
   * Creates a .tar.gz archive of a directory if it exists.
   */
  protected function archiveDirectory(string $sourceDir, string $targetTarGz): void {
    if (!is_dir($sourceDir)) {
      $empty = new \PharData(preg_replace('/\.gz$/', '', $targetTarGz));
      $empty->compress(\Phar::GZ);
      @unlink(preg_replace('/\.gz$/', '', $targetTarGz));
      return;
    }

    $cmd = sprintf(
      'tar -czf %s -C %s .',
      escapeshellarg($targetTarGz),
      escapeshellarg($sourceDir)
    );
    exec($cmd, $out, $code);
    if ($code !== 0) {
      throw new \RuntimeException('Failed to archive files directory.');
    }
  }

  /**
   * Archives the Drupal application codebase (excluding uploaded files & backups).
   */
  protected function archiveApplication(string $projectRoot, string $targetTarGz): void {
    $items = [];
    foreach (['web', 'vendor', 'composer.json', 'composer.lock'] as $item) {
      if (file_exists($projectRoot . '/' . $item)) {
        $items[] = escapeshellarg($item);
      }
    }

    $cmd = sprintf(
      'tar --exclude=%s --exclude=%s -czf %s -C %s %s',
      escapeshellarg('web/sites/default/files'),
      escapeshellarg('backups'),
      escapeshellarg($targetTarGz),
      escapeshellarg($projectRoot),
      implode(' ', $items)
    );
    exec($cmd, $out, $code);
    if ($code !== 0) {
      throw new \RuntimeException('Failed to archive Drupal application codebase.');
    }
  }

}

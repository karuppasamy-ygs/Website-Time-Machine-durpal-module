<?php

namespace Drupal\time_machine\Service;

use Drupal\time_machine\Entity\Snapshot;

/**
 * Verifies integrity of historical website snapshots (DB, files, code, metadata).
 */
class SnapshotVerifier {

  public function __construct(
    protected PreviewApiClient $apiClient,
    protected AuditLogger $auditLogger,
  ) {}

  /**
   * Verifies a snapshot's manifest, checksums, and required components.
   *
   * @return array{valid: bool, errors: string[], manifest: array}
   */
  public function verify(Snapshot $snapshot): array {
    $errors = [];
    $manifestUri = $snapshot->getManifestUri();
    $expectedChecksum = strtolower(trim($snapshot->getChecksum()));

    // Support local filesystem paths directly; delegate remote/S3 URIs to the
    // preview service so Drupal never needs direct S3 credentials.
    if ($this->isLocalPath($manifestUri)) {
      $manifest = $this->verifyLocalManifest($manifestUri, $expectedChecksum, $errors);
    }
    else {
      $response = $this->apiClient->verifySnapshot([
        'snapshot_id' => (int) $snapshot->id(),
        'manifest_uri' => $manifestUri,
        'checksum' => $expectedChecksum,
      ]);

      if (empty($response['ok']) || empty($response['valid'])) {
        $errors[] = $response['error'] ?? 'Remote snapshot verification failed.';
        $manifest = is_array($response['manifest'] ?? NULL) ? $response['manifest'] : [];
      }
      else {
        $manifest = is_array($response['manifest'] ?? NULL) ? $response['manifest'] : [];
      }
    }

    $valid = empty($errors);
    $snapshot->set('status', $valid ? Snapshot::STATUS_VERIFIED : Snapshot::STATUS_FAILED);
    if ($valid && !empty($manifest['environment']) && is_array($manifest['environment'])) {
      $snapshot->set('metadata', json_encode($manifest['environment'], JSON_UNESCAPED_SLASHES));
    }
    $snapshot->save();

    $this->auditLogger->log(
      'verify',
      (int) $snapshot->id(),
      $valid ? 'success' : 'failure',
      $valid ? 'Snapshot manifest and component checksums verified.' : implode(' ', $errors)
    );

    return [
      'valid' => $valid,
      'errors' => $errors,
      'manifest' => $manifest,
    ];
  }

  /**
   * Verifies a local manifest.json and its referenced snapshot archives.
   */
  protected function verifyLocalManifest(string $manifestPath, string $expectedChecksum, array &$errors): array {
    if (!is_file($manifestPath) || !is_readable($manifestPath)) {
      $errors[] = sprintf('Manifest file not found or unreadable: %s', $manifestPath);
      return [];
    }

    $actualChecksum = hash_file('sha256', $manifestPath);
    if ($expectedChecksum !== '' && !hash_equals($expectedChecksum, strtolower((string) $actualChecksum))) {
      $errors[] = sprintf('Manifest SHA-256 checksum mismatch (expected %s, got %s).', $expectedChecksum, $actualChecksum);
    }

    $raw = file_get_contents($manifestPath);
    $manifest = json_decode((string) $raw, TRUE);
    if (!is_array($manifest)) {
      $errors[] = 'Manifest is not valid JSON.';
      return [];
    }

    $baseDir = dirname($manifestPath);
    foreach (['database', 'files', 'application'] as $component) {
      if (empty($manifest[$component]) || !is_array($manifest[$component])) {
        $errors[] = sprintf('Manifest missing required "%s" component.', $component);
        continue;
      }

      $archivePath = (string) ($manifest[$component]['path'] ?? '');
      if ($archivePath === '') {
        $errors[] = sprintf('Manifest component "%s" is missing a file path.', $component);
        continue;
      }

      $resolved = str_starts_with($archivePath, '/') ? $archivePath : $baseDir . '/' . $archivePath;
      if (!is_file($resolved) || !is_readable($resolved)) {
        $errors[] = sprintf('Snapshot "%s" archive missing: %s', $component, $resolved);
        continue;
      }

      $componentChecksum = strtolower((string) ($manifest[$component]['sha256'] ?? ''));
      if ($componentChecksum !== '') {
        $actualComponentHash = hash_file('sha256', $resolved);
        if (!hash_equals($componentChecksum, strtolower((string) $actualComponentHash))) {
          $errors[] = sprintf('Checksum mismatch for "%s" archive.', $component);
        }
      }
    }

    if (empty($manifest['environment']) || !is_array($manifest['environment'])) {
      $errors[] = 'Manifest missing required "environment" metadata.';
    }

    return $manifest;
  }

  /**
   * Determines whether a manifest URI refers to a local filesystem path.
   */
  protected function isLocalPath(string $uri): bool {
    return !preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*://#', $uri);
  }

}

<?php

namespace Drupal\time_machine\Entity;

use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;

/**
 * Defines the Historical Website Snapshot entity.
 *
 * @ContentEntityType(
 *   id = "time_machine_snapshot",
 *   label = @Translation("Time Machine Snapshot"),
 *   label_collection = @Translation("Time Machine Snapshots"),
 *   base_table = "time_machine_snapshots",
 *   entity_keys = {
 *     "id" = "id",
 *     "uuid" = "uuid",
 *     "label" = "label",
 *   },
 *   admin_permission = "manage time machine snapshots",
 * )
 */
class Snapshot extends ContentEntityBase {

  /**
   * Snapshot verification statuses.
   */
  public const STATUS_PENDING = 'pending';
  public const STATUS_VERIFIED = 'verified';
  public const STATUS_FAILED = 'failed';

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['label'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Label'))
      ->setDescription(t('Human-readable label such as "March 2026".'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 255);

    $fields['snapshot_date'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Snapshot date'))
      ->setDescription(t('Historical date (YYYY-MM-DD) represented by the snapshot.'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 32);

    $fields['manifest_uri'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Manifest URI'))
      ->setDescription(t('Path or URI to the snapshot manifest.json file.'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 512);

    $fields['checksum'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Checksum'))
      ->setDescription(t('SHA-256 checksum of the snapshot manifest or bundle.'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 128);

    $fields['status'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Verification status'))
      ->setDescription(t('Snapshot verification status: pending, verified, or failed.'))
      ->setRequired(TRUE)
      ->setDefaultValue(self::STATUS_PENDING)
      ->setSetting('max_length', 32);

    $fields['metadata'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Environment metadata'))
      ->setDescription(t('JSON-encoded metadata (PHP version, DB version, Composer lock hash, etc.).'));

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(t('Created'))
      ->setDescription(t('Timestamp when the snapshot record was registered.'));

    return $fields;
  }

  /**
   * Gets the snapshot date string.
   */
  public function getSnapshotDate(): string {
    return (string) $this->get('snapshot_date')->value;
  }

  /**
   * Gets the manifest URI.
   */
  public function getManifestUri(): string {
    return (string) $this->get('manifest_uri')->value;
  }

  /**
   * Gets the expected SHA-256 checksum.
   */
  public function getChecksum(): string {
    return (string) $this->get('checksum')->value;
  }

  /**
   * Gets the verification status.
   */
  public function getStatus(): string {
    return (string) $this->get('status')->value;
  }

  /**
   * Returns decoded environment metadata.
   */
  public function getDecodedMetadata(): array {
    $raw = (string) ($this->get('metadata')->value ?? '');
    if ($raw === '') {
      return [];
    }
    $decoded = json_decode($raw, TRUE);
    return is_array($decoded) ? $decoded : [];
  }

  /**
   * Checks whether the snapshot is verified.
   */
  public function isVerified(): bool {
    return $this->getStatus() === self::STATUS_VERIFIED;
  }

}

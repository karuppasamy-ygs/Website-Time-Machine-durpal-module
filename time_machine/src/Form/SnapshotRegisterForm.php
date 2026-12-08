<?php

namespace Drupal\time_machine\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\time_machine\Service\SnapshotGenerator;
use Drupal\time_machine\Service\SnapshotManager;
use Drupal\time_machine\Service\SnapshotVerifier;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Form to create and register a historical full-site snapshot.
 */
class SnapshotRegisterForm extends FormBase {

  public function __construct(
    protected SnapshotGenerator $snapshotGenerator,
    protected SnapshotManager $snapshotManager,
    protected SnapshotVerifier $snapshotVerifier,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('time_machine.snapshot_generator'),
      $container->get('time_machine.snapshot_manager'),
      $container->get('time_machine.snapshot_verifier'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'time_machine_snapshot_register_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Snapshot label'),
      '#placeholder' => 'December 2026',
      '#required' => TRUE,
      '#description' => $this->t('Human-readable name shown on the Time Machine dashboard.'),
    ];

    $form['snapshot_date'] = [
      '#type' => 'date',
      '#title' => $this->t('Snapshot date'),
      '#required' => TRUE,
      '#default_value' => date('Y-m-d'),
      '#description' => $this->t('Date represented by this full website snapshot.'),
    ];

    $form['source_mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('Snapshot creation method'),
      '#options' => [
        'auto' => $this->t('Create full backup automatically (Database, Files, and Application Code)'),
        'external' => $this->t('Import an existing external backup (Advanced / S3)'),
      ],
      '#default_value' => 'auto',
    ];

    $form['external'] = [
      '#type' => 'container',
      '#states' => [
        'visible' => [
          ':input[name="source_mode"]' => ['value' => 'external'],
        ],
      ],
    ];

    $form['external']['manifest_uri'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Manifest URI or path'),
      '#placeholder' => '/var/backups/time-machine/2026-03/manifest.json',
      '#description' => $this->t('Path or S3 URI to an existing manifest.json file.'),
    ];

    $form['external']['checksum'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Manifest SHA-256 checksum'),
      '#description' => $this->t('SHA-256 hash of the external manifest.json.'),
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Create & Register Snapshot'),
      '#button_type' => 'primary',
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if ($form_state->getValue('source_mode') === 'external') {
      if (trim((string) $form_state->getValue('manifest_uri')) === '') {
        $form_state->setErrorByName('manifest_uri', $this->t('Manifest URI or path is required when importing an external backup.'));
      }
      if (trim((string) $form_state->getValue('checksum')) === '') {
        $form_state->setErrorByName('checksum', $this->t('Manifest SHA-256 checksum is required when importing an external backup.'));
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $label = (string) $form_state->getValue('label');
    $snapshotDate = (string) $form_state->getValue('snapshot_date');

    if ($form_state->getValue('source_mode') === 'auto') {
      try {
        $snapshot = $this->snapshotGenerator->generateAndRegister($label, $snapshotDate);
        if ($snapshot->isVerified()) {
          $this->messenger()->addStatus($this->t('Full snapshot "@label" created (database, files, and code), verified, and registered.', [
            '@label' => $snapshot->label(),
          ]));
        }
        else {
          $this->messenger()->addWarning($this->t('Snapshot "@label" was created, but verification reported an issue.', [
            '@label' => $snapshot->label(),
          ]));
        }
      }
      catch (\Throwable $e) {
        $this->messenger()->addError($this->t('Failed to create snapshot: @error', [
          '@error' => $e->getMessage(),
        ]));
      }
    }
    else {
      $snapshot = $this->snapshotManager->registerSnapshot(
        $label,
        $snapshotDate,
        (string) $form_state->getValue('manifest_uri'),
        (string) $form_state->getValue('checksum'),
      );
      $result = $this->snapshotVerifier->verify($snapshot);
      if ($result['valid']) {
        $this->messenger()->addStatus($this->t('Snapshot "@label" registered and verified.', [
          '@label' => $snapshot->label(),
        ]));
      }
      else {
        $this->messenger()->addWarning($this->t('Snapshot "@label" registered, but verification failed: @errors', [
          '@label' => $snapshot->label(),
          '@errors' => implode(' ', $result['errors']),
        ]));
      }
    }

    $form_state->setRedirect('time_machine.dashboard');
  }

}

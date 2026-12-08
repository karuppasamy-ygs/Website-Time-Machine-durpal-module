<?php

namespace Drupal\time_machine\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\time_machine\Service\PreviewApiClient;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Configuration form for Website Time Machine.
 */
class TimeMachineSettingsForm extends ConfigFormBase {

  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typedConfigManager,
    protected PreviewApiClient $apiClient,
  ) {
    parent::__construct($config_factory, $typedConfigManager);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('time_machine.preview_api_client'),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['time_machine.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'time_machine_settings_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('time_machine.settings');

    $form['service'] = [
      '#type' => 'details',
      '#title' => $this->t('External Preview Provisioning Service'),
      '#open' => TRUE,
    ];

    $form['service']['service_endpoint'] = [
      '#type' => 'url',
      '#title' => $this->t('Preview service endpoint URL'),
      '#default_value' => $config->get('service_endpoint'),
      '#description' => $this->t('URL of the isolated preview service (e.g. http://tm-preview-service:8950 or https://preview-api.internal).'),
      '#required' => TRUE,
    ];

    $form['advanced'] = [
      '#type' => 'details',
      '#title' => $this->t('Advanced Proxy & Security Settings'),
      '#open' => FALSE,
    ];

    $form['advanced']['shared_secret'] = [
      '#type' => 'textfield',
      '#title' => $this->t('HMAC shared secret'),
      '#default_value' => $config->get('shared_secret'),
      '#description' => $this->t('Auto-generated secret used to sign requests between Drupal and the preview service.'),
      '#required' => TRUE,
    ];

    $form['advanced']['preview_domain_template'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Custom preview domain pattern (optional)'),
      '#default_value' => $config->get('preview_domain_template'),
      '#description' => $this->t('Only needed when routing previews through a wildcard Nginx reverse proxy (e.g. {id}.preview.yourdomain.com).'),
      '#required' => TRUE,
    ];

    $form['storage'] = [
      '#type' => 'details',
      '#title' => $this->t('Backup Storage & Retention'),
      '#open' => TRUE,
    ];

    $form['storage']['backup_storage_type'] = [
      '#type' => 'select',
      '#title' => $this->t('Backup storage backend'),
      '#options' => [
        'local' => $this->t('Local filesystem'),
        's3' => $this->t('S3-compatible object storage'),
      ],
      '#default_value' => $config->get('backup_storage_type') ?: 'local',
    ];

    $form['storage']['backup_storage_path'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Backup storage path or S3 URI'),
      '#default_value' => $config->get('backup_storage_path'),
      '#description' => $this->t('Directory path (e.g. /var/backups/time-machine) or s3://bucket/prefix.'),
      '#required' => TRUE,
    ];

    $form['storage']['retention_months'] = [
      '#type' => 'number',
      '#title' => $this->t('Snapshot retention (months)'),
      '#default_value' => $config->get('retention_months') ?: 12,
      '#min' => 1,
      '#max' => 120,
      '#description' => $this->t('Snapshots older than this many months are automatically purged during cron.'),
    ];

    $form['lifecycle'] = [
      '#type' => 'details',
      '#title' => $this->t('Preview Lifecycle & Display'),
      '#open' => TRUE,
    ];

    $form['lifecycle']['preview_ttl_minutes'] = [
      '#type' => 'number',
      '#title' => $this->t('Preview expiration (minutes)'),
      '#default_value' => $config->get('preview_ttl_minutes') ?: 120,
      '#min' => 5,
      '#max' => 1440,
      '#description' => $this->t('Temporary preview containers are automatically torn down after this duration.'),
    ];

    $form['lifecycle']['auto_cleanup_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Automatically clean up expired preview environments on cron'),
      '#default_value' => (bool) $config->get('auto_cleanup_enabled'),
    ];

    $form['lifecycle']['production_label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Production website label'),
      '#default_value' => $config->get('production_label') ?: 'Current Live Website',
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->config('time_machine.settings')
      ->set('service_endpoint', rtrim((string) $form_state->getValue('service_endpoint'), '/'))
      ->set('shared_secret', (string) $form_state->getValue('shared_secret'))
      ->set('preview_domain_template', (string) $form_state->getValue('preview_domain_template'))
      ->set('backup_storage_type', (string) $form_state->getValue('backup_storage_type'))
      ->set('backup_storage_path', (string) $form_state->getValue('backup_storage_path'))
      ->set('retention_months', (int) $form_state->getValue('retention_months'))
      ->set('preview_ttl_minutes', (int) $form_state->getValue('preview_ttl_minutes'))
      ->set('auto_cleanup_enabled', (bool) $form_state->getValue('auto_cleanup_enabled'))
      ->set('production_label', (string) $form_state->getValue('production_label'))
      ->save();

    $health = $this->apiClient->healthCheck();
    if (!empty($health['ok'])) {
      $this->messenger()->addStatus($this->t('Preview provisioning service connection verified.'));
    }
    else {
      $this->messenger()->addWarning($this->t('Settings saved, but preview service health check returned: @msg', [
        '@msg' => $health['error'] ?? 'Unreachable',
      ]));
    }

    parent::submitForm($form, $form_state);
  }

}

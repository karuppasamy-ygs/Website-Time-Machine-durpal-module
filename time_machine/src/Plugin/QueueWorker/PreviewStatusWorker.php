<?php

namespace Drupal\time_machine\Plugin\QueueWorker;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\time_machine\Service\PreviewManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Polls provisioning status for starting Time Machine preview environments.
 *
 * @QueueWorker(
 *   id = "time_machine_preview_status",
 *   title = @Translation("Time Machine Preview Status Worker"),
 *   cron = {"time" = 30}
 * )
 */
class PreviewStatusWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected PreviewManager $previewManager,
    protected QueueFactory $queueFactory,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('time_machine.preview_manager'),
      $container->get('queue'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    if (!is_array($data) || empty($data['preview_id'])) {
      return;
    }

    $previewId = (int) $data['preview_id'];
    $attempts = (int) ($data['attempts'] ?? 0);
    $preview = $this->previewManager->refreshPreviewStatus($previewId);

    if ($preview && $preview['status'] === PreviewManager::STATUS_STARTING && $attempts < 20) {
      $this->queueFactory->get('time_machine_preview_status')->createItem([
        'preview_id' => $previewId,
        'attempts' => $attempts + 1,
      ]);
    }
  }

}

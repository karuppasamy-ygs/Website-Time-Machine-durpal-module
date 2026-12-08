<?php

namespace Drupal\time_machine\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\time_machine\Service\PreviewManager;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Handles launching, polling, and stopping isolated historical previews.
 */
class PreviewController extends ControllerBase {

  public function __construct(
    protected PreviewManager $previewManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('time_machine.preview_manager'),
    );
  }

  /**
   * Launches (or reuses) a historical preview environment.
   */
  public function launch(int $snapshot_id, Request $request): JsonResponse|RedirectResponse {
    $result = $this->previewManager->launchPreview($snapshot_id);

    if ($this->wantsJson($request)) {
      return new JsonResponse($result, !empty($result['ok']) ? 200 : 422);
    }

    if (!empty($result['ok'])) {
      $message = !empty($result['reused'])
        ? $this->t('Connected to existing historical preview environment.')
        : $this->t('Historical preview provisioning started.');
      $this->messenger()->addStatus($message);
    }
    else {
      $this->messenger()->addError($this->t('Preview launch failed: @error', [
        '@error' => $result['error'] ?? 'Unknown error',
      ]));
    }

    return $this->redirect('time_machine.dashboard');
  }

  /**
   * Returns current provisioning status for a preview environment (AJAX).
   */
  public function status(int $preview_id): JsonResponse {
    $preview = $this->previewManager->refreshPreviewStatus($preview_id);
    if (!$preview) {
      return new JsonResponse(['ok' => FALSE, 'error' => 'Preview not found.'], 404);
    }

    return new JsonResponse([
      'ok' => TRUE,
      'id' => (int) $preview['id'],
      'snapshot_id' => (int) $preview['snapshot_id'],
      'environment_id' => $preview['environment_id'],
      'status' => $preview['status'],
      'progress' => (int) ($preview['progress'] ?? ($preview['status'] === PreviewManager::STATUS_READY ? 100 : 15)),
      'status_message' => $preview['status_message'],
      'preview_url' => $preview['preview_url'],
      'expires' => (int) $preview['expires'],
    ]);
  }

  /**
   * Stops an active preview environment and returns to production.
   */
  public function stop(int $preview_id, Request $request): JsonResponse|RedirectResponse {
    $stopped = $this->previewManager->stopPreview($preview_id);

    if ($this->wantsJson($request)) {
      return new JsonResponse(['ok' => $stopped], $stopped ? 200 : 500);
    }

    if ($stopped) {
      $this->messenger()->addStatus($this->t('Historical preview stopped and isolated container removed. You are on the live production website.'));
    }
    else {
      $this->messenger()->addError($this->t('Failed to stop preview environment #@id.', ['@id' => $preview_id]));
    }

    return $this->redirect('time_machine.dashboard');
  }

  /**
   * Checks whether the client expects a JSON response.
   */
  protected function wantsJson(Request $request): bool {
    return $request->isXmlHttpRequest()
      || str_contains((string) $request->headers->get('Accept', ''), 'application/json');
  }

}

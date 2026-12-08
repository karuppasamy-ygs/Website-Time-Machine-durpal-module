<?php

namespace Drupal\time_machine\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;

/**
 * Signed REST API client for the external Time Machine preview service.
 */
class PreviewApiClient {

  public function __construct(
    protected ClientInterface $httpClient,
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Requests provisioning of an isolated preview environment.
   */
  public function createPreview(array $payload): array {
    return $this->request('POST', '/api/v1/previews', $payload);
  }

  /**
   * Queries provisioning status of an existing preview environment.
   */
  public function getPreviewStatus(string $environmentId): array {
    return $this->request('GET', '/api/v1/previews/' . rawurlencode($environmentId));
  }

  /**
   * Stops and removes an isolated preview environment.
   */
  public function stopPreview(string $environmentId): array {
    return $this->request('DELETE', '/api/v1/previews/' . rawurlencode($environmentId));
  }

  /**
   * Asks the external service to verify a remote/S3 snapshot manifest.
   */
  public function verifySnapshot(array $payload): array {
    return $this->request('POST', '/api/v1/snapshots/verify', $payload);
  }

  /**
   * Checks whether the external preview service is reachable.
   */
  public function healthCheck(): array {
    return $this->request('GET', '/api/v1/health');
  }

  /**
   * Executes an HMAC-SHA256 signed HTTP request against the preview service.
   */
  protected function request(string $method, string $path, ?array $payload = NULL): array {
    $config = $this->configFactory->get('time_machine.settings');
    $endpoint = rtrim((string) $config->get('service_endpoint'), '/');
    $secret = (string) $config->get('shared_secret');

    if ($endpoint === '') {
      return [
        'ok' => FALSE,
        'error' => 'Preview service endpoint is not configured.',
      ];
    }

    $body = $payload !== NULL ? json_encode($payload, JSON_UNESCAPED_SLASHES) : '';
    $timestamp = (string) $this->time->getCurrentTime();
    $signaturePayload = $timestamp . "\n" . strtoupper($method) . "\n" . $path . "\n" . $body;
    $signature = hash_hmac('sha256', $signaturePayload, $secret);

    $options = [
      'headers' => [
        'Accept' => 'application/json',
        'Content-Type' => 'application/json',
        'X-TimeMachine-Timestamp' => $timestamp,
        'X-TimeMachine-Signature' => $signature,
      ],
      'timeout' => 15,
      'http_errors' => FALSE,
    ];

    if ($body !== '') {
      $options['body'] = $body;
    }

    try {
      $response = $this->httpClient->request($method, $endpoint . $path, $options);
      $statusCode = $response->getStatusCode();
      $raw = (string) $response->getBody();
      $decoded = json_decode($raw, TRUE);

      if ($statusCode >= 200 && $statusCode < 300 && is_array($decoded)) {
        return ['ok' => TRUE] + $decoded;
      }

      $errorMessage = is_array($decoded) && isset($decoded['error'])
        ? (string) $decoded['error']
        : sprintf('Preview service returned HTTP %d.', $statusCode);

      return [
        'ok' => FALSE,
        'status_code' => $statusCode,
        'error' => $errorMessage,
      ];
    }
    catch (GuzzleException $e) {
      $this->logger->error('Time Machine preview service request failed (@method @path): @message', [
        '@method' => $method,
        '@path' => $path,
        '@message' => $e->getMessage(),
      ]);
      return [
        'ok' => FALSE,
        'error' => 'Unable to reach preview provisioning service: ' . $e->getMessage(),
      ];
    }
  }

}

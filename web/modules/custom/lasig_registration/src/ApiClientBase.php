<?php

declare(strict_types=1);

namespace Drupal\lasig_registration;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\key\KeyRepositoryInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;

/**
 * Shared JSON request handling for the Zoom and Eventbrite clients.
 *
 * Secrets are read from the Key module at the moment of use, so they never
 * sit in configuration, the database or Git.
 */
abstract class ApiClientBase {

  /**
   * The service's name, for messages.
   */
  const SERVICE = '';

  public function __construct(
    protected ClientInterface $httpClient,
    protected ConfigFactoryInterface $configFactory,
    protected KeyRepositoryInterface $keyRepository,
  ) {}

  /**
   * Module settings.
   */
  protected function settings(string $name): mixed {
    return $this->configFactory->get('lasig_registration.settings')->get($name);
  }

  /**
   * Reads a secret from a Key.
   */
  protected function secret(string $setting): string {
    $id = (string) $this->settings($setting);
    $key = $id !== '' ? $this->keyRepository->getKey($id) : NULL;
    $value = $key ? trim((string) $key->getKeyValue()) : '';
    if ($value === '') {
      throw new ServiceException(sprintf('No %s key is set up. Choose one at Configuration » Web services » Zoom and Eventbrite registration.', static::SERVICE));
    }
    return $value;
  }

  /**
   * Sends a request and returns the decoded JSON reply.
   */
  protected function send(string $method, string $url, array $options): array {
    $options += ['timeout' => 30, 'http_errors' => TRUE];
    try {
      $response = $this->httpClient->request($method, $url, $options);
    }
    catch (ConnectException $e) {
      throw new ServiceException(sprintf('%s could not be reached: %s', static::SERVICE, $e->getMessage()), 0, $e);
    }
    catch (RequestException $e) {
      $reply = $e->getResponse();
      $body = $reply ? json_decode((string) $reply->getBody(), TRUE) : NULL;
      $status = $reply ? $reply->getStatusCode() : 0;
      throw new ServiceException(sprintf('%s refused the request (%d): %s', static::SERVICE, $status, $this->errorText(is_array($body) ? $body : [], $e->getMessage())), $status, $e);
    }
    $body = (string) $response->getBody();
    if ($body === '') {
      return [];
    }
    $data = json_decode($body, TRUE);
    if (!is_array($data)) {
      throw new ServiceException(sprintf('%s sent a reply that could not be read.', static::SERVICE));
    }
    return $data;
  }

  /**
   * The service's own explanation of an error.
   */
  abstract protected function errorText(array $body, string $fallback): string;

}

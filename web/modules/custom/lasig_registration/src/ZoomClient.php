<?php

declare(strict_types=1);

namespace Drupal\lasig_registration;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\key\KeyRepositoryInterface;
use GuzzleHttp\ClientInterface;

/**
 * Zoom webinars and meetings, through a Server-to-Server OAuth app.
 *
 * The app is made by the chapter's Zoom administrator in the Zoom App
 * Marketplace. Its account ID and client ID are settings; its client secret
 * is a Key. See README.md.
 */
class ZoomClient extends ApiClientBase {

  const SERVICE = 'Zoom';
  const API = 'https://api.zoom.us/v2/';
  const TOKEN_URL = 'https://zoom.us/oauth/token';
  const CACHE_ID = 'lasig_registration:zoom_token';

  public function __construct(
    ClientInterface $httpClient,
    ConfigFactoryInterface $configFactory,
    KeyRepositoryInterface $keyRepository,
    protected CacheBackendInterface $cache,
  ) {
    parent::__construct($httpClient, $configFactory, $keyRepository);
  }

  /**
   * Whether Zoom is switched on and has its account details.
   */
  public function configured(): bool {
    return (bool) $this->settings('zoom_enabled')
      && $this->settings('zoom_account_id') && $this->settings('zoom_client_id') && $this->settings('zoom_secret_key');
  }

  /**
   * "webinar" or "meeting".
   */
  public function kind(): string {
    return $this->settings('zoom_kind') === 'meeting' ? 'meeting' : 'webinar';
  }

  /**
   * Creates a webinar or meeting.
   *
   * @return array
   *   Zoom's reply, including id, registration_url and join_url.
   */
  public function create(array $payload): array {
    $user = rawurlencode((string) ($this->settings('zoom_user') ?: 'me'));
    return $this->call('POST', "users/$user/{$this->kind()}s", $payload);
  }

  /**
   * Updates a webinar or meeting.
   */
  public function update(string $kind, string $id, array $payload): void {
    $this->call('PATCH', $kind . 's/' . rawurlencode($id), $payload);
  }

  /**
   * Reads a webinar or meeting.
   */
  public function get(string $kind, string $id): array {
    return $this->call('GET', $kind . 's/' . rawurlencode($id));
  }

  /**
   * Checks the account details: returns the host user's name and email.
   */
  public function check(): string {
    $user = rawurlencode((string) ($this->settings('zoom_user') ?: 'me'));
    $me = $this->call('GET', "users/$user");
    $plan = isset($me['type']) ? [1 => 'Basic', 2 => 'Licensed', 4 => 'Unassigned without Meetings Basic', 99 => 'None'][$me['type']] ?? (string) $me['type'] : '?';
    return sprintf('host %s %s <%s>, user type %s', $me['first_name'] ?? '', $me['last_name'] ?? '', $me['email'] ?? '', $plan);
  }

  /**
   * Calls the API with a fresh or cached access token.
   */
  protected function call(string $method, string $path, ?array $json = NULL): array {
    $options = ['headers' => ['Authorization' => 'Bearer ' . $this->token(), 'Accept' => 'application/json']];
    if ($json !== NULL) {
      $options['json'] = $json;
    }
    try {
      return $this->send($method, self::API . $path, $options);
    }
    catch (ServiceException $e) {
      // An expired or revoked token: get a new one and try once more.
      if ($e->getCode() === 401) {
        $this->cache->delete(self::CACHE_ID);
        $options['headers']['Authorization'] = 'Bearer ' . $this->token();
        return $this->send($method, self::API . $path, $options);
      }
      throw $e;
    }
  }

  /**
   * An access token, kept until shortly before it expires (about an hour).
   */
  protected function token(): string {
    if ($cached = $this->cache->get(self::CACHE_ID)) {
      return $cached->data;
    }
    if (!$this->settings('zoom_account_id') || !$this->settings('zoom_client_id')) {
      throw new ServiceException('Zoom is not set up: enter the account ID and client ID at Configuration » Web services » Zoom and Eventbrite registration.');
    }
    $reply = $this->send('POST', self::TOKEN_URL, [
      'auth' => [(string) $this->settings('zoom_client_id'), $this->secret('zoom_secret_key')],
      'form_params' => [
        'grant_type' => 'account_credentials',
        'account_id' => (string) $this->settings('zoom_account_id'),
      ],
    ]);
    if (empty($reply['access_token'])) {
      throw new ServiceException('Zoom did not give an access token.');
    }
    $life = max(60, (int) ($reply['expires_in'] ?? 3600) - 120);
    $this->cache->set(self::CACHE_ID, $reply['access_token'], time() + $life);
    return $reply['access_token'];
  }

  /**
   * {@inheritdoc}
   */
  protected function errorText(array $body, string $fallback): string {
    $text = $body['message'] ?? $body['reason'] ?? $body['error_description'] ?? $fallback;
    if (!empty($body['errors']) && is_array($body['errors'])) {
      $text .= ' ' . implode(' ', array_map(fn($e) => ($e['field'] ?? '') . ': ' . ($e['message'] ?? ''), $body['errors']));
    }
    if (($body['code'] ?? NULL) === 4711 || str_contains($text, 'scopes')) {
      $text .= ' (Add the missing scopes to the Zoom app in the Zoom App Marketplace, then try again.)';
    }
    return $text;
  }

}

<?php

declare(strict_types=1);

namespace Drupal\lasig_registration;

/**
 * Eventbrite events, venues, tickets and descriptions.
 *
 * Uses the chapter account's private token, held in a Key, and the chapter's
 * organization ID. Events are created as drafts: the Eventbrite page goes
 * live only when someone publishes it in Eventbrite.
 */
class EventbriteClient extends ApiClientBase {

  const SERVICE = 'Eventbrite';
  const API = 'https://www.eventbriteapi.com/v3/';

  /**
   * Whether Eventbrite is switched on and has its account details.
   */
  public function configured(): bool {
    return (bool) $this->settings('eventbrite_enabled')
      && $this->settings('eventbrite_token_key') && $this->settings('eventbrite_organization_id');
  }

  /**
   * Creates a draft event; returns Eventbrite's reply (id, url, status).
   */
  public function createEvent(array $payload): array {
    return $this->call('POST', 'organizations/' . $this->organization() . '/events/', $payload);
  }

  /**
   * Updates an event.
   */
  public function updateEvent(string $id, array $payload): array {
    return $this->call('POST', 'events/' . rawurlencode($id) . '/', $payload);
  }

  /**
   * Reads an event.
   */
  public function getEvent(string $id): array {
    return $this->call('GET', 'events/' . rawurlencode($id) . '/');
  }

  /**
   * Creates a venue; returns its ID.
   */
  public function createVenue(array $payload): string {
    $reply = $this->call('POST', 'organizations/' . $this->organization() . '/venues/', $payload);
    return (string) ($reply['id'] ?? '');
  }

  /**
   * Updates a venue.
   */
  public function updateVenue(string $id, array $payload): void {
    $this->call('POST', 'venues/' . rawurlencode($id) . '/', $payload);
  }

  /**
   * Creates a ticket type; returns its ID.
   */
  public function createTicket(string $event, array $payload): string {
    $reply = $this->call('POST', 'events/' . rawurlencode($event) . '/ticket_classes/', $payload);
    return (string) ($reply['id'] ?? '');
  }

  /**
   * Updates a ticket type.
   */
  public function updateTicket(string $event, string $ticket, array $payload): void {
    $this->call('POST', 'events/' . rawurlencode($event) . '/ticket_classes/' . rawurlencode($ticket) . '/', $payload);
  }

  /**
   * Sets the description shown on the event page.
   *
   * Eventbrite keeps descriptions as numbered versions of "structured
   * content": read the current version number, then send the next one.
   */
  public function setDescription(string $event, string $html): void {
    $path = 'events/' . rawurlencode($event) . '/structured_content/';
    $current = $this->call('GET', $path . '?purpose=listing');
    $version = (int) ($current['page_version_number'] ?? 0) + 1;
    $this->call('POST', $path . $version . '/', [
      'modules' => [
        [
          'type' => 'text',
          'data' => ['body' => ['type' => 'text', 'text' => $html, 'alignment' => 'left']],
        ],
      ],
      'publish' => TRUE,
      'purpose' => 'listing',
    ]);
  }

  /**
   * Checks the token: returns the organizations it can use.
   *
   * @return array
   *   Organization ID => name.
   */
  public function organizations(): array {
    $reply = $this->call('GET', 'users/me/organizations/');
    $orgs = [];
    foreach ($reply['organizations'] ?? [] as $org) {
      $orgs[(string) $org['id']] = (string) ($org['name'] ?? '');
    }
    return $orgs;
  }

  /**
   * The chapter organization ID.
   */
  protected function organization(): string {
    $id = trim((string) $this->settings('eventbrite_organization_id'));
    if ($id === '') {
      throw new ServiceException('No Eventbrite organization is set. Run "drush lasig-registration:check" to list them, then enter it in the settings.');
    }
    return rawurlencode($id);
  }

  /**
   * Calls the API with the private token.
   */
  protected function call(string $method, string $path, ?array $json = NULL): array {
    $options = ['headers' => ['Authorization' => 'Bearer ' . $this->secret('eventbrite_token_key'), 'Accept' => 'application/json']];
    if ($json !== NULL) {
      $options['json'] = $json;
    }
    return $this->send($method, self::API . $path, $options);
  }

  /**
   * {@inheritdoc}
   */
  protected function errorText(array $body, string $fallback): string {
    $text = $body['error_description'] ?? $body['error'] ?? $fallback;
    if (($body['error'] ?? '') === 'INVALID_AUTH') {
      $text .= ' (Check the Eventbrite private token in its Key.)';
    }
    return $text;
  }

}

<?php

declare(strict_types=1);

namespace Drupal\lasig_registration;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\node\NodeInterface;
use Psr\Log\LoggerInterface;

/**
 * Creates and updates an event's Zoom and Eventbrite pages.
 *
 * What was created for each event (IDs, addresses, and a fingerprint of what
 * was last sent) is kept in the key-value store under the node ID, not in
 * node fields, so creating or updating a page never saves the node.
 */
class RegistrationManager {

  const SERVICES = ['zoom' => 'Zoom', 'eventbrite' => 'Eventbrite'];

  public function __construct(
    protected PayloadBuilder $builder,
    protected ZoomClient $zoom,
    protected EventbriteClient $eventbrite,
    protected KeyValueFactoryInterface $keyValue,
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
    protected MessengerInterface $messenger,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Whether a service is switched on and set up.
   */
  public function configured(string $service): bool {
    return $service === 'zoom' ? $this->zoom->configured() : $this->eventbrite->configured();
  }

  /**
   * What the site knows about an event's pages.
   *
   * @return array
   *   'zoom' and/or 'eventbrite' records, each with at least id and hash.
   */
  public function state(NodeInterface $node): array {
    return $node->isNew() ? [] : (array) $this->store()->get((string) $node->id(), []);
  }

  /**
   * Everything that would be sent, and what is wrong with it.
   */
  public function preview(NodeInterface $node): array {
    $facts = $this->builder->facts($node);
    $problems = $this->builder->problems($facts, $this->now());
    $state = $this->state($node);
    $preview = ['facts' => $facts, 'problems' => $problems, 'zoom' => NULL, 'eventbrite' => NULL];
    if (!$problems['errors']) {
      $preview['zoom'] = $this->builder->zoom($facts);
      $preview['eventbrite'] = $this->eventbritePayloads($facts, $state['zoom']['registration_url'] ?? '');
    }
    return $preview;
  }

  /**
   * Whether a linked page differs from the event as it is now.
   */
  public function outOfDate(NodeInterface $node, string $service): bool {
    $state = $this->state($node)[$service] ?? NULL;
    if (!$state) {
      return FALSE;
    }
    $preview = $this->preview($node);
    if (!$preview[$service]) {
      return FALSE;
    }
    return $this->builder->fingerprint($preview[$service]) !== ($state['hash'] ?? '');
  }

  /**
   * Creates the page if there is none, else updates it.
   *
   * @return string
   *   What was done, for the editor.
   *
   * @throws \Drupal\lasig_registration\ServiceException
   */
  public function push(NodeInterface $node, string $service): string {
    if ($node->isNew()) {
      throw new ServiceException('Save the event first.');
    }
    if (!$this->configured($service)) {
      throw new ServiceException(sprintf('%s is not set up yet.', self::SERVICES[$service]));
    }
    $preview = $this->preview($node);
    if ($preview['problems']['errors']) {
      throw new ServiceException(implode(' ', $preview['problems']['errors']));
    }
    $all = $this->state($node);
    $state = $all[$service] ?? [];
    $message = $service === 'zoom'
      ? $this->pushZoom($state, $preview['zoom'])
      : $this->pushEventbrite($state, $preview['eventbrite']);
    $state['hash'] = $this->builder->fingerprint($preview[$service]);
    $state['synced'] = $this->time->getRequestTime();
    $all[$service] = $state;
    $this->store()->set((string) $node->id(), $all);
    Cache::invalidateTags($node->getCacheTags());
    $this->logger->info('@title (node @nid): @message', ['@title' => $node->label(), '@nid' => $node->id(), '@message' => $message]);

    // A hybrid event's Eventbrite description carries the Zoom link, so a new
    // Zoom page makes the Eventbrite page out of date.
    if ($service === 'zoom' && isset($all['eventbrite']) && $this->outOfDate($node, 'eventbrite')) {
      $message .= ' ' . $this->push($node, 'eventbrite');
    }
    return $message;
  }

  /**
   * Re-reads the pages from the services, for their current status.
   *
   * @return string[]
   *   One line per linked page.
   */
  public function refresh(NodeInterface $node): array {
    $all = $this->state($node);
    $lines = [];
    foreach ($all as $service => $state) {
      try {
        if ($service === 'zoom') {
          $reply = $this->zoom->get($state['kind'] ?? $this->zoom->kind(), (string) $state['id']);
          $state['registration_url'] = $reply['registration_url'] ?? ($state['registration_url'] ?? '');
          $state['status'] = $reply['status'] ?? '';
          $lines[] = sprintf('Zoom %s %s: %s.', $state['kind'] ?? 'webinar', $state['id'], $state['status'] ?: 'found');
        }
        else {
          $reply = $this->eventbrite->getEvent((string) $state['id']);
          $state['url'] = $reply['url'] ?? ($state['url'] ?? '');
          $state['status'] = $reply['status'] ?? '';
          $lines[] = sprintf('Eventbrite event %s: %s.', $state['id'], $state['status'] ?: 'found');
        }
        $state['missing'] = FALSE;
      }
      catch (ServiceException $e) {
        if ($e->getCode() === 404) {
          $state['missing'] = TRUE;
          $lines[] = sprintf('%s no longer has this page. Unlink it to make a new one.', self::SERVICES[$service]);
        }
        else {
          $lines[] = $e->getMessage();
        }
      }
      $all[$service] = $state;
    }
    if ($all) {
      $this->store()->set((string) $node->id(), $all);
      Cache::invalidateTags($node->getCacheTags());
    }
    return $lines;
  }

  /**
   * Forgets a page (or all of an event's pages). The page itself stays.
   */
  public function forget(NodeInterface $node, ?string $service): void {
    if ($service === NULL) {
      $this->store()->delete((string) $node->id());
    }
    else {
      $all = $this->state($node);
      unset($all[$service]);
      $all ? $this->store()->set((string) $node->id(), $all) : $this->store()->delete((string) $node->id());
    }
    Cache::invalidateTags($node->getCacheTags());
  }

  /**
   * After an event is saved: updates linked pages that are now out of date.
   */
  public function updateOnSave(NodeInterface $node): void {
    if (!$this->configFactory->get('lasig_registration.settings')->get('update_on_save')) {
      return;
    }
    // Zoom first, so a hybrid event's Eventbrite description gets its link.
    foreach (array_keys(self::SERVICES) as $service) {
      if (empty($this->state($node)[$service]) || !$this->configured($service) || !$this->outOfDate($node, $service)) {
        continue;
      }
      try {
        $this->messenger->addStatus($this->push($node, $service));
      }
      catch (ServiceException $e) {
        $this->messenger->addWarning(sprintf('The %s page was not updated: %s', self::SERVICES[$service], $e->getMessage()));
        $this->logger->warning('@title (node @nid): @service update failed: @message', ['@title' => $node->label(), '@nid' => $node->id(), '@service' => $service, '@message' => $e->getMessage()]);
      }
    }
  }

  /**
   * Links for the public event page.
   *
   * The Zoom registration link appears as soon as it exists. The Eventbrite
   * link appears only once the event has been published on Eventbrite, since
   * a draft's page cannot be seen by the public.
   *
   * @return array
   *   Each with title and url.
   */
  public function publicLinks(NodeInterface $node): array {
    $state = $this->state($node);
    $links = [];
    if (!empty($state['zoom']['registration_url']) && empty($state['zoom']['missing'])) {
      $links[] = ['title' => 'Register on Zoom', 'url' => $state['zoom']['registration_url']];
    }
    if (!empty($state['eventbrite']['url']) && in_array($state['eventbrite']['status'] ?? '', ['live', 'started'], TRUE) && empty($state['eventbrite']['missing'])) {
      $links[] = ['title' => 'Get tickets on Eventbrite', 'url' => $state['eventbrite']['url']];
    }
    return $links;
  }

  /**
   * Sends the Zoom webinar or meeting.
   */
  protected function pushZoom(array &$state, array $payload): string {
    if (empty($state['id'])) {
      $reply = $this->zoom->create($payload);
      $state = [
        'kind' => $this->zoom->kind(),
        'id' => (string) ($reply['id'] ?? ''),
        'registration_url' => (string) ($reply['registration_url'] ?? ''),
        'status' => (string) ($reply['status'] ?? ''),
      ];
      if ($state['id'] === '') {
        throw new ServiceException('Zoom did not return an ID for the new ' . $this->zoom->kind() . '.');
      }
      return sprintf('Created Zoom %s %s.', $state['kind'], $state['id']) . ($state['registration_url'] === '' ? ' Zoom gave no registration address; check that registration is allowed on the account.' : '');
    }
    $this->zoom->update($state['kind'], $state['id'], $payload);
    return sprintf('Updated Zoom %s %s.', $state['kind'], $state['id']);
  }

  /**
   * Sends the Eventbrite venue, event, ticket and description.
   */
  protected function pushEventbrite(array &$state, array $payloads): string {
    $hash = fn($part) => $this->builder->fingerprint([$part]);
    $event = $payloads['event'];

    if ($payloads['venue']) {
      if (empty($state['venue_id'])) {
        $state['venue_id'] = $this->eventbrite->createVenue($payloads['venue']);
      }
      elseif (($state['venue_hash'] ?? '') !== $hash($payloads['venue'])) {
        $this->eventbrite->updateVenue($state['venue_id'], $payloads['venue']);
      }
      $state['venue_hash'] = $hash($payloads['venue']);
      $event['event']['venue_id'] = $state['venue_id'];
    }

    $created = empty($state['id']);
    $reply = $created ? $this->eventbrite->createEvent($event) : $this->eventbrite->updateEvent($state['id'], $event);
    if ($created) {
      $state['id'] = (string) ($reply['id'] ?? '');
      if ($state['id'] === '') {
        throw new ServiceException('Eventbrite did not return an ID for the new event.');
      }
    }
    $state['url'] = (string) ($reply['url'] ?? ($state['url'] ?? ''));
    $state['status'] = (string) ($reply['status'] ?? ($state['status'] ?? 'draft'));

    if (empty($state['ticket_id'])) {
      $state['ticket_id'] = $this->eventbrite->createTicket($state['id'], $payloads['ticket']);
    }
    elseif (($state['ticket_hash'] ?? '') !== $hash($payloads['ticket'])) {
      $this->eventbrite->updateTicket($state['id'], $state['ticket_id'], $payloads['ticket']);
    }
    $state['ticket_hash'] = $hash($payloads['ticket']);

    if (($state['description_hash'] ?? '') !== $hash($payloads['description'])) {
      $this->eventbrite->setDescription($state['id'], $payloads['description']);
      $state['description_hash'] = $hash($payloads['description']);
    }

    return $created
      ? sprintf('Created Eventbrite draft %s. Check it and publish it on Eventbrite; the event page links to it once it is live.', $state['id'])
      : sprintf('Updated Eventbrite event %s.', $state['id']);
  }

  /**
   * The Eventbrite pieces: event, venue (or NULL), ticket, description.
   */
  protected function eventbritePayloads(array $facts, string $zoom_url): array {
    $venue = NULL;
    if ($facts['format'] !== 'online') {
      $venue = $this->builder->venue($facts['venue'])['venue'] ?? NULL;
    }
    return [
      'event' => $this->builder->eventbriteEvent($facts),
      'venue' => $venue,
      'ticket' => $this->builder->eventbriteTicket($facts),
      'description' => $this->builder->eventbriteDescription($facts, $zoom_url),
    ];
  }

  /**
   * The current time.
   */
  protected function now(): \DateTimeImmutable {
    return new \DateTimeImmutable('@' . $this->time->getRequestTime());
  }

  /**
   * The key-value collection.
   */
  protected function store(): KeyValueStoreInterface {
    return $this->keyValue->get('lasig_registration');
  }

}

<?php

declare(strict_types=1);

namespace Drupal\lasig_registration;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\lasig_event\AgendaBuilder;
use Drupal\node\NodeInterface;

/**
 * Turns an event into what Zoom and Eventbrite are sent.
 *
 * Nothing here calls either service, so what will be sent can be previewed
 * and checked first. The event is read once into a plain array (see
 * facts()); everything else works on that array.
 */
class PayloadBuilder {

  /**
   * Zoom's limits: topic and agenda lengths.
   */
  const ZOOM_TOPIC_MAX = 200;
  const ZOOM_AGENDA_MAX = 2000;

  /**
   * Eventbrite's limit on the summary under the event title.
   */
  const EVENTBRITE_SUMMARY_MAX = 140;

  /**
   * Length used when the agenda gives no end: two hours.
   */
  const DEFAULT_MINUTES = 120;

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected AgendaBuilder $agenda,
  ) {}

  /**
   * Reads what the pages need from an event.
   *
   * @return array
   *   Keys: title, start (UTC, Y-m-d\TH:i:s, or ''), flyer and description
   *   (HTML), agenda (text), format, venue, capacity, url (the event page).
   */
  public function facts(NodeInterface $node): array {
    $value = fn(string $field) => $node->hasField($field) && !$node->get($field)->isEmpty() ? (string) $node->get($field)->value : '';
    $url = '';
    if (!$node->isNew()) {
      try {
        $url = $node->toUrl('canonical', ['absolute' => TRUE])->toString();
      }
      catch (\Exception) {
      }
    }
    return [
      'title' => trim((string) $node->label()),
      'start' => $value('field_event_start'),
      'flyer' => $value('field_flyer_description'),
      'description' => $value('field_event_description'),
      'agenda' => $value('field_event_schedule'),
      'format' => $value('field_reg_format') ?: 'online',
      'venue' => $value('field_reg_venue'),
      'capacity' => (int) $value('field_reg_capacity'),
      'url' => $url,
    ];
  }

  /**
   * Problems that stop a page being made, and things worth a look.
   *
   * @return array
   *   'errors' (nothing can be sent) and 'warnings' (it can, but check),
   *   each a list of sentences.
   */
  public function problems(array $facts, ?\DateTimeImmutable $now = NULL): array {
    $errors = $warnings = [];
    if ($facts['title'] === '') {
      $errors[] = 'The event has no title.';
    }
    if ($facts['start'] === '') {
      $errors[] = 'The event has no start date and time.';
    }
    elseif ($this->start($facts) < ($now ?? new \DateTimeImmutable())) {
      $errors[] = 'The event start is in the past.';
    }
    if (trim(strip_tags($facts['flyer'])) === '') {
      $errors[] = 'The flyer text has not been written yet. Save the event, or use "Generate text now" on the Edit tab, first.';
    }
    if (trim(strip_tags($facts['description'])) === '') {
      $warnings[] = 'The event description has not been written yet, so the pages will only have the flyer text.';
    }
    if ($facts['format'] !== 'online') {
      if (trim($facts['venue']) === '') {
        $errors[] = 'In-person and hybrid events need a venue.';
      }
      else {
        $venue = $this->venue($facts['venue']);
        if (isset($venue['error'])) {
          $errors[] = $venue['error'];
        }
      }
    }
    if ($this->minutes($facts) === self::DEFAULT_MINUTES && !$this->agendaEnd($facts)) {
      $warnings[] = 'The agenda has no end time, so the event is set to two hours.';
    }
    return ['errors' => $errors, 'warnings' => $warnings];
  }

  /**
   * The Zoom webinar or meeting.
   */
  public function zoom(array $facts): array {
    $settings = $this->configFactory->get('lasig_registration.settings');
    $webinar = $settings->get('zoom_kind') !== 'meeting';
    $agenda = $this->plain($facts['flyer']);
    if (($description = $this->plain($facts['description'])) !== '') {
      $agenda .= "\n\n" . $description;
    }
    if ($facts['url'] !== '') {
      $agenda .= "\n\nMore: " . $facts['url'];
    }
    $payload = [
      'topic' => $this->cut($facts['title'], self::ZOOM_TOPIC_MAX),
      // 5 is a scheduled webinar, 2 a scheduled meeting.
      'type' => $webinar ? 5 : 2,
      'start_time' => $this->start($facts)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
      'timezone' => $this->agenda->timezone()->getName(),
      'duration' => $this->minutes($facts),
      'agenda' => $this->cut($agenda, self::ZOOM_AGENDA_MAX),
      'settings' => [
        // Registration required and approved automatically.
        'approval_type' => 0,
        'registrants_email_notification' => TRUE,
      ],
    ];
    if (!$webinar) {
      $payload['settings']['registration_type'] = 1;
      $payload['settings']['join_before_host'] = FALSE;
      $payload['settings']['waiting_room'] = FALSE;
    }
    return $payload;
  }

  /**
   * The Eventbrite event itself (not its description or tickets).
   */
  public function eventbriteEvent(array $facts): array {
    $settings = $this->configFactory->get('lasig_registration.settings');
    $start = $this->start($facts);
    $end = $start->modify(sprintf('+%d minutes', $this->minutes($facts)));
    $utc = new \DateTimeZone('UTC');
    $zone = $this->agenda->timezone()->getName();
    return [
      'event' => [
        'name' => ['html' => htmlspecialchars($facts['title'], ENT_QUOTES)],
        'summary' => $this->summary($facts['flyer']),
        'start' => ['timezone' => $zone, 'utc' => $start->setTimezone($utc)->format('Y-m-d\TH:i:s\Z')],
        'end' => ['timezone' => $zone, 'utc' => $end->setTimezone($utc)->format('Y-m-d\TH:i:s\Z')],
        'currency' => (string) ($settings->get('eventbrite_currency') ?: 'USD'),
        'online_event' => $facts['format'] === 'online',
        'listed' => (bool) $settings->get('eventbrite_listed'),
        'shareable' => TRUE,
        'capacity' => $this->capacity($facts),
      ],
    ];
  }

  /**
   * The free ticket type.
   */
  public function eventbriteTicket(array $facts): array {
    $name = (string) ($this->configFactory->get('lasig_registration.settings')->get('eventbrite_ticket_name') ?: 'General admission');
    return [
      'ticket_class' => [
        'name' => $name,
        'free' => TRUE,
        'quantity_total' => $this->capacity($facts),
      ],
    ];
  }

  /**
   * The Eventbrite description: flyer, description, agenda and links.
   *
   * @param string $zoom_url
   *   The Zoom registration address, added for hybrid events.
   */
  public function eventbriteDescription(array $facts, string $zoom_url = ''): string {
    $html = $this->simpleHtml($facts['flyer']) . $this->simpleHtml($facts['description']);
    $lines = array_filter(array_map('trim', preg_split('/\R/', $facts['agenda'])));
    if ($lines) {
      $zone = $this->zoneLabel();
      $html .= '<p><strong>Agenda (' . $zone . ')</strong></p><ul>';
      foreach ($lines as $line) {
        $html .= '<li>' . htmlspecialchars(preg_replace('/\s{2,}/', ' – ', $line), ENT_QUOTES) . '</li>';
      }
      $html .= '</ul>';
    }
    if ($zoom_url !== '' && $facts['format'] === 'hybrid') {
      $html .= '<p>Joining online instead? <a href="' . htmlspecialchars($zoom_url, ENT_QUOTES) . '">Register for the Zoom webinar</a>.</p>';
    }
    if ($facts['url'] !== '') {
      $html .= '<p>More about this event: <a href="' . htmlspecialchars($facts['url'], ENT_QUOTES) . '">' . htmlspecialchars($facts['url'], ENT_QUOTES) . '</a></p>';
    }
    return $html;
  }

  /**
   * The Eventbrite venue, from the venue box.
   *
   * @return array
   *   ['venue' => [...]] ready to send, or ['error' => sentence].
   */
  public function venue(string $text): array {
    $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $text)), 'strlen'));
    if (count($lines) < 3) {
      return ['error' => 'The venue needs at least three lines: the venue name, the street, and "City, ST 90000".'];
    }
    $last = array_pop($lines);
    if (!preg_match('/^(.+?),\s*([A-Za-z]{2})\.?\s+(\d{5}(?:-\d{4})?)$/', $last, $m)) {
      return ['error' => sprintf('The last venue line, "%s", should look like "Los Angeles, CA 90007".', $last)];
    }
    $name = array_shift($lines);
    return [
      'venue' => [
        'name' => $name,
        'address' => [
          'address_1' => $lines[0],
          'address_2' => implode(', ', array_slice($lines, 1)),
          'city' => trim($m[1]),
          'region' => strtoupper($m[2]),
          'postal_code' => $m[3],
          'country' => 'US',
        ],
      ],
    ];
  }

  /**
   * A fingerprint of everything sent, to tell when a page is out of date.
   */
  public function fingerprint(array $payloads): string {
    return hash('sha256', json_encode($payloads, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  }

  /**
   * The start in the event time zone.
   */
  public function start(array $facts): \DateTimeImmutable {
    return (new \DateTimeImmutable($facts['start'], new \DateTimeZone('UTC')))->setTimezone($this->agenda->timezone());
  }

  /**
   * Length in minutes: up to the agenda's last time, else two hours.
   */
  public function minutes(array $facts): int {
    $end = $this->agendaEnd($facts);
    return $end ?? self::DEFAULT_MINUTES;
  }

  /**
   * Minutes from the start to the last time in the agenda, if it has one.
   */
  protected function agendaEnd(array $facts): ?int {
    if ($facts['start'] === '' || trim($facts['agenda']) === '') {
      return NULL;
    }
    $start = $this->start($facts);
    $last = NULL;
    foreach (preg_split('/\R/', $facts['agenda']) as $line) {
      if (preg_match('/^\s*(\d{1,2}):(\d{2})\s*([ap])\.?m\.?/i', $line, $m)) {
        $hour = (int) $m[1] % 12 + (strtolower($m[3]) === 'p' ? 12 : 0);
        $time = $start->setTime($hour, (int) $m[2]);
        // An agenda that runs past midnight.
        if ($time < $start->modify('-1 hour')) {
          $time = $time->modify('+1 day');
        }
        $last = $time;
      }
    }
    if (!$last) {
      return NULL;
    }
    $minutes = (int) round(($last->getTimestamp() - $start->getTimestamp()) / 60);
    return $minutes >= 15 && $minutes <= 720 ? $minutes : NULL;
  }

  /**
   * Tickets: the event's own limit, else the site default.
   */
  protected function capacity(array $facts): int {
    $default = (int) $this->configFactory->get('lasig_registration.settings')->get('default_capacity');
    return $facts['capacity'] > 0 ? $facts['capacity'] : max(1, $default ?: 100);
  }

  /**
   * The summary under the Eventbrite title: the flyer's opening, cut short.
   */
  protected function summary(string $flyer): string {
    $text = $this->plain($flyer);
    $text = preg_replace('/\s+/', ' ', $text);
    if (mb_strlen($text) <= self::EVENTBRITE_SUMMARY_MAX) {
      return $text;
    }
    // Whole sentences if they fit, else whole words.
    $sentences = preg_split('/(?<=[.!?])\s+/', $text);
    $out = '';
    foreach ($sentences as $sentence) {
      if (mb_strlen(trim($out . ' ' . $sentence)) > self::EVENTBRITE_SUMMARY_MAX) {
        break;
      }
      $out = trim($out . ' ' . $sentence);
    }
    return $out !== '' ? $out : $this->cut($text, self::EVENTBRITE_SUMMARY_MAX);
  }

  /**
   * HTML to plain text, keeping paragraph breaks.
   */
  public function plain(string $html): string {
    $html = $this->dropCode($html);
    $html = preg_replace('#<br\s*/?>#i', "\n", $html);
    $html = preg_replace('#</(p|li|h[1-6]|div)>#i', "\n\n", $html);
    $html = preg_replace('#<li[^>]*>#i', '- ', $html);
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace("/[ \t]+/", ' ', $text);
    $text = preg_replace("/ *\n */", "\n", $text);
    return trim(preg_replace("/\n{3,}/", "\n\n", $text));
  }

  /**
   * HTML limited to what Eventbrite's text module shows.
   */
  public function simpleHtml(string $html): string {
    $html = strip_tags($this->dropCode($html), '<p><br><strong><b><em><i><a><ul><ol><li>');
    // Drop attributes except a link's address.
    $html = preg_replace_callback('#<(\w+)(\s[^>]*)?>#', function (array $m) {
      $tag = strtolower($m[1]);
      if ($tag === 'a' && isset($m[2]) && preg_match('#href\s*=\s*"(https?://[^"]+)"#i', $m[2], $href)) {
        return '<a href="' . $href[1] . '">';
      }
      return '<' . $tag . '>';
    }, $html);
    $html = trim($html);
    if ($html !== '' && !preg_match('#^<(p|ul|ol)>#', $html)) {
      $html = '<p>' . $html . '</p>';
    }
    return $html;
  }

  /**
   * Removes scripts, styles and comments with their contents.
   */
  protected function dropCode(string $html): string {
    return preg_replace(['#<(script|style)\b[^>]*>.*?</\1\s*>#is', '#<!--.*?-->#s'], '', $html);
  }

  /**
   * Cuts text to a length at a word, adding an ellipsis.
   */
  protected function cut(string $text, int $max): string {
    if (mb_strlen($text) <= $max) {
      return $text;
    }
    $cut = mb_substr($text, 0, $max - 1);
    $space = mb_strrpos($cut, ' ');
    if ($space !== FALSE && $space > $max * 0.6) {
      $cut = mb_substr($cut, 0, $space);
    }
    return rtrim($cut, " ,;:-") . '…';
  }

  /**
   * "Pacific time" for Los Angeles, else the zone name.
   */
  protected function zoneLabel(): string {
    $name = $this->agenda->timezone()->getName();
    return $name === 'America/Los_Angeles' ? 'Pacific time' : str_replace('_', ' ', $name);
  }

}

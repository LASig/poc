<?php

declare(strict_types=1);

namespace Drupal\lasig_event;

use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Builds an event's agenda from its start time and the agenda template.
 *
 * The template has one line per item, "minutes after the start|label":
 *
 * @code
 * 0|Introductions
 * 10|Presentation
 * 70|Q&A
 * 120|End
 * @endcode
 *
 * A 7:00 pm start gives "7:00 pm  Introductions", "7:10 pm  Presentation"...
 * No AI is involved, so the agenda is instant and always follows the template.
 */
class AgendaBuilder {

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Builds the agenda text.
   *
   * @param string|null $stored_start
   *   The start as stored by a datetime field: Y-m-d\TH:i:s in UTC.
   *
   * @return string
   *   One line per item, or '' when there is no start time.
   */
  public function build(?string $stored_start): string {
    if (!$stored_start) {
      return '';
    }
    $start = (new \DateTimeImmutable($stored_start, new \DateTimeZone('UTC')))
      ->setTimezone($this->timezone());

    $lines = [];
    $template = (string) $this->configFactory->get('lasig_event.settings')->get('agenda_template');
    foreach (preg_split('/\R/', $template) as $line) {
      $parts = array_map('trim', explode('|', $line, 2));
      if (count($parts) !== 2 || !is_numeric($parts[0]) || $parts[1] === '') {
        continue;
      }
      $time = $start->modify(sprintf('%+d minutes', (int) $parts[0]));
      $lines[] = $time->format('g:i a') . '  ' . $parts[1];
    }
    return implode("\n", $lines);
  }

  /**
   * The time zone chapter events happen in.
   *
   * Fixed in the module's settings (America/Los_Angeles by default), so the
   * agenda and the event time shown on the page always agree, whatever the
   * site's or the viewer's own time zone is.
   */
  public function timezone(): \DateTimeZone {
    $name = (string) $this->configFactory->get('lasig_event.settings')->get('timezone');
    try {
      return new \DateTimeZone($name !== '' ? $name : 'America/Los_Angeles');
    }
    catch (\Exception) {
      return new \DateTimeZone('America/Los_Angeles');
    }
  }

}

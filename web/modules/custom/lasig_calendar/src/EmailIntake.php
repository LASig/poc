<?php

declare(strict_types=1);

namespace Drupal\lasig_calendar;

use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\lasig_event\AgendaBuilder;
use Drupal\lasig_event\InputCleaner;
use Drupal\node\NodeInterface;
use Psr\Log\LoggerInterface;

/**
 * Turns a pasted announcement email into calendar items.
 *
 * 1. The email is cleaned and fingerprinted. An email seen before is not
 *    processed again (unless forced), including one judged not legitimate.
 * 2. Screening: a simple model decides whether the email announces a
 *    legitimate, relevant event.
 * 3. Extraction (legitimate emails only): a more capable model returns the
 *    event and each dated milestone (deadlines, early-bird rates).
 * 4. Each item becomes a Community event. It is published when every
 *    required field was found and auto-publishing is on; otherwise it stays
 *    unpublished with the missing fields listed.
 *
 * Every email gets a "Calendar email" record (never published) with the
 * verdict, the reason, and what the models returned.
 */
class EmailIntake {

  /**
   * The web page being processed, if any (used for the fallback link).
   */
  protected ?array $source = NULL;

  /**
   * Fields every calendar item needs before it can be published.
   */
  public const REQUIRED = ['title', 'date', 'description', 'location', 'more_info_url'];

  public function __construct(
    protected AiProviderPluginManager $aiProvider,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
    protected LoggerInterface $logger,
    protected AgendaBuilder $agenda,
    protected PageFetcher $fetcher,
  ) {}

  /**
   * Adds the event(s) found on a web page, following links from hub pages.
   *
   * A page dedicated to one event is processed like an email. A hub page
   * (home page, listing, newsletter, archive) is not: a small model picks the
   * link(s) to the event's own page, which are fetched and checked in turn,
   * up to the configured number of links deep and number of events.
   *
   * @return array[]
   *   One result per event page, in the shape process() returns.
   */
  public function processUrl(string $url, bool $force = FALSE): array {
    $settings = $this->configFactory->get('lasig_calendar.settings');
    $max_hops = max(0, (int) ($settings->get('max_hops') ?? 2));
    $max_events = max(1, (int) ($settings->get('max_events') ?? 5));

    $results = [];
    $queue = [[trim($url), 0, []]];
    $seen = [];
    while ($queue && count($results) < $max_events) {
      [$address, $depth, $path] = array_shift($queue);
      if (isset($seen[$address])) {
        continue;
      }
      $seen[$address] = TRUE;

      if (!$force && ($previous = $this->findIntake($this->urlFingerprint($address)))) {
        $results[] = $this->duplicate($previous);
        continue;
      }
      try {
        $page = $this->fetcher->fetch($address);
      }
      catch (\Throwable $e) {
        $results[] = ['status' => 'error', 'message' => "Could not read $address: " . $e->getMessage(), 'intake' => NULL, 'items' => []];
        continue;
      }

      $type = 'event';
      if ($depth < $max_hops) {
        try {
          [$nav] = $this->ask('screen', $this->navigatePrompt($page));
          $type = in_array($nav['type'] ?? '', ['event', 'hub', 'not_event'], TRUE) ? $nav['type'] : 'event';
        }
        catch (\Throwable $e) {
          $nav = ['reason' => $e->getMessage()];
        }
        if ($type === 'hub') {
          foreach (array_slice((array) ($nav['follow'] ?? []), 0, $max_events) as $number) {
            $link = $page['links'][((int) $number) - 1] ?? NULL;
            if ($link) {
              $queue[] = [$link['url'], $depth + 1, [...$path, $page['url']]];
            }
          }
          if (empty($nav['follow'])) {
            $results[] = ['status' => 'needs_review', 'message' => "$address looks like a listing page, but no link to an event was found on it.", 'intake' => NULL, 'items' => []];
          }
          continue;
        }
        if ($type === 'not_event') {
          $results[] = ['status' => 'not_legitimate', 'message' => "$address does not describe an event. " . ($nav['reason'] ?? ''), 'intake' => NULL, 'items' => []];
          continue;
        }
      }

      $intro = 'Web page: ' . $page['url'] . ($page['title'] !== '' ? "\nPage title: " . $page['title'] : '');
      $results[] = $this->process($intro . "\n\n" . $page['text'], $force, [
        'url' => $page['url'],
        'requested' => $address,
        'title' => $page['title'],
        'followed_from' => $path,
      ]);
    }
    if (!$results) {
      $results[] = ['status' => 'error', 'message' => 'Nothing could be processed from that address.', 'intake' => NULL, 'items' => []];
    }
    return $results;
  }

  /**
   * Processes one email.
   *
   * @param string $email
   *   The pasted email (headers optional).
   * @param bool $force
   *   Process even if seen before, and skip the legitimacy check.
   *
   * @return array
   *   'status': duplicate | not_legitimate | needs_review | created | error;
   *   'message': a sentence for the editor; 'intake': the record node;
   *   'items': list of ['node' => NodeInterface, 'missing' => string[]].
   */
  public function process(string $email, bool $force = FALSE, ?array $source = NULL): array {
    // An "email" that is only a web address is handled as a page.
    if ($source === NULL && preg_match('#^\s*(https?://\S+)\s*$#i', $email, $m)) {
      $results = $this->processUrl($m[1], $force);
      return count($results) === 1 ? $results[0] : $this->combine($results);
    }

    $email = InputCleaner::block($email);
    if ($email === '') {
      return ['status' => 'error', 'message' => 'The email is empty.', 'intake' => NULL, 'items' => []];
    }
    $hash = $source ? $this->urlFingerprint($source['url']) : $this->fingerprint($email);

    $previous = $this->findIntake($hash);
    if ($previous && !$force) {
      return $this->duplicate($previous);
    }

    $values = [
      'type' => 'calendar_intake',
      'title' => $source && $source['title'] !== '' ? mb_substr($source['title'], 0, 200) : $this->subject($email),
      'status' => 0,
      'field_intake_email' => $email,
      'field_intake_hash' => $hash,
    ];
    if ($source) {
      $values['field_intake_url'] = ['uri' => $source['url']];
    }
    $intake = $previous ?? $this->storage()->create($values);
    $record = ['processed' => date('c'), 'forced' => $force, 'source' => $source ?? 'pasted email'];
    $this->source = $source;

    try {
      // Stage 1: screening.
      if ($force) {
        $record['screen'] = 'skipped (forced)';
      }
      else {
        [$screen, $raw, $model] = $this->ask('screen', $this->screenPrompt($email, $source));
        $record['screen'] = ['model' => $model, 'reply' => $raw];
        $legitimate = !empty($screen['legitimate']);
        $confidence = strtolower((string) ($screen['confidence'] ?? 'low'));
        $reason = trim((string) ($screen['reason'] ?? ''));

        if (!$legitimate || $confidence === 'low') {
          $verdict = (!$legitimate && $confidence !== 'low') ? 'not_legitimate' : 'needs_review';
          $this->saveIntake($intake, $verdict, $reason, $record);
          return [
            'status' => $verdict,
            'message' => $verdict === 'not_legitimate'
              ? 'Judged not legitimate, so nothing was added. It is flagged and will not be processed again. Reason: ' . $reason
              : 'The screening was unsure, so nothing was added. Check the email and use "Process again" if it is a real event. Reason: ' . $reason,
            'intake' => $intake,
            'items' => [],
          ];
        }
      }

      // Stage 2: extraction.
      [$data, $raw, $model] = $this->ask('extract', $this->extractPrompt($email, $source));
      $record['extract'] = ['model' => $model, 'reply' => $raw];
      if (empty($data['event']) || !is_array($data['event'])) {
        throw new \RuntimeException('The extraction did not return an event.');
      }

      $this->saveIntake($intake, 'legitimate', $reason ?? 'Processed without screening.', $record);
      $items = [];
      $main = $this->createItem($data['event'], 'event', NULL, $intake);
      $items[] = $main;
      foreach ($data['milestones'] ?? [] as $milestone) {
        if (is_array($milestone)) {
          $milestone += ['location' => $data['event']['location'] ?? NULL, 'more_info_url' => $data['event']['more_info_url'] ?? NULL];
          $items[] = $this->createItem($milestone, (string) ($milestone['kind'] ?? 'deadline'), $main['node'], $intake);
        }
      }

      $record['items'] = array_map(fn($i) => ['nid' => $i['node']->id(), 'published' => $i['node']->isPublished(), 'missing' => $i['missing'], 'existing' => $i['existing']], $items);
      $this->saveIntake($intake, 'legitimate', $reason ?? 'Processed without screening.', $record);

      $published = count(array_filter($items, fn($i) => $i['node']->isPublished()));
      return [
        'status' => 'created',
        'message' => sprintf('%d calendar item(s) from this email: %d published, %d held for missing information.', count($items), $published, count($items) - $published),
        'intake' => $intake,
        'items' => $items,
      ];
    }
    catch (\Throwable $e) {
      $this->logger->error('Calendar email "@title": @message', ['@title' => $intake->label(), '@message' => $e->getMessage()]);
      $record['error'] = $e->getMessage();
      $this->saveIntake($intake, 'error', $e->getMessage(), $record);
      return ['status' => 'error', 'message' => 'Processing failed: ' . $e->getMessage(), 'intake' => $intake, 'items' => []];
    }
  }

  /**
   * Creates (or finds) one calendar item.
   *
   * @return array
   *   'node', 'missing' (required fields not found), 'existing' (bool).
   */
  protected function createItem(array $item, string $kind, ?NodeInterface $main, NodeInterface $intake): array {
    $kind = in_array($kind, ['event', 'deadline', 'early_bird', 'other'], TRUE) ? $kind : 'other';
    // From a web page, the page itself is the more-info link if none is given.
    if (empty($item['more_info_url']) && !empty($this->source['url'])) {
      $item['more_info_url'] = $this->source['url'];
    }
    $title = InputCleaner::line($item['title'] ?? '');
    $date = $this->validDate($item['date'] ?? NULL);

    $missing = [];
    foreach (self::REQUIRED as $key) {
      $value = $key === 'date' ? $date : trim((string) ($item[$key] ?? ''));
      if ($value === '' || $value === NULL) {
        $missing[] = $key;
      }
    }

    [$start, $all_day, $zone_label] = $this->start($date, $item['time'] ?? NULL, $item['timezone'] ?? NULL);

    // The same item from another email: keep the one already on the calendar.
    if ($title !== '' && $start) {
      $existing = $this->storage()->getQuery()->accessCheck(FALSE)
        ->condition('type', 'community_event')
        ->condition('title', $title)
        ->condition('field_ce_start', substr($start, 0, 10) . '%', 'LIKE')
        ->range(0, 1)->execute();
      if ($existing) {
        return ['node' => $this->storage()->load(reset($existing)), 'missing' => [], 'existing' => TRUE];
      }
    }

    $publish = $missing === [] && (bool) $this->configFactory->get('lasig_calendar.settings')->get('auto_publish');
    $values = [
      'type' => 'community_event',
      'title' => $title !== '' ? $title : '(untitled item from email)',
      'status' => $publish ? 1 : 0,
      'field_ce_kind' => $kind,
      'field_ce_all_day' => $all_day ? 1 : 0,
      'field_ce_timezone' => $zone_label,
      'field_ce_description' => InputCleaner::block($item['description'] ?? ''),
      'field_ce_location' => InputCleaner::line($item['location'] ?? ''),
      'field_ce_missing' => $missing ? 'Missing: ' . implode(', ', $missing) : '',
      'field_ce_intake' => $intake->id(),
    ];
    if ($start) {
      $values['field_ce_start'] = $start;
    }
    if ($end = $this->validDate($item['end_date'] ?? NULL)) {
      $values['field_ce_end'] = $end;
    }
    if ($url = $this->validUrl($item['more_info_url'] ?? NULL)) {
      $values['field_ce_link'] = ['uri' => $url];
    }
    if ($url = $this->validUrl($item['registration_url'] ?? NULL)) {
      $values['field_ce_registration'] = ['uri' => $url];
    }
    if ($main) {
      $values['field_ce_main_event'] = $main->id();
    }

    $node = $this->storage()->create($values);
    $node->save();
    return ['node' => $node, 'missing' => $missing, 'existing' => FALSE];
  }

  /**
   * Works out the stored start (UTC), whether it is all day, and the label.
   *
   * @return array
   *   [stored start or NULL, all day (bool), original time zone label].
   */
  protected function start(?string $date, $time, $timezone): array {
    if (!$date) {
      return [NULL, FALSE, ''];
    }
    $pacific = $this->agenda->timezone();
    $time = is_string($time) && preg_match('/^(\d{1,2}):(\d{2})$/', trim($time), $m) ? sprintf('%02d:%02d', $m[1], $m[2]) : NULL;

    if ($time === NULL) {
      // All day: store noon Pacific so the date never shifts.
      $start = new \DateTimeImmutable("$date 12:00", $pacific);
      return [$start->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s'), TRUE, ''];
    }

    $label = trim((string) $timezone);
    $zone = $this->zone($label);
    if (!$zone) {
      $zone = $pacific;
      $label = $label !== '' ? "$label (not recognized; Pacific assumed)" : 'not stated (Pacific assumed)';
    }
    $start = new \DateTimeImmutable("$date $time", $zone);
    return [$start->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s'), FALSE, $label];
  }

  /**
   * Turns a time zone as written into a PHP time zone, or NULL.
   */
  protected function zone(string $label): ?\DateTimeZone {
    if ($label === '') {
      return NULL;
    }
    // Anywhere on Earth is UTC-12.
    if (preg_match('/^(aoe|anywhere on earth)$/i', $label)) {
      return new \DateTimeZone('-12:00');
    }
    $aliases = ['PT' => 'America/Los_Angeles', 'ET' => 'America/New_York', 'CT' => 'America/Chicago', 'MT' => 'America/Denver'];
    $label = $aliases[strtoupper($label)] ?? $label;
    try {
      return new \DateTimeZone($label);
    }
    catch (\Exception) {
      return NULL;
    }
  }

  /**
   * Sends one prompt to the model set for a stage and decodes the JSON reply.
   *
   * @return array
   *   [decoded reply, raw reply, "provider/model"].
   */
  protected function ask(string $stage, string $prompt): array {
    $settings = $this->configFactory->get('lasig_calendar.settings');
    $provider_id = (string) $settings->get("{$stage}_provider");
    $model_id = (string) $settings->get("{$stage}_model");
    if ($provider_id === '' || $model_id === '') {
      $default = $this->aiProvider->getDefaultProviderForOperationType('chat');
      $provider_id = $provider_id !== '' ? $provider_id : (string) ($default['provider_id'] ?? '');
      $model_id = $model_id !== '' ? $model_id : (string) ($default['model_id'] ?? '');
    }
    if ($provider_id === '' || $model_id === '') {
      throw new \RuntimeException('No AI model is set. Choose a default for "Chat" at /admin/config/ai/settings.');
    }

    $provider = $this->aiProvider->createInstance($provider_id);
    $output = $provider->chat(new ChatInput([new ChatMessage('user', $prompt)]), $model_id, ['lasig_calendar', $stage]);
    $raw = (string) $output->getNormalized()->getText();

    $start = strpos($raw, '{');
    $end = strrpos($raw, '}');
    $data = ($start !== FALSE && $end !== FALSE && $end > $start) ? json_decode(substr($raw, $start, $end - $start + 1), TRUE) : NULL;
    if (!is_array($data)) {
      throw new \RuntimeException("The $stage step did not return usable JSON.");
    }
    return [$data, $raw, "$provider_id/$model_id"];
  }

  /**
   * The screening prompt.
   */
  protected function screenPrompt(string $email, ?array $source = NULL): string {
    $guide = trim((string) $this->configFactory->get('lasig_calendar.settings')->get('screen_guide'));
    return implode("\n\n", [
      'You screen event announcements (emails and web pages) for the community calendar of LA ACM SIGGRAPH, the Los Angeles professional chapter of ACM SIGGRAPH.',
      "WHAT COUNTS AS LEGITIMATE\n" . $guide,
      'ANNOUNCEMENT (' . ($source ? 'web page ' . $source['url'] : 'email') . ")\n" . $email,
      "Reply with only a JSON object and nothing else:\n"
      . '{"legitimate": true or false, "confidence": "high" or "medium" or "low", "reason": "one sentence"}',
    ]);
  }

  /**
   * The extraction prompt.
   */
  protected function extractPrompt(string $email, ?array $source = NULL): string {
    $guide = trim((string) $this->configFactory->get('lasig_calendar.settings')->get('extract_guide'));
    $shape = [
      'event' => [
        'title' => 'string', 'date' => 'YYYY-MM-DD or null', 'end_date' => 'YYYY-MM-DD or null',
        'time' => 'HH:MM or null', 'timezone' => 'string or null', 'location' => 'string or null',
        'description' => 'string', 'more_info_url' => 'string or null', 'registration_url' => 'string or null',
      ],
      'milestones' => [[
        'title' => 'string', 'kind' => 'deadline | early_bird | other', 'date' => 'YYYY-MM-DD or null',
        'time' => 'HH:MM or null', 'timezone' => 'string or null', 'description' => 'string',
        'more_info_url' => 'string or null',
      ]],
    ];
    return implode("\n\n", [
      'You extract calendar items from an event announcement for the community calendar of LA ACM SIGGRAPH.',
      "RULES\n" . $guide,
      'ANNOUNCEMENT (' . ($source ? 'web page ' . $source['url'] . '; if no other page about the event is given, its more_info_url is this page' : 'email') . ")\n" . $email,
      "Reply with only a JSON object and nothing else, in this shape (milestones may be an empty list):\n"
      . json_encode($shape, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
    ]);
  }

  /**
   * Stores the verdict and record on the email's record node.
   */
  protected function saveIntake(NodeInterface $intake, string $verdict, string $reason, array $record): void {
    $intake->set('field_intake_verdict', $verdict);
    $intake->set('field_intake_reason', $reason);
    $intake->set('field_intake_record', json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $intake->setUnpublished();
    $intake->save();
  }

  /**
   * Identifies an email regardless of spacing, case and quoted replies.
   */
  public function fingerprint(string $email): string {
    $lines = array_filter(preg_split('/\R/', mb_strtolower($email)), fn($line) => !str_starts_with(ltrim($line), '>'));
    return hash('sha256', preg_replace('/\s+/u', ' ', trim(implode("\n", $lines))));
  }

  /**
   * Identifies a web page by its address (no fragment, no trailing slash).
   */
  public function urlFingerprint(string $url): string {
    $parts = parse_url(trim($url));
    $normal = strtolower(($parts['host'] ?? '')) . rtrim($parts['path'] ?? '', '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    return hash('sha256', 'url|' . $normal);
  }

  /**
   * The result for something processed before.
   */
  protected function duplicate(NodeInterface $previous): array {
    $verdict = (string) $previous->get('field_intake_verdict')->value;
    return [
      'status' => 'duplicate',
      'message' => sprintf('"%s" was already processed (verdict: %s). Tick "Process again" to override.', $previous->label(), $verdict ?: 'unknown'),
      'intake' => $previous,
      'items' => [],
    ];
  }

  /**
   * Merges several results into one (used when an email is only a link).
   */
  protected function combine(array $results): array {
    return [
      'status' => in_array('created', array_column($results, 'status'), TRUE) ? 'created' : $results[0]['status'],
      'message' => implode(' ', array_column($results, 'message')),
      'intake' => $results[0]['intake'],
      'items' => array_merge(...array_column($results, 'items')),
    ];
  }

  /**
   * The prompt that decides whether a page is an event page or a hub.
   */
  protected function navigatePrompt(array $page): string {
    $links = [];
    foreach ($page['links'] as $i => $link) {
      $links[] = ($i + 1) . '. ' . $link['text'] . ' -> ' . $link['url'];
    }
    return implode("\n\n", [
      'You help add events to the community calendar of LA ACM SIGGRAPH (computer graphics and interactive techniques). Decide what this web page is.',
      "- \"event\": the page is dedicated to one specific event or call, and states its details itself.\n"
      . "- \"hub\": a home page, listing, newsletter, category or archive page that only teases or lists events and links to each event's own page. Choose the link(s) to the events' own pages: the event title or \"Read more\" link, never \"View all\", category, archive, social media or navigation links. List only upcoming events, soonest first.\n"
      . "- \"not_event\": the page is not about an event.",
      'PAGE: ' . $page['url'] . ($page['title'] !== '' ? "\nTITLE: " . $page['title'] : '') . "\n\nTEXT\n" . mb_substr($page['text'], 0, 8000),
      "LINKS\n" . ($links ? implode("\n", $links) : '(none)'),
      "Reply with only a JSON object and nothing else:\n"
      . '{"type": "event" or "hub" or "not_event", "follow": [link numbers, only for a hub], "reason": "one sentence"}',
    ]);
  }

  /**
   * Finds the record of an email processed before.
   */
  protected function findIntake(string $hash): ?NodeInterface {
    $ids = $this->storage()->getQuery()->accessCheck(FALSE)
      ->condition('type', 'calendar_intake')
      ->condition('field_intake_hash', $hash)
      ->range(0, 1)->execute();
    return $ids ? $this->storage()->load(reset($ids)) : NULL;
  }

  /**
   * A title for the record: the Subject line, or the start of the email.
   */
  protected function subject(string $email): string {
    if (preg_match('/^subject:\s*(.+)$/mi', $email, $m)) {
      return mb_substr(trim($m[1]), 0, 200);
    }
    return mb_substr(InputCleaner::line(strtok($email, "\n") ?: $email), 0, 120) ?: 'Calendar email';
  }

  /**
   * Returns a YYYY-MM-DD date if valid, else NULL.
   */
  protected function validDate($date): ?string {
    if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
      return NULL;
    }
    [$y, $m, $d] = array_map('intval', explode('-', $date));
    return checkdate($m, $d, $y) ? $date : NULL;
  }

  /**
   * Returns an http(s) URL if valid, else NULL.
   */
  protected function validUrl($url): ?string {
    $url = is_string($url) ? trim($url) : '';
    return preg_match('#^https?://#i', $url) && filter_var($url, FILTER_VALIDATE_URL) ? $url : NULL;
  }

  /**
   * Node storage.
   */
  protected function storage() {
    return $this->entityTypeManager->getStorage('node');
  }

}

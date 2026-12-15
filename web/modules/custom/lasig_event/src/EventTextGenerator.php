<?php

declare(strict_types=1);

namespace Drupal\lasig_event;

use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\node\NodeInterface;
use Psr\Log\LoggerInterface;

/**
 * Writes an event's flyer text and description with the site's AI provider.
 *
 * The provider and model are whatever is set as the default for the "Chat"
 * operation at /admin/config/ai/settings, so switching between Gemini and
 * Claude is a settings change, not a code change.
 */
class EventTextGenerator {

  /**
   * Bump when the prompt wording in this class changes in a way that should
   * regenerate existing events (`drush lasig-event:regenerate all`).
   */
  public const PROMPT_VERSION = '5';

  public function __construct(
    protected AiProviderPluginManager $aiProvider,
    protected ConfigFactoryInterface $configFactory,
    protected LoggerInterface $logger,
    protected TimeInterface $time,
  ) {}

  /**
   * Collects the editor's inputs that the texts are written from.
   *
   * Special thanks is not included: it is shown on the page as entered.
   */
  public function inputs(NodeInterface $node): array {
    $presenters = [];
    foreach ($node->get('field_event_presenters')->referencedEntities() as $presenter) {
      $presenters[] = [
        'name' => InputCleaner::line($presenter->label()),
        'job_title' => InputCleaner::line($presenter->get('field_job_title')->value),
        'company' => InputCleaner::line($presenter->get('field_presenter_company')->value),
        'bio' => InputCleaner::block($presenter->get('field_bio')->value),
      ];
    }
    return [
      'title' => InputCleaner::line($node->label()),
      'notes' => InputCleaner::block($node->get('field_event_notes')->value),
      'presenters' => $presenters,
    ];
  }

  /**
   * Least words in the notes before the editor is warned.
   */
  public const MIN_NOTES_WORDS = 80;

  /**
   * Least words in a presenter's bio before the editor is warned.
   */
  public const MIN_BIO_WORDS = 25;

  /**
   * Warns when the inputs are too thin to write good text from.
   *
   * @return string[]
   *   One message per problem, written for the editor.
   */
  public function thinInputWarnings(array $inputs): array {
    $warnings = [];
    $words = fn(string $text) => $text === '' ? 0 : count(preg_split('/\s+/u', $text));

    $notes = $words($inputs['notes']);
    if ($notes < self::MIN_NOTES_WORDS) {
      $warnings[] = sprintf('The notes are short (%d words; aim for at least %d). Add details: what the presenters will show or discuss, specific projects, films, games, tools or techniques, what makes it new or impressive, and any quotes. The more specific the notes, the better the flyer and description.', $notes, self::MIN_NOTES_WORDS);
    }
    foreach ($inputs['presenters'] as $presenter) {
      $missing = [];
      if ($words($presenter['bio']) < self::MIN_BIO_WORDS) {
        $missing[] = sprintf('a fuller bio (%d words; aim for at least %d): current role, notable projects or credits, what they are known for', $words($presenter['bio']), self::MIN_BIO_WORDS);
      }
      if ($presenter['job_title'] === '' && $presenter['company'] === '') {
        $missing[] = 'a job title or company';
      }
      if ($missing) {
        $warnings[] = sprintf('Presenter %s needs %s.', $presenter['name'] ?: '(no name)', implode('; and ', $missing));
      }
    }
    return $warnings;
  }

  /**
   * A fingerprint of the inputs and the style settings.
   *
   * When it changes, the texts are out of date and are written again.
   */
  public function fingerprint(array $inputs): string {
    $settings = $this->configFactory->get('lasig_event.settings');
    $material = [
      'inputs' => $inputs,
      'rules' => $settings->get('rules'),
      'style_flyer' => $settings->get('style_flyer'),
      'style_description' => $settings->get('style_description'),
      'examples' => $settings->get('examples'),
      'prompt_version' => self::PROMPT_VERSION,
    ];
    return hash('sha256', json_encode($material, JSON_UNESCAPED_UNICODE));
  }

  /**
   * Writes the flyer text and description for an event.
   *
   * @return array
   *   'flyer' (string), 'description' (list of paragraphs) and 'info' (the
   *   generation record: provider, model, time, fingerprint, warnings).
   *
   * @throws \RuntimeException
   *   When no chat model is configured or the reply cannot be used.
   */
  public function generate(NodeInterface $node): array {
    $inputs = $this->inputs($node);
    if ($inputs['title'] === '' && $inputs['notes'] === '') {
      throw new \RuntimeException('Enter a title and notes first.');
    }

    $default = $this->aiProvider->getDefaultProviderForOperationType('chat');
    if (empty($default['provider_id']) || empty($default['model_id'])) {
      throw new \RuntimeException('No default chat model is set. Choose one for "Chat" at /admin/config/ai/settings.');
    }

    $provider = $this->aiProvider->createInstance($default['provider_id']);
    $prompt = $this->buildPrompt($inputs);
    $input = new ChatInput([new ChatMessage('user', $prompt)]);
    $output = $provider->chat($input, $default['model_id'], ['lasig_event']);
    $text = (string) $output->getNormalized()->getText();

    $parsed = $this->parse($text);
    $warnings = $this->check($parsed, $node->get('field_event_start')->value, $inputs['notes']);
    foreach ($warnings as $warning) {
      $this->logger->warning('Event "@title": @warning', ['@title' => $inputs['title'], '@warning' => $warning]);
    }

    return [
      'flyer' => $parsed['flyer'],
      'description' => $parsed['description'],
      'info' => [
        'provider' => $default['provider_id'],
        'model' => $default['model_id'],
        'prompt_version' => self::PROMPT_VERSION,
        'generated' => date('c', $this->time->getRequestTime()),
        'inputs_hash' => $this->fingerprint($inputs),
        'warnings' => $warnings,
      ],
    ];
  }

  /**
   * Turns paragraphs into the HTML stored in the description field.
   */
  public static function paragraphsToHtml(array $paragraphs): string {
    $html = '';
    foreach ($paragraphs as $paragraph) {
      $html .= self::flyerToHtml($paragraph) . "\n";
    }
    return $html;
  }

  /**
   * Builds the single prompt sent to the model.
   */
  protected function buildPrompt(array $inputs): string {
    $settings = $this->configFactory->get('lasig_event.settings');
    $examples = trim((string) $settings->get('examples'));
    // Always written as an announcement, even for events that have passed,
    // so every event page reads the same way.
    $tense = 'Write as if the event has not happened yet, in the present or future tense, even if its date has passed.';

    $parts = [
      'You write the public text for events of LA ACM SIGGRAPH, the Los Angeles professional chapter of ACM SIGGRAPH, the community for computer graphics and interactive techniques.',
      'Write two texts for the event described in INPUT: a flyer text and an event description. ' . $tense,
      "RULES FOR BOTH TEXTS\n" . trim((string) $settings->get('rules')),
      "FLYER TEXT\n" . trim((string) $settings->get('style_flyer')),
      "EVENT DESCRIPTION\n" . trim((string) $settings->get('style_description')),
    ];
    if ($examples !== '') {
      $parts[] = "EXAMPLES OF THE STYLE WANTED (do not copy their facts)\n" . $examples;
    }
    $parts[] = "INPUT (JSON)\n" . json_encode($inputs, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $parts[] = "Reply with only a JSON object and nothing else, in this form:\n"
      . '{"flyer": "the flyer text", "description": ["first paragraph", "second paragraph"]}' . "\n"
      . 'In both texts you may use Markdown **bold** and *italic* to emphasize a few words or phrases. No other formatting.';

    return implode("\n\n", $parts);
  }

  /**
   * Reads the model's reply.
   */
  protected function parse(string $text): array {
    $start = strpos($text, '{');
    $end = strrpos($text, '}');
    if ($start === FALSE || $end === FALSE || $end < $start) {
      throw new \RuntimeException('The AI reply did not contain the expected JSON.');
    }
    $data = json_decode(substr($text, $start, $end - $start + 1), TRUE);
    if (!is_array($data) || !isset($data['flyer'], $data['description'])) {
      throw new \RuntimeException('The AI reply was missing the flyer text or the description.');
    }

    $flyer = $this->cleanText((string) $data['flyer']);
    $paragraphs = is_array($data['description'])
      ? $data['description']
      : preg_split('/\n\s*\n/', (string) $data['description']);
    $paragraphs = array_values(array_filter(array_map(fn($p) => $this->cleanText((string) $p), $paragraphs), 'strlen'));

    if ($flyer === '' || $paragraphs === []) {
      throw new \RuntimeException('The AI returned an empty flyer text or description.');
    }
    return ['flyer' => $flyer, 'description' => $paragraphs];
  }

  /**
   * Cleans generated text but keeps Markdown **bold** and *italic*.
   */
  protected function cleanText(string $text): string {
    $text = strip_tags($text);
    $text = preg_replace('/^\s*#+.*$/mu', '', $text);
    return self::spaces($text);
  }

  /**
   * Turns the flyer text into HTML: **bold** and *italic* (or _italic_).
   */
  public static function flyerToHtml(string $flyer): string {
    $html = Html::escape($flyer);
    $html = preg_replace('/\*\*(\S(?:.*?\S)?)\*\*/u', '<strong>$1</strong>', $html);
    $html = preg_replace('/(?<![\w*])[*_](\S(?:.*?\S)?)[*_](?![\w*])/u', '<em>$1</em>', $html);
    return '<p>' . $html . '</p>';
  }

  /**
   * Collapses every kind of space or line break to one ordinary space.
   *
   * Models sometimes put non-breaking, zero-width or line-separator
   * characters between words; left alone, words can run together.
   */
  protected static function spaces(string $text): string {
    return trim(preg_replace('/[\s\p{Z}\x{200B}\x{2060}\x{FEFF}]+/u', ' ', $text));
  }

  /**
   * Flags texts that state the event's own date, start time or time zone.
   *
   * Other dates (a software release, a deadline) are allowed, and so is a
   * weekday ("on Thursday, not the usual Tuesday"). The texts are kept; the
   * warning goes to the log and the generation record.
   */
  protected function check(array $parsed, ?string $stored_start, string $notes = ''): array {
    $warnings = [];
    $all = $parsed['flyer'] . ' ' . implode(' ', $parsed['description']);
    // A clock time is fine when the notes say the timing is unusual.
    $unusual_time = (bool) preg_match('/\b(usual|normal|regular|earlier|later|instead|special time)\b/i', $notes);
    if (!$unusual_time && preg_match('/\b\d{1,2}(:\d{2})?\s?(a\.?m\.?|p\.?m\.?)(?=\W|$)|\b\d{1,2}:\d{2}\b|\b(PST|PDT|EST|EDT|UTC|GMT|Pacific time)\b/i', $all)) {
      $warnings[] = 'The text mentions a clock time or time zone.';
    }
    if ($stored_start) {
      $name = (string) $this->configFactory->get('lasig_event.settings')->get('timezone');
      try {
        $zone = new \DateTimeZone($name !== '' ? $name : 'America/Los_Angeles');
      }
      catch (\Exception) {
        $zone = new \DateTimeZone('America/Los_Angeles');
      }
      $date = (new \DateTimeImmutable($stored_start, new \DateTimeZone('UTC')))->setTimezone($zone);
      $month = $date->format('F');
      $short = $date->format('M');
      $day = $date->format('j');
      $pattern = sprintf(
        '/\b(%1$s|%2$s\.?)\s+%3$s(st|nd|rd|th)?\b|\b%3$s(st|nd|rd|th)?\s+(of\s+)?(%1$s|%2$s)\b|\b%4$s\/%3$s\b/i',
        $month, $short, $day, $date->format('n')
      );
      if (preg_match($pattern, $all)) {
        $warnings[] = "The text states the event's own date.";
      }
    }
    return $warnings;
  }
}

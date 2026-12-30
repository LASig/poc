<?php

declare(strict_types=1);

namespace Drupal\lasig_event;

use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\node\NodeInterface;
use Psr\Log\LoggerInterface;

/**
 * Fills an event's agenda and generated text when it is saved.
 *
 * Flags a caller can set on the node object before saving:
 * - lasig_event_force: write the texts again even if nothing changed.
 * - lasig_event_no_generate: never call the AI on this save.
 */
class EventProcessor {

  use StringTranslationTrait;

  public function __construct(
    protected EventTextGenerator $generator,
    protected AgendaBuilder $agenda,
    protected MessengerInterface $messenger,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Runs from hook_node_presave() for events.
   */
  public function presave(NodeInterface $node): void {
    $this->cleanEvent($node);
    $info = $this->info($node);
    $info = $this->updateAgenda($node, $info);

    // Tell the editor when the inputs are too thin for good text.
    $info['input_warnings'] = $this->generator->thinInputWarnings($this->generator->inputs($node));
    foreach ($info['input_warnings'] as $warning) {
      $this->messenger->addWarning($warning);
    }

    if (empty($node->lasig_event_no_generate)) {
      $inputs = $this->generator->inputs($node);
      $stale = ($info['inputs_hash'] ?? '') !== $this->generator->fingerprint($inputs);
      $empty = trim((string) $node->get('field_flyer_description')->value) === '';
      if (!empty($node->lasig_event_force) || $stale || $empty) {
        try {
          $info = $this->apply($node, $this->generator->generate($node), $info);
        }
        catch (\Throwable $e) {
          $this->logger->error('Could not generate text for event "@title": @message', [
            '@title' => $node->label(),
            '@message' => $e->getMessage(),
          ]);
          $this->messenger->addError($this->t('The flyer text and description could not be written: @message The event was saved. Open it and press "Generate text now" to try again.', [
            '@message' => $e->getMessage(),
          ]));
        }
      }
    }

    $this->storeInfo($node, $info);
  }

  /**
   * Cleans what the editor typed or pasted into an event.
   */
  public function cleanEvent(NodeInterface $node): void {
    $node->setTitle(InputCleaner::line($node->getTitle()));
    foreach (['field_event_notes', 'field_specialthanks', 'field_event_schedule'] as $field) {
      if (!$node->get($field)->isEmpty()) {
        $node->set($field, InputCleaner::block($node->get($field)->value));
      }
    }
  }

  /**
   * Cleans what the editor typed or pasted into a presenter.
   */
  public function cleanPresenter(NodeInterface $node): void {
    $node->setTitle(InputCleaner::line($node->getTitle()));
    foreach (['field_job_title', 'field_presenter_company'] as $field) {
      if (!$node->get($field)->isEmpty()) {
        $node->set($field, InputCleaner::line($node->get($field)->value));
      }
    }
    if (!$node->get('field_bio')->isEmpty()) {
      $node->set('field_bio', [
        'value' => InputCleaner::richBlock($node->get('field_bio')->value),
        'format' => 'bio',
      ]);
    }
  }

  /**
   * Puts generated texts on the node and returns the updated record.
   */
  public function apply(NodeInterface $node, array $result, ?array $info = NULL): array {
    $info ??= $this->info($node);
    $node->set('field_flyer_description', [
      'value' => EventTextGenerator::flyerToHtml($result['flyer']),
      'format' => 'basic_html',
    ]);
    $node->set('field_event_description', [
      'value' => EventTextGenerator::paragraphsToHtml($result['description']),
      'format' => 'basic_html',
    ]);
    $info = array_merge($info, $result['info']);
    $this->storeInfo($node, $info);
    return $info;
  }

  /**
   * Fills or refills the agenda from the start time.
   *
   * - Empty agenda: filled from the template.
   * - Agenda never edited by hand (still what the site last wrote): refilled,
   *   so a changed start time moves every line.
   * - Agenda edited by hand: kept. If the start time changed, the editor is
   *   asked to check the times.
   */
  protected function updateAgenda(NodeInterface $node, array $info): array {
    $start = $node->get('field_event_start')->value;
    $built = $this->agenda->build($start);
    if ($built === '') {
      return $info;
    }
    $agenda = $this->normalize((string) $node->get('field_event_schedule')->value);
    $last = isset($info['agenda_generated']) ? $this->normalize((string) $info['agenda_generated']) : NULL;

    if ($agenda === '' || $agenda === $last || $agenda === $this->normalize($built)) {
      $node->set('field_event_schedule', $built);
      $info['agenda_generated'] = $built;
      return $info;
    }

    $original = $node->isNew() ? NULL : $node->getOriginal();
    if ($original && $original->get('field_event_start')->value !== $start) {
      $this->messenger->addWarning($this->t('The start time changed, but the agenda was edited by hand, so it was not updated. Please check its times.'));
    }
    return $info;
  }

  /**
   * Reads the generation record stored on the node.
   */
  public function info(NodeInterface $node): array {
    $json = (string) $node->get('field_generation_info')->value;
    $info = $json !== '' ? json_decode($json, TRUE) : [];
    return is_array($info) ? $info : [];
  }

  /**
   * Writes the generation record to the node.
   */
  protected function storeInfo(NodeInterface $node, array $info): void {
    $node->set('field_generation_info', json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
  }

  /**
   * Compares agendas without caring about line endings or spacing.
   */
  protected function normalize(string $text): string {
    $lines = array_map(fn($line) => preg_replace('/\s+/u', ' ', trim($line)), preg_split('/\R/', trim($text)));
    return implode("\n", array_filter($lines, 'strlen'));
  }

}

<?php

declare(strict_types=1);

namespace Drupal\lasig_event\Drush\Commands;

use Drupal\lasig_event\InputCleaner;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for the event proof of concept.
 */
final class LasigEventCommands extends DrushCommands {

  use AutowireTrait;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct();
  }

  /**
   * Writes the flyer text and description again for events.
   */
  #[CLI\Command(name: 'lasig-event:regenerate', aliases: ['ler'])]
  #[CLI\Argument(name: 'nids', description: 'Comma-separated event node IDs, or "all".')]
  #[CLI\Usage(name: 'drush lasig-event:regenerate all', description: 'Rewrite every event, for example after changing a style guide.')]
  #[CLI\Usage(name: 'drush lasig-event:regenerate 12,15', description: 'Rewrite events 12 and 15.')]
  public function regenerate(string $nids = 'all'): void {
    $storage = $this->entityTypeManager->getStorage('node');
    $query = $storage->getQuery()->accessCheck(FALSE)->condition('type', 'event');
    if ($nids !== 'all') {
      $query->condition('nid', array_map('intval', explode(',', $nids)), 'IN');
    }
    $ids = $query->execute();
    if (!$ids) {
      $this->logger()->warning('No events found.');
      return;
    }
    foreach ($storage->loadMultiple($ids) as $node) {
      /** @var \Drupal\node\NodeInterface $node */
      $node->lasig_event_force = TRUE;
      $node->setNewRevision(TRUE);
      $node->setRevisionLogMessage('Flyer text and description written again.');
      $node->save();
      $this->logger()->success(dt('Rewrote "@title" (node @nid).', ['@title' => $node->label(), '@nid' => $node->id()]));
    }
  }

  /**
   * Creates the sample events used to test the style guides.
   */
  #[CLI\Command(name: 'lasig-event:load-samples', aliases: ['lels'])]
  #[CLI\Argument(name: 'file', description: 'Path to a sample-events JSON file.')]
  #[CLI\Option(name: 'no-generate', description: 'Create the events without calling the AI.')]
  #[CLI\Usage(name: 'drush lasig-event:load-samples scripts/sample-events.json', description: 'Create the sample events and write their text.')]
  public function loadSamples(string $file, array $options = ['no-generate' => FALSE]): void {
    $file = $this->resolvePath($file);
    $data = json_decode((string) file_get_contents($file), TRUE);
    if (!is_array($data) || !isset($data['events']) || !is_array($data['events'])) {
      throw new \RuntimeException("$file must contain an object with an \"events\" list.");
    }

    // Sample start times are in the chapter's event time zone.
    $timezone = \Drupal::service('lasig_event.agenda')->timezone();
    $storage = $this->entityTypeManager->getStorage('node');

    foreach ($data['events'] as $sample) {
      $presenter_ids = [];
      foreach ($sample['presenters'] ?? [] as $person) {
        $presenter_ids[] = ['target_id' => $this->presenter($person)->id()];
      }

      $start = (new \DateTimeImmutable($sample['start'], $timezone))
        ->setTimezone(new \DateTimeZone('UTC'))
        ->format('Y-m-d\TH:i:s');

      /** @var \Drupal\node\NodeInterface $event */
      $event = $storage->create([
        'type' => 'event',
        'title' => $sample['title'],
        'status' => 0,
        'field_event_start' => $start,
        'field_event_notes' => $sample['notes'] ?? '',
        'field_event_presenters' => $presenter_ids,
        'field_specialthanks' => $sample['special_thanks'] ?? '',
      ]);
      if ($options['no-generate']) {
        $event->lasig_event_no_generate = TRUE;
      }
      $event->save();
      $this->logger()->success(dt('Created "@title" (node @nid, unpublished).', ['@title' => $event->label(), '@nid' => $event->id()]));
    }
  }

  /**
   * Finds the file a relative path refers to.
   *
   * Drush runs commands from the Drupal root (web/), so a relative path is
   * tried from where the command was typed, then from the project root.
   */
  private function resolvePath(string $file): string {
    $candidates = [$file];
    if (!str_starts_with($file, '/')) {
      $config = $this->getConfig();
      if (method_exists($config, 'cwd') && $config->cwd()) {
        $candidates[] = rtrim($config->cwd(), '/') . '/' . $file;
      }
      $candidates[] = dirname(DRUPAL_ROOT) . '/' . $file;
      $candidates[] = DRUPAL_ROOT . '/' . $file;
    }
    foreach ($candidates as $candidate) {
      if (is_readable($candidate)) {
        return $candidate;
      }
    }
    throw new \RuntimeException("Cannot read $file. Tried: " . implode(', ', array_unique($candidates)));
  }

  /**
   * Finds a presenter by name, or creates one.
   */
  private function presenter(array $person): NodeInterface {
    $storage = $this->entityTypeManager->getStorage('node');
    $existing = $storage->loadByProperties(['type' => 'presenter', 'title' => $person['name']]);
    if ($existing) {
      return reset($existing);
    }
    /** @var \Drupal\node\NodeInterface $presenter */
    $presenter = $storage->create([
      'type' => 'presenter',
      'title' => $person['name'],
      'field_job_title' => $person['job_title'] ?? '',
      'field_presenter_company' => $person['company'] ?? '',
      'field_bio' => ['value' => InputCleaner::textToHtml($person['bio'] ?? ''), 'format' => 'bio'],
    ]);
    $presenter->save();
    return $presenter;
  }

}

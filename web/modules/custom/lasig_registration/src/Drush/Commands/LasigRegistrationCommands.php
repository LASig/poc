<?php

declare(strict_types=1);

namespace Drupal\lasig_registration\Drush\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\lasig_registration\EventbriteClient;
use Drupal\lasig_registration\RegistrationManager;
use Drupal\lasig_registration\ServiceException;
use Drupal\lasig_registration\ZoomClient;
use Drupal\node\NodeInterface;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Drush commands for testing the Zoom and Eventbrite accounts.
 */
final class LasigRegistrationCommands extends DrushCommands {

  public function __construct(
    private readonly RegistrationManager $manager,
    private readonly ZoomClient $zoom,
    private readonly EventbriteClient $eventbrite,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('lasig_registration.manager'),
      $container->get('lasig_registration.zoom'),
      $container->get('lasig_registration.eventbrite'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * Tests both chapter accounts without changing anything.
   */
  #[CLI\Command(name: 'lasig-registration:check', aliases: ['lrc'])]
  public function check(): void {
    try {
      $this->io()->writeln('Zoom: ' . $this->zoom->check() . ($this->zoom->configured() ? '' : ' (switched off in settings)'));
    }
    catch (ServiceException $e) {
      $this->io()->writeln('Zoom: ' . $e->getMessage());
    }
    try {
      $orgs = $this->eventbrite->organizations();
      $this->io()->writeln('Eventbrite: token works. Organizations:');
      foreach ($orgs as $id => $name) {
        $this->io()->writeln("  $id  $name");
      }
    }
    catch (ServiceException $e) {
      $this->io()->writeln('Eventbrite: ' . $e->getMessage());
    }
  }

  /**
   * Shows what would be sent for an event, without sending it.
   */
  #[CLI\Command(name: 'lasig-registration:preview', aliases: ['lrp'])]
  #[CLI\Argument(name: 'nid', description: 'Event node ID.')]
  public function preview(int $nid): void {
    $preview = $this->manager->preview($this->event($nid));
    $this->io()->writeln(json_encode(['problems' => $preview['problems'], 'zoom' => $preview['zoom'], 'eventbrite' => $preview['eventbrite']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
  }

  /**
   * Creates or updates an event's page on one service.
   */
  #[CLI\Command(name: 'lasig-registration:push', aliases: ['lrpush'])]
  #[CLI\Argument(name: 'nid', description: 'Event node ID.')]
  #[CLI\Argument(name: 'service', description: 'zoom or eventbrite.')]
  public function push(int $nid, string $service): void {
    if (!isset(RegistrationManager::SERVICES[$service])) {
      throw new \InvalidArgumentException('The service is zoom or eventbrite.');
    }
    $this->io()->writeln($this->manager->push($this->event($nid), $service));
  }

  /**
   * Loads an event.
   */
  private function event(int $nid): NodeInterface {
    $node = $this->entityTypeManager->getStorage('node')->load($nid);
    if (!$node instanceof NodeInterface || $node->bundle() !== 'event') {
      throw new \InvalidArgumentException("Node $nid is not an event.");
    }
    return $node;
  }

}

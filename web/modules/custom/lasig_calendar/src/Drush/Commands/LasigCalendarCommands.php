<?php

declare(strict_types=1);

namespace Drupal\lasig_calendar\Drush\Commands;

use Drupal\lasig_calendar\CalendarScheduler;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Runs the calendar's scheduled jobs on demand.
 */
final class LasigCalendarCommands extends DrushCommands {

  public function __construct(
    private readonly CalendarScheduler $scheduler,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('lasig_calendar.scheduler'));
  }

  /**
   * Reads new emails from the announcements mailbox now.
   */
  #[CLI\Command(name: 'lasig-calendar:mailbox', aliases: ['lcm'])]
  public function mailbox(): void {
    $this->report($this->scheduler->runMailbox());
  }

  /**
   * Visits the watched sites now.
   */
  #[CLI\Command(name: 'lasig-calendar:watch', aliases: ['lcw'])]
  public function watch(): void {
    $this->report($this->scheduler->runWatch());
  }

  /**
   * Prints a summary and one line per item.
   */
  private function report(array $summary): void {
    foreach ($summary['lines'] as $line) {
      $this->io()->writeln('- ' . $line);
    }
    $counts = array_filter($summary, 'is_int');
    $this->io()->writeln(implode(', ', array_map(fn($k, $v) => "$v $k", array_keys($counts), $counts)));
  }

}

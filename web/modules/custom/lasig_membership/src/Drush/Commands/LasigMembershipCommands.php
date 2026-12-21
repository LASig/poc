<?php

declare(strict_types=1);

namespace Drupal\lasig_membership\Drush\Commands;

use Drupal\lasig_membership\MemberListParser;
use Drupal\lasig_membership\MembershipManager;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Drush commands for member uploads.
 */
final class LasigMembershipCommands extends DrushCommands {

  public function __construct(
    private readonly MemberListParser $parser,
    private readonly MembershipManager $manager,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('lasig_membership.parser'),
      $container->get('lasig_membership.manager'),
    );
  }

  /**
   * Creates and renews members from a CSV file.
   */
  #[CLI\Command(name: 'lasig-membership:import', aliases: ['lmi'])]
  #[CLI\Argument(name: 'file', description: 'CSV file: first name, last name, email, optional expiration date.')]
  #[CLI\Option(name: 'expires', description: 'Expiration date, Y-m-d. Default: the end of this month, one year on.')]
  #[CLI\Option(name: 'ignore-file-dates', description: 'Use --expires for every row, even rows with their own date.')]
  #[CLI\Option(name: 'allow-shorten', description: 'Let an earlier date replace a later one already on an account.')]
  #[CLI\Option(name: 'email', description: 'Email new members a link to set their password.')]
  #[CLI\Option(name: 'dry-run', description: 'Show what would happen; change nothing.')]
  #[CLI\Usage(name: 'drush lasig-membership:import members.csv --dry-run', description: 'Check a list.')]
  public function import(string $file, array $options = ['expires' => NULL, 'ignore-file-dates' => FALSE, 'allow-shorten' => FALSE, 'email' => FALSE, 'dry-run' => FALSE]): void {
    $path = str_starts_with($file, '/') ? $file : getcwd() . '/' . $file;
    if (!is_readable($path)) {
      throw new \InvalidArgumentException("Cannot read $file.");
    }
    $expires = $options['expires'] ?: $this->manager->defaultExpiry();
    if ($this->parser->date($expires) !== $expires) {
      throw new \InvalidArgumentException('--expires must be a date like 2027-12-31.');
    }
    $parsed = $this->parser->parse((string) file_get_contents($path));
    foreach ($parsed['notes'] as $note) {
      $this->io()->note($note);
    }
    $plan = $this->manager->plan($parsed['rows'], $expires, !$options['ignore-file-dates'], (bool) $options['allow-shorten']);
    $table = [];
    foreach ($plan as $row) {
      $table[] = [$row['line'], $row['action'], trim($row['first'] . ' ' . $row['last']), $row['email'], $row['action'] === 'skip' ? '' : $row['expires'], implode(' ', array_merge($row['errors'], $row['notes']))];
    }
    $this->io()->table(['Line', 'Action', 'Name', 'Email', 'Expires', 'Notes'], $table);
    $counts = MembershipManager::counts($plan);
    $this->io()->writeln(sprintf('%d new, %d renewals, %d skipped.', $counts['create'], $counts['renew'], $counts['skip']));
    if ($options['dry-run'] || !$this->io()->confirm('Apply these changes?', FALSE)) {
      return;
    }
    $done = ['created' => 0, 'renewed' => 0, 'skipped' => 0];
    foreach ($plan as $row) {
      $done[$this->manager->apply($row, (bool) $options['email'])]++;
    }
    $this->io()->success(sprintf('%d created, %d renewed.', $done['created'], $done['renewed']));
  }

  /**
   * Checks a discount code without using it.
   */
  #[CLI\Command(name: 'lasig-membership:code-check', aliases: ['lmcc'])]
  #[CLI\Argument(name: 'code', description: 'The code.')]
  #[CLI\Argument(name: 'email', description: 'Email address it would be used with.')]
  public function codeCheck(string $code, string $email = ''): void {
    $check = \Drupal::service('lasig_membership.codes')->check($code, $email);
    $this->io()->writeln(($check['ok'] ? 'Usable: ' : 'Not usable: ') . $check['message']);
  }

  /**
   * Removes the Member role from memberships that have ended.
   */
  #[CLI\Command(name: 'lasig-membership:expire')]
  public function expire(): void {
    $this->io()->writeln(sprintf('%d memberships ended.', $this->manager->expire()));
  }

}

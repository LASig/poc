<?php

declare(strict_types=1);

namespace Drupal\lasig_membership;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Password\PasswordGeneratorInterface;
use Drupal\user\UserInterface;
use Psr\Log\LoggerInterface;

/**
 * Plans and applies member uploads, and ends expired memberships.
 *
 * An upload is planned first (what will happen to each row, nothing saved)
 * and applied only when the operator confirms.
 */
class MembershipManager {

  const ROLE = 'member';

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
    protected LoggerInterface $logger,
    protected PasswordGeneratorInterface $passwordGenerator,
  ) {}

  /**
   * Today in the site's time zone.
   */
  public function today(): \DateTimeImmutable {
    $zone = $this->configFactory->get('system.date')->get('timezone.default') ?: 'America/Los_Angeles';
    return (new \DateTimeImmutable('@' . $this->time->getRequestTime()))->setTimezone(new \DateTimeZone($zone));
  }

  /**
   * The default expiration for an upload made today.
   */
  public function defaultExpiry(): string {
    $months = (int) ($this->configFactory->get('lasig_membership.settings')->get('default_months') ?: 12);
    return MemberListParser::defaultExpiry($this->today(), $months);
  }

  /**
   * Decides what to do with each row.
   *
   * @param array $rows
   *   Rows from MemberListParser::parse().
   * @param string $expires
   *   The operator's expiration date, Y-m-d.
   * @param bool $use_file_dates
   *   Use a row's own date where it has one.
   * @param bool $allow_shorten
   *   Let an earlier date replace a later one already on an account.
   *
   * @return array
   *   The rows, each with 'action' (create, renew, skip), 'expires' (the
   *   date to save), 'uid', 'notes' (sentences).
   */
  public function plan(array $rows, string $expires, bool $use_file_dates, bool $allow_shorten): array {
    $seen = [];
    $today = $this->today()->format('Y-m-d');
    foreach ($rows as &$row) {
      $row += ['notes' => [], 'uid' => NULL];
      if ($row['errors']) {
        $row['action'] = 'skip';
        continue;
      }
      if (isset($seen[$row['email']])) {
        $row['action'] = 'skip';
        $row['errors'][] = sprintf('Same email as line %d.', $seen[$row['email']]);
        continue;
      }
      $seen[$row['email']] = $row['line'];
      $date = $use_file_dates && $row['expires'] !== '' ? $row['expires'] : $expires;
      if ($date < $today) {
        $row['notes'][] = 'This date has already passed, so the membership will show as expired.';
      }
      $account = $this->findByEmail($row['email']);
      if (!$account) {
        $row['action'] = 'create';
        $row['expires'] = $date;
        continue;
      }
      $row['action'] = 'renew';
      $row['uid'] = (int) $account->id();
      $current = $this->expiry($account);
      if ($current !== '' && $current > $date && !$allow_shorten) {
        $row['notes'][] = sprintf('Already a member through %s, which is later; that date is kept.', $current);
        $date = $current;
      }
      $row['expires'] = $date;
      if (!$account->isActive()) {
        $row['notes'][] = 'This account is blocked and stays blocked.';
      }
      if ($account->hasPermission('administer users') || in_array('administrator', $account->getRoles(), TRUE)) {
        $row['notes'][] = 'This is an administrator account; only its membership changes.';
      }
    }
    return $rows;
  }

  /**
   * Counts of each action in a plan.
   */
  public static function counts(array $plan): array {
    $counts = ['create' => 0, 'renew' => 0, 'skip' => 0];
    foreach ($plan as $row) {
      $counts[$row['action']]++;
    }
    return $counts;
  }

  /**
   * Creates or renews one member.
   *
   * @return string
   *   'created', 'renewed' or 'skipped'.
   */
  public function apply(array $row, bool $notify): string {
    if ($row['action'] === 'skip') {
      return 'skipped';
    }
    $storage = $this->entityTypeManager->getStorage('user');
    // Look again: the account may have been made since the preview.
    $account = $this->findByEmail($row['email']);
    if (!$account) {
      /** @var \Drupal\user\UserInterface $account */
      $account = $storage->create([
        'name' => $this->username($row['email']),
        'mail' => $row['email'],
        'init' => $row['email'],
        'pass' => $this->passwordGenerator->generate(24),
        'status' => 1,
      ]);
      $account->set('field_first_name', $row['first']);
      $account->set('field_last_name', $row['last']);
      $result = 'created';
    }
    else {
      // Names already on an account are the member's own; fill only blanks.
      foreach (['field_first_name' => 'first', 'field_last_name' => 'last'] as $field => $key) {
        if ($account->get($field)->isEmpty()) {
          $account->set($field, $row[$key]);
        }
      }
      $result = 'renewed';
    }
    $account->addRole(self::ROLE);
    $account->set('field_member_expires', $row['expires']);
    $account->save();
    if ($result === 'created' && $notify) {
      _user_mail_notify('register_admin_created', $account);
    }
    $this->logger->info('Member @result: @mail through @date.', ['@result' => $result, '@mail' => $row['email'], '@date' => $row['expires']]);
    return $result;
  }

  /**
   * The new expiration for someone joining or renewing today.
   *
   * A current member gets the default length counted from the end of their
   * current expiration month; anyone else gets the default from today.
   */
  public function renewalExpiry(?UserInterface $account): string {
    $months = (int) ($this->configFactory->get('lasig_membership.settings')->get('default_months') ?: 12);
    $current = $account ? $this->expiry($account) : '';
    if ($current !== '' && $current >= $this->today()->format('Y-m-d')) {
      return MemberListParser::defaultExpiry(new \DateTimeImmutable($current), $months);
    }
    return $this->defaultExpiry();
  }

  /**
   * Removes the Member role from memberships that have ended.
   *
   * A membership runs through its expiration day, so it ends on the day
   * after. The account and its dates stay; renewing gives the role back.
   *
   * @return int
   *   How many members were changed.
   */
  public function expire(): int {
    if (!$this->configFactory->get('lasig_membership.settings')->get('remove_role_on_expiry')) {
      return 0;
    }
    $storage = $this->entityTypeManager->getStorage('user');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('roles', self::ROLE)
      ->condition('field_member_expires', $this->today()->format('Y-m-d'), '<')
      ->execute();
    foreach ($storage->loadMultiple($ids) as $account) {
      $account->removeRole(self::ROLE);
      $account->save();
      $this->logger->info('Membership ended for @mail (expired @date).', ['@mail' => $account->getEmail(), '@date' => $this->expiry($account)]);
    }
    return count($ids);
  }

  /**
   * A member's status on a date: current, ending (within 30 days), expired.
   */
  public function status(UserInterface $account): string {
    $expires = $this->expiry($account);
    if ($expires === '') {
      return 'none';
    }
    $today = $this->today();
    if ($expires < $today->format('Y-m-d')) {
      return 'expired';
    }
    return $expires <= $today->modify('+30 days')->format('Y-m-d') ? 'ending' : 'current';
  }

  /**
   * An account's expiration date, Y-m-d, or ''.
   */
  public function expiry(UserInterface $account): string {
    return $account->hasField('field_member_expires') && !$account->get('field_member_expires')->isEmpty()
      ? (string) $account->get('field_member_expires')->value : '';
  }

  /**
   * The account with this email. The database compares emails without
   * regard to case, as core's user_load_by_mail() does.
   */
  public function findByEmail(string $email): ?UserInterface {
    $ids = $this->entityTypeManager->getStorage('user')->getQuery()->accessCheck(FALSE)
      ->condition('mail', $email)->range(0, 1)->execute();
    return $ids ? $this->entityTypeManager->getStorage('user')->load(reset($ids)) : NULL;
  }

  /**
   * A free username: the email address, so members sign in with it.
   */
  protected function username(string $email): string {
    $base = mb_substr($email, 0, 56);
    $name = $base;
    $storage = $this->entityTypeManager->getStorage('user');
    for ($i = 2; $storage->loadByProperties(['name' => $name]); $i++) {
      $name = $base . '-' . $i;
    }
    return $name;
  }

}

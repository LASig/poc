<?php

declare(strict_types=1);

namespace Drupal\lasig_membership;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountProxyInterface;
use Psr\Log\LoggerInterface;

/**
 * Membership discount codes.
 *
 * Codes are made ahead of time, in batches, and work for a set period (at
 * most a month, a setting). A batch is one of two kinds:
 * - single: generated codes, each usable once. Made for a list of people,
 *   each code belongs to one email address and works only with it; or made
 *   as a number of codes for handing out;
 * - shared: one code for a general promotion (such as SIGGRAPH2027) that
 *   anyone can use, once per email address, optionally up to a total number
 *   of uses.
 * A batch gives a percentage off, an amount off, or a free membership. Codes
 * are for membership fees only; events are free to members.
 *
 * Nothing here takes payment: check() says whether a code can be used and
 * what it is worth, and redeem() records a use. A free code can be redeemed
 * on the site now; others wait for an online sign-up page.
 */
class DiscountCodes {

  /**
   * Letters and digits that can't be mistaken for each other (no 0/O, 1/I/L).
   */
  const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

  /**
   * Random characters in a generated code (31^8 ≈ 850 billion).
   */
  const LENGTH = 8;

  /**
   * Most codes in one single-use batch.
   */
  const MAX_BATCH = 1000;

  public function __construct(
    protected Connection $database,
    protected MembershipManager $members,
    protected TimeInterface $time,
    protected AccountProxyInterface $currentUser,
    protected LoggerInterface $logger,
  ) {}

  /**
   * The form a code is stored and compared in: capitals and digits only.
   *
   * "siggraph-2027 " and "SIGGRAPH2027" are the same code.
   */
  public static function normalize(string $code): string {
    return preg_replace('/[^A-Z0-9]/', '', strtoupper($code));
  }

  /**
   * How a code is shown: generated codes as XXXX-XXXX.
   */
  public static function display(string $code, string $kind): string {
    return $kind === 'single' && strlen($code) > 4 ? implode('-', str_split($code, 4)) : $code;
  }

  /**
   * A random code, optionally after a prefix such as "EC".
   */
  public static function generate(string $prefix = ''): string {
    $code = self::normalize($prefix);
    for ($i = 0; $i < self::LENGTH; $i++) {
      $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
    }
    return $code;
  }

  /**
   * What a batch gives, in words: "25% off", "$10.00 off", "Free membership".
   */
  public static function describe(array $batch): string {
    return match ($batch['discount_type']) {
      'percent' => rtrim(rtrim(number_format((float) $batch['discount_value'], 2), '0'), '.') . '% off',
      'amount' => '$' . number_format((float) $batch['discount_value'], 2) . ' off',
      default => 'Free membership',
    };
  }

  /**
   * The price after a batch's discount, never below zero.
   */
  public static function apply(array $batch, float $price): float {
    $after = match ($batch['discount_type']) {
      'percent' => $price * (1 - min(100, (float) $batch['discount_value']) / 100),
      'amount' => $price - (float) $batch['discount_value'],
      default => 0.0,
    };
    return round(max(0.0, $after), 2);
  }

  /**
   * Whether a code can be used, from what is known about it.
   *
   * @param array|null $batch
   *   The batch, or NULL when no such code exists.
   * @param int $uses
   *   Uses of this code so far.
   * @param bool $used_by_email
   *   Whether this email address has already used it.
   * @param string $today
   *   Y-m-d.
   * @param string $owner
   *   The email address the code belongs to, or '' if anyone may use it.
   * @param string $email
   *   The email address it is being used with.
   *
   * @return string
   *   '' when it can be used, else the reason it can't, for the person.
   */
  public static function evaluate(?array $batch, int $uses, bool $used_by_email, string $today, string $owner = '', string $email = ''): string {
    if (!$batch) {
      return 'That code was not found. Check it for typos.';
    }
    if (empty($batch['status'])) {
      return 'That code has been withdrawn.';
    }
    if (!empty($batch['starts']) && $today < $batch['starts']) {
      return sprintf('That code can be used from %s.', self::date($batch['starts']));
    }
    if (!empty($batch['ends']) && $today > $batch['ends']) {
      return sprintf('That code expired on %s.', self::date($batch['ends']));
    }
    if ($owner !== '' && strtolower($owner) !== strtolower($email)) {
      return 'That code is for someone else. Use the email address it was sent to.';
    }
    if ($used_by_email) {
      return 'That code has already been used with this email address.';
    }
    if ($batch['kind'] === 'single' && $uses >= 1) {
      return 'That code has already been used.';
    }
    if (!empty($batch['max_uses']) && $uses >= (int) $batch['max_uses']) {
      return 'That code has been used the most times allowed.';
    }
    return '';
  }

  /**
   * Makes a batch and its codes.
   *
   * @param array $values
   *   label, kind (single|shared), discount_type (percent|amount|free),
   *   discount_value, starts, ends (Y-m-d), max_uses (0 = no limit), and
   *   for single batches prefix and either emails (one code each, theirs
   *   alone) or count; for shared batches code.
   *
   * @return int
   *   The batch ID.
   */
  public function create(array $values): int {
    $kind = $values['kind'] === 'shared' ? 'shared' : 'single';
    $transaction = $this->database->startTransaction();
    $batch_id = (int) $this->database->insert('lasig_membership_code_batch')->fields([
      'label' => mb_substr(trim((string) $values['label']), 0, 128),
      'kind' => $kind,
      'discount_type' => $values['discount_type'],
      'discount_value' => $values['discount_type'] === 'free' ? 0 : (float) $values['discount_value'],
      'starts' => $values['starts'] ?: NULL,
      'ends' => $values['ends'] ?: NULL,
      'max_uses' => $kind === 'single' ? 1 : (int) ($values['max_uses'] ?? 0),
      'status' => 1,
      'uid' => (int) $this->currentUser->id(),
      'created' => $this->time->getRequestTime(),
    ])->execute();

    if ($kind === 'shared') {
      $this->insertCode($batch_id, self::normalize((string) $values['code']));
    }
    else {
      $owners = self::emails((string) ($values['emails'] ?? ''))['valid'];
      $count = $owners ? count($owners) : max(1, min(self::MAX_BATCH, (int) $values['count']));
      for ($made = 0, $tries = 0; $made < $count && $tries < $count * 5; $tries++) {
        if ($this->insertCode($batch_id, self::generate((string) ($values['prefix'] ?? '')), TRUE, $owners[$made] ?? NULL)) {
          $made++;
        }
      }
    }
    unset($transaction);
    $this->logger->info('Made discount code batch @id, "@label".', ['@id' => $batch_id, '@label' => $values['label']]);
    return $batch_id;
  }

  /**
   * Whether a code already exists (any batch).
   */
  public function exists(string $code): bool {
    return (bool) $this->database->select('lasig_membership_code', 'c')->fields('c', ['id'])
      ->condition('code', self::normalize($code))->execute()->fetchField();
  }

  /**
   * Checks a code for an email address.
   *
   * @return array
   *   'ok' (bool), 'message' (why not, or what it gives), 'batch', 'code_id'.
   */
  public function check(string $code, string $email): array {
    $row = $this->find($code);
    $batch = $row ? $this->batch((int) $row->batch_id) : NULL;
    $used = $row && $email !== '' && $this->database->select('lasig_membership_code_use', 'u')->fields('u', ['id'])
      ->condition('code_id', $row->id)->condition('email', strtolower($email))->execute()->fetchField();
    $reason = self::evaluate($batch, $row ? (int) $row->uses : 0, (bool) $used, $this->members->today()->format('Y-m-d'), $row ? (string) $row->email : '', $email);
    return [
      'ok' => $reason === '',
      'message' => $reason === '' ? self::describe($batch) : $reason,
      'batch' => $batch,
      'code_id' => $row ? (int) $row->id : NULL,
    ];
  }

  /**
   * Records a use, if the code can still be used.
   *
   * The use count only goes up while it is under the limit, so two people
   * using the last use at the same moment can't both succeed.
   *
   * @throws \RuntimeException
   *   With the reason, when the code can't be used.
   */
  public function redeem(string $code, string $email, int $uid, string $note): array {
    $check = $this->check($code, $email);
    if (!$check['ok']) {
      throw new \RuntimeException($check['message']);
    }
    $limit = (int) $check['batch']['max_uses'];
    $transaction = $this->database->startTransaction();
    $update = $this->database->update('lasig_membership_code')
      ->expression('uses', 'uses + 1')
      ->condition('id', $check['code_id']);
    if ($limit > 0) {
      $update->condition('uses', $limit, '<');
    }
    if (!$update->execute()) {
      $transaction->rollBack();
      throw new \RuntimeException('That code has just been used up.');
    }
    $this->database->insert('lasig_membership_code_use')->fields([
      'code_id' => $check['code_id'],
      'email' => strtolower($email),
      'uid' => $uid,
      'created' => $this->time->getRequestTime(),
      'note' => mb_substr($note, 0, 255),
    ])->execute();
    $this->logger->info('Code @code used by @mail (@note).', ['@code' => self::normalize($code), '@mail' => $email, '@note' => $note]);
    return $check;
  }

  /**
   * All batches, newest first, with code and use counts.
   */
  public function batches(): array {
    $query = $this->database->select('lasig_membership_code_batch', 'b')->fields('b');
    $query->leftJoin('lasig_membership_code', 'c', 'c.batch_id = b.id');
    $query->addExpression('COUNT(c.id)', 'codes');
    $query->addExpression('COALESCE(SUM(c.uses), 0)', 'used');
    $query->groupBy('b.id')->orderBy('b.id', 'DESC');
    // Group by every batch column, for databases that insist.
    foreach (['label', 'kind', 'discount_type', 'discount_value', 'starts', 'ends', 'max_uses', 'status', 'uid', 'created'] as $column) {
      $query->groupBy('b.' . $column);
    }
    return array_map(fn($row) => (array) $row, $query->execute()->fetchAll());
  }

  /**
   * One batch, or NULL.
   */
  public function batch(int $id): ?array {
    $row = $this->database->select('lasig_membership_code_batch', 'b')->fields('b')->condition('id', $id)->execute()->fetchAssoc();
    return $row ?: NULL;
  }

  /**
   * Splits a list of email addresses (one per line, or separated by commas).
   *
   * @return array
   *   'valid' (lower case, no repeats) and 'invalid'.
   */
  public static function emails(string $text): array {
    $valid = $invalid = [];
    foreach (preg_split('/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY) as $item) {
      $item = strtolower(trim($item, '<>"\''));
      if (filter_var($item, FILTER_VALIDATE_EMAIL)) {
        $valid[$item] = $item;
      }
      else {
        $invalid[] = $item;
      }
    }
    return ['valid' => array_values($valid), 'invalid' => $invalid];
  }

  /**
   * Why a period can't be used, or '' if it can.
   */
  public static function periodProblem(string $starts, string $ends, int $max_days): string {
    if ($starts === '' || $ends === '') {
      return 'Every code needs a first and a last day.';
    }
    if ($ends < $starts) {
      return 'The last day is before the first day.';
    }
    $days = (new \DateTimeImmutable($starts))->diff(new \DateTimeImmutable($ends))->days + 1;
    if ($days > $max_days) {
      return sprintf('Codes can work for at most %d days; this period is %d days.', $max_days, $days);
    }
    return '';
  }

  /**
   * A batch's codes with their uses: code, email (owner), uses, used_by
   * (emails), last_used.
   */
  public function codes(int $batch_id): array {
    $codes = [];
    $result = $this->database->select('lasig_membership_code', 'c')->fields('c', ['id', 'code', 'uses', 'email'])
      ->condition('batch_id', $batch_id)->orderBy('id')->execute();
    foreach ($result as $row) {
      $codes[$row->id] = ['code' => $row->code, 'email' => (string) $row->email, 'uses' => (int) $row->uses, 'used_by' => [], 'last_used' => 0];
    }
    if ($codes) {
      $uses = $this->database->select('lasig_membership_code_use', 'u')->fields('u', ['code_id', 'email', 'created'])
        ->condition('code_id', array_keys($codes), 'IN')->orderBy('created')->execute();
      foreach ($uses as $use) {
        $codes[$use->code_id]['used_by'][] = $use->email;
        $codes[$use->code_id]['last_used'] = (int) $use->created;
      }
    }
    return $codes;
  }

  /**
   * Withdraws a batch, or puts it back.
   */
  public function setStatus(int $batch_id, bool $active): void {
    $this->database->update('lasig_membership_code_batch')->fields(['status' => (int) $active])->condition('id', $batch_id)->execute();
  }

  /**
   * The code's row, or NULL.
   */
  protected function find(string $code): ?object {
    $key = self::normalize($code);
    if ($key === '') {
      return NULL;
    }
    return $this->database->select('lasig_membership_code', 'c')->fields('c')->condition('code', $key)->execute()->fetchObject() ?: NULL;
  }

  /**
   * Adds a code; with $quiet, a clash returns FALSE instead of failing.
   */
  protected function insertCode(int $batch_id, string $code, bool $quiet = FALSE, ?string $email = NULL): bool {
    if ($quiet && $this->exists($code)) {
      return FALSE;
    }
    $this->database->insert('lasig_membership_code')->fields(['batch_id' => $batch_id, 'code' => $code, 'uses' => 0, 'email' => $email])->execute();
    return TRUE;
  }

  /**
   * Y-m-d as "December 31, 2027".
   */
  protected static function date(string $ymd): string {
    return (new \DateTimeImmutable($ymd))->format('F j, Y');
  }

}

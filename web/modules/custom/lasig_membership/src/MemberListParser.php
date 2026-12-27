<?php

declare(strict_types=1);

namespace Drupal\lasig_membership;

/**
 * Reads a member list pasted from a spreadsheet or uploaded as CSV.
 *
 * Accepts comma-, tab- or semicolon-separated rows. A header row is
 * recognised by its column names (First name, Last name, Email, Expires, or
 * one Name column); without one, the columns are taken as first name, last
 * name, email, and an optional expiration date. Nothing here touches the
 * site, so a list can be checked before any account is made.
 */
class MemberListParser {

  /**
   * Header names for each column, lower case without punctuation.
   */
  const HEADERS = [
    'first' => ['first', 'first name', 'firstname', 'given name', 'given'],
    'last' => ['last', 'last name', 'lastname', 'surname', 'family name'],
    'name' => ['name', 'full name', 'member', 'member name'],
    'email' => ['email', 'e mail', 'email address', 'e mail address', 'mail'],
    'expires' => ['expires', 'expiration', 'expiration date', 'expiry', 'expiry date', 'expires on', 'renewal date', 'paid through', 'member through', 'through'],
  ];

  /**
   * Most rows read at once.
   */
  const MAX_ROWS = 2000;

  /**
   * Parses the list.
   *
   * @return array
   *   'rows': each with line, first, last, email, expires (Y-m-d or ''),
   *   errors (list of sentences); 'notes': sentences about the whole list.
   */
  public function parse(string $text): array {
    $text = $this->clean($text);
    $lines = array_values(array_filter(preg_split('/\R/', $text), fn($l) => trim($l, " \t,;") !== ''));
    if (!$lines) {
      return ['rows' => [], 'notes' => ['The list is empty.']];
    }
    $sep = $this->separator($lines[0]);
    $records = [];
    foreach ($lines as $i => $line) {
      $records[$i + 1] = array_map('trim', str_getcsv($line, $sep, '"', ''));
    }

    $notes = [];
    $first_line = array_key_first($records);
    $map = $this->headerMap($records[$first_line]);
    if ($map) {
      unset($records[$first_line]);
      $notes[] = 'Read the column names from the first row.';
    }
    else {
      $map = ['first' => 0, 'last' => 1, 'email' => 2, 'expires' => 3];
      // A list without names: "Name, Email" or just emails is too unclear.
      $notes[] = 'No header row: columns read as first name, last name, email, and an optional expiration date.';
    }
    if (count($records) > self::MAX_ROWS) {
      $notes[] = sprintf('Only the first %d rows were read; upload the rest separately.', self::MAX_ROWS);
      $records = array_slice($records, 0, self::MAX_ROWS, TRUE);
    }

    $rows = [];
    foreach ($records as $line => $cells) {
      $rows[] = $this->row($line, $cells, $map);
    }
    return ['rows' => $rows, 'notes' => $notes];
  }

  /**
   * One member from one row.
   */
  protected function row(int $line, array $cells, array $map): array {
    $cell = fn(string $key) => isset($map[$key]) ? trim((string) ($cells[$map[$key]] ?? '')) : '';
    $first = $cell('first');
    $last = $cell('last');
    if ($first === '' && $last === '' && ($name = $cell('name')) !== '') {
      [$first, $last] = $this->splitName($name);
    }
    $email = strtolower(trim($cell('email'), " <>\t"));
    if (preg_match('/<([^>]+@[^>]+)>/', $cell('email'), $m)) {
      $email = strtolower($m[1]);
    }
    $raw_date = $cell('expires');
    $errors = [];
    if ($first === '' || $last === '') {
      $errors[] = 'First and last name are both needed.';
    }
    if ($email === '') {
      $errors[] = 'No email address.';
    }
    elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
      $errors[] = sprintf('"%s" is not an email address.', $email);
    }
    $expires = '';
    if ($raw_date !== '') {
      $expires = $this->date($raw_date) ?? '';
      if ($expires === '') {
        $errors[] = sprintf('"%s" is not a date this can read; use 2027-12-31 or 12/31/2027.', $raw_date);
      }
    }
    return [
      'line' => $line,
      'first' => $this->tidyName($first),
      'last' => $this->tidyName($last),
      'email' => $email,
      'expires' => $expires,
      'errors' => $errors,
    ];
  }

  /**
   * Maps column keys to positions, or [] if the row is not a header.
   */
  public function headerMap(array $cells): array {
    $map = [];
    foreach ($cells as $i => $cell) {
      $name = trim(preg_replace('/[^a-z]+/', ' ', strtolower($cell)));
      foreach (self::HEADERS as $key => $names) {
        if (!isset($map[$key]) && in_array($name, $names, TRUE)) {
          $map[$key] = $i;
        }
      }
    }
    $has_name = isset($map['name']) || (isset($map['first']) && isset($map['last']));
    return $has_name && isset($map['email']) ? $map : [];
  }

  /**
   * Reads a date: 2027-12-31, 12/31/2027, 12/31/27, Dec 31 2027, or a
   * spreadsheet day number such as 46752.
   *
   * @return string|null
   *   Y-m-d, or NULL if it can't be read.
   */
  public function date(string $text): ?string {
    $text = trim($text);
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $text, $m)) {
      [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
    }
    elseif (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{2}|\d{4})$#', $text, $m)) {
      [$mo, $d, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
      $y += $y < 100 ? 2000 : 0;
    }
    elseif (preg_match('/^\d{5}$/', $text)) {
      // Spreadsheet serial day: 1 = 1900-01-01, with the 1900 leap-year bug.
      $date = (new \DateTimeImmutable('1899-12-30', new \DateTimeZone('UTC')))->modify('+' . (int) $text . ' days');
      return $date->format('Y') >= 2000 && $date->format('Y') <= 2100 ? $date->format('Y-m-d') : NULL;
    }
    elseif (preg_match('/[a-z]/i', $text) && ($ts = strtotime($text . ' 12:00 UTC')) !== FALSE) {
      [$y, $mo, $d] = array_map('intval', explode('-', gmdate('Y-n-j', $ts)));
    }
    else {
      return NULL;
    }
    if (!checkdate($mo, $d, $y) || $y < 2000 || $y > 2100) {
      return NULL;
    }
    return sprintf('%04d-%02d-%02d', $y, $mo, $d);
  }

  /**
   * The default expiration: the end of the month that is $months after the
   * current one. On any day in December 2026 with 12 months: 2027-12-31.
   */
  public static function defaultExpiry(\DateTimeImmutable $today, int $months = 12): string {
    $first = $today->modify('first day of this month');
    return $first->modify(sprintf('+%d months', $months))->modify('last day of this month')->format('Y-m-d');
  }

  /**
   * Splits "First Last", "First Middle Last" or "Last, First".
   */
  protected function splitName(string $name): array {
    if (str_contains($name, ',')) {
      [$last, $first] = array_map('trim', explode(',', $name, 2));
      return [$first, $last];
    }
    $parts = preg_split('/\s+/', trim($name));
    if (count($parts) < 2) {
      return [$name, ''];
    }
    $last = array_pop($parts);
    return [implode(' ', $parts), $last];
  }

  /**
   * Fixes ALL-CAPS or all-lower-case names; leaves mixed case alone.
   */
  protected function tidyName(string $name): string {
    $name = preg_replace('/\s+/', ' ', trim($name));
    if ($name !== '' && ($name === mb_strtoupper($name) || $name === mb_strtolower($name))) {
      $name = mb_convert_case(mb_strtolower($name), MB_CASE_TITLE);
    }
    return $name;
  }

  /**
   * The separator used in the first row.
   */
  protected function separator(string $line): string {
    $counts = ["\t" => substr_count($line, "\t"), ',' => substr_count($line, ','), ';' => substr_count($line, ';')];
    arsort($counts);
    return (string) array_key_first($counts);
  }

  /**
   * Removes a byte-order mark and odd spaces from pasted text.
   */
  protected function clean(string $text): string {
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
    if (!mb_check_encoding($text, 'UTF-8')) {
      $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    }
    return preg_replace('/[\x{00A0}\x{2000}-\x{200B}\x{202F}\x{FEFF}]/u', ' ', $text);
  }

}

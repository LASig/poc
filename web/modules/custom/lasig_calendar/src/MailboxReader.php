<?php

declare(strict_types=1);

namespace Drupal\lasig_calendar;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\key\KeyRepositoryInterface;

/**
 * Reads new messages from the announcements mailbox over IMAP.
 *
 * A small IMAP client of its own, so nothing depends on PHP's IMAP
 * extension (no longer part of PHP). It only reads: messages are fetched
 * without being marked, then marked as read once processed. Nothing is
 * moved or deleted.
 *
 * The password is a Key (from a file outside the web root); the server,
 * port, user and folder are settings.
 */
class MailboxReader {

  /**
   * The open connection.
   *
   * @var resource|null
   */
  protected $stream = NULL;

  /**
   * Command tag counter.
   */
  protected int $tag = 0;

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected KeyRepositoryInterface $keyRepository,
  ) {}

  /**
   * Whether the mailbox is switched on and set up.
   */
  public function configured(): bool {
    $s = $this->configFactory->get('lasig_calendar.settings');
    return (bool) $s->get('mailbox_enabled') && $s->get('imap_host') && $s->get('imap_user') && $s->get('imap_password_key');
  }

  /**
   * Opens the mailbox folder.
   *
   * @return array
   *   'uidvalidity' and 'exists' (number of messages).
   */
  public function open(): array {
    $s = $this->configFactory->get('lasig_calendar.settings');
    $host = (string) $s->get('imap_host');
    $port = (int) ($s->get('imap_port') ?: 993);
    $encryption = (string) ($s->get('imap_encryption') ?: 'ssl');
    $key = $this->keyRepository->getKey((string) $s->get('imap_password_key'));
    $password = $key ? trim((string) $key->getKeyValue()) : '';
    if ($host === '' || $password === '') {
      throw new \RuntimeException('The mailbox is not set up: enter the server and choose the password key in the calendar settings.');
    }

    $context = stream_context_create(['ssl' => ['verify_peer' => TRUE, 'verify_peer_name' => TRUE, 'SNI_enabled' => TRUE, 'peer_name' => $host]]);
    $address = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $stream = @stream_socket_client($address, $errno, $error, 20, STREAM_CLIENT_CONNECT, $context);
    if (!$stream) {
      throw new \RuntimeException("Could not connect to the mail server $host:$port ($error).");
    }
    stream_set_timeout($stream, 30);
    $this->stream = $stream;
    $greeting = $this->readLine();
    if (!str_starts_with($greeting, '* OK') && !str_starts_with($greeting, '* PREAUTH')) {
      throw new \RuntimeException('The mail server did not greet as an IMAP server.');
    }
    if ($encryption === 'starttls') {
      $this->command('STARTTLS');
      if (!stream_socket_enable_crypto($stream, TRUE, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
        throw new \RuntimeException('Could not start an encrypted connection with the mail server.');
      }
    }
    $this->command('LOGIN ' . $this->quote((string) $s->get('imap_user')) . ' ' . $this->quote($password), 'Signing in to the mailbox failed: check the user and the password key.');

    $uidvalidity = 0;
    $exists = 0;
    foreach ($this->command('SELECT ' . $this->quote((string) ($s->get('imap_folder') ?: 'INBOX')))['lines'] as $line) {
      if (preg_match('/\[UIDVALIDITY (\d+)\]/', $line, $m)) {
        $uidvalidity = (int) $m[1];
      }
      if (preg_match('/^\* (\d+) EXISTS/', $line, $m)) {
        $exists = (int) $m[1];
      }
    }
    return ['uidvalidity' => $uidvalidity, 'exists' => $exists];
  }

  /**
   * UIDs of messages after a UID, or (with $after 0) since a date.
   *
   * @return int[]
   *   Oldest first.
   */
  public function newUids(int $after, string $since_date): array {
    $criteria = $after > 0 ? 'UID ' . ($after + 1) . ':*' : 'SINCE ' . $since_date;
    $uids = [];
    foreach ($this->command('UID SEARCH ' . $criteria)['lines'] as $line) {
      if (str_starts_with($line, '* SEARCH')) {
        foreach (preg_split('/\s+/', trim(substr($line, 8))) as $uid) {
          // "n:*" always returns the newest message, even if it is older.
          if ($uid !== '' && (int) $uid > $after) {
            $uids[] = (int) $uid;
          }
        }
      }
    }
    sort($uids);
    return $uids;
  }

  /**
   * The raw message, without marking it read.
   */
  public function fetch(int $uid): string {
    $response = $this->command("UID FETCH $uid (BODY.PEEK[])");
    if ($response['literals'] === []) {
      throw new \RuntimeException("Message $uid could not be read.");
    }
    return $response['literals'][0];
  }

  /**
   * Marks a message read.
   */
  public function markSeen(int $uid): void {
    $this->command("UID STORE $uid +FLAGS.SILENT (\\Seen)");
  }

  /**
   * Signs out and closes the connection.
   */
  public function close(): void {
    if ($this->stream) {
      try {
        $this->command('LOGOUT');
      }
      catch (\Throwable) {
      }
      fclose($this->stream);
      $this->stream = NULL;
    }
  }

  /**
   * Sends a command and reads its whole response.
   *
   * @return array
   *   'lines' (untagged lines) and 'literals' (the {n} blocks, in order).
   */
  protected function command(string $command, string $failure = ''): array {
    $tag = 'L' . (++$this->tag);
    fwrite($this->stream, "$tag $command\r\n");
    $lines = $literals = [];
    while (TRUE) {
      $line = $this->readLine();
      // A literal: the line ends with {size}, followed by that many bytes.
      while (preg_match('/\{(\d+)\}$/', $line, $m)) {
        $literals[] = $this->readBytes((int) $m[1]);
        $line .= ' ' . $this->readLine();
      }
      if (str_starts_with($line, "$tag ")) {
        if (!preg_match("/^$tag OK/i", $line)) {
          $verb = strtok($command, ' ');
          throw new \RuntimeException($failure !== '' ? $failure : "The mail server refused $verb: " . substr($line, strlen($tag) + 1));
        }
        return ['lines' => $lines, 'literals' => $literals];
      }
      $lines[] = $line;
    }
  }

  /**
   * One line, without its line ending.
   */
  protected function readLine(): string {
    $line = fgets($this->stream);
    if ($line === FALSE) {
      $meta = stream_get_meta_data($this->stream);
      throw new \RuntimeException($meta['timed_out'] ? 'The mail server stopped answering.' : 'The mail server closed the connection.');
    }
    return rtrim($line, "\r\n");
  }

  /**
   * Exactly $count bytes.
   */
  protected function readBytes(int $count): string {
    $data = '';
    while (strlen($data) < $count) {
      $chunk = fread($this->stream, $count - strlen($data));
      if ($chunk === FALSE || $chunk === '') {
        throw new \RuntimeException('The mail server closed the connection while sending a message.');
      }
      $data .= $chunk;
    }
    return $data;
  }

  /**
   * An IMAP quoted string.
   */
  protected function quote(string $value): string {
    return '"' . addcslashes($value, "\"\\") . '"';
  }

}

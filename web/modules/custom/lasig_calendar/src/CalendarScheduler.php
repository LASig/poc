<?php

declare(strict_types=1);

namespace Drupal\lasig_calendar;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\State\StateInterface;
use Psr\Log\LoggerInterface;

/**
 * The calendar's scheduled work, run by cron or Drush.
 *
 * - The announcements mailbox, read every hour (a setting): each new email
 *   is screened; good ones are posted, spam is ignored, and uncertain ones
 *   are held for approval.
 * - The watched sites, visited once a week (a setting): upcoming events are
 *   added, and events whose pages changed are updated.
 */
class CalendarScheduler {

  const STATE = 'lasig_calendar.schedule';

  public function __construct(
    protected EmailIntake $intake,
    protected MailboxReader $mailbox,
    protected ConfigFactoryInterface $configFactory,
    protected StateInterface $state,
    protected TimeInterface $time,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Runs whatever is due. Called from cron.
   */
  public function cron(): void {
    $s = $this->configFactory->get('lasig_calendar.settings');
    $state = $this->state->get(self::STATE, []);
    $now = $this->time->getRequestTime();
    if ($this->mailbox->configured() && $now - (int) ($state['mailbox']['ran'] ?? 0) >= 60 * max(5, (int) ($s->get('mailbox_minutes') ?: 60))) {
      $this->runMailbox();
    }
    if (trim((string) $s->get('watch_urls')) !== '' && $now - (int) ($state['watch']['ran'] ?? 0) >= 86400 * max(1, (int) ($s->get('watch_days') ?: 7)) - 3600) {
      $this->runWatch();
    }
  }

  /**
   * Reads and processes new mailbox emails.
   *
   * @return array
   *   Counts: posted, held, ignored, duplicate, error; and 'lines', one per
   *   email.
   */
  public function runMailbox(): array {
    $s = $this->configFactory->get('lasig_calendar.settings');
    $state = $this->state->get(self::STATE, []);
    $box = $state['mailbox'] ?? [];
    $summary = ['posted' => 0, 'held' => 0, 'ignored' => 0, 'duplicate' => 0, 'error' => 0, 'lines' => []];
    try {
      $info = $this->mailbox->open();
      // A new UIDVALIDITY means the folder was rebuilt: start again by date.
      // Emails seen before are recognised by their Message-ID.
      $after = ($box['uidvalidity'] ?? NULL) === $info['uidvalidity'] ? (int) ($box['last_uid'] ?? 0) : 0;
      $since = date('j-M-Y', $this->time->getRequestTime() - 86400 * max(1, (int) ($s->get('mailbox_first_days') ?: 14)));
      $uids = array_slice($this->mailbox->newUids($after, $since), 0, max(1, (int) ($s->get('mailbox_batch') ?: 20)));
      foreach ($uids as $uid) {
        try {
          $message = MailMessage::parse($this->mailbox->fetch($uid));
          $result = $this->intake->process(MailMessage::forIntake($message), FALSE, NULL, 'mailbox', $message['message_id']);
          $bucket = match ($result['status']) {
            'created' => 'posted',
            'needs_review' => 'held',
            'not_legitimate' => 'ignored',
            'duplicate', 'unchanged' => 'duplicate',
            default => 'error',
          };
          $summary[$bucket]++;
          $summary['lines'][] = sprintf('%s: %s', $message['subject'] ?: "message $uid", $result['message']);
          if ($bucket !== 'error') {
            $this->mailbox->markSeen($uid);
          }
        }
        catch (\Throwable $e) {
          $summary['error']++;
          $summary['lines'][] = "Message $uid: " . $e->getMessage();
        }
        // Move on even after an error, so one bad email can't block the rest.
        $box = ['uidvalidity' => $info['uidvalidity'], 'last_uid' => $uid];
      }
      if (!$uids) {
        $box = ['uidvalidity' => $info['uidvalidity'], 'last_uid' => $after];
      }
    }
    catch (\Throwable $e) {
      $summary['error']++;
      $summary['lines'][] = $e->getMessage();
      $this->logger->error('Announcements mailbox: @message', ['@message' => $e->getMessage()]);
    }
    finally {
      $this->mailbox->close();
    }
    $box['ran'] = $this->time->getRequestTime();
    $box['summary'] = array_diff_key($summary, ['lines' => TRUE]);
    $state['mailbox'] = $box;
    $this->state->set(self::STATE, $state);
    $this->logger->info('Announcements mailbox: @posted posted, @held held for approval, @ignored ignored, @duplicate already seen, @error errors.', $this->placeholders($summary));
    return $summary;
  }

  /**
   * Visits each watched site for upcoming and changed events.
   *
   * @return array
   *   Counts: added, updated, unchanged, held, error; and 'lines'.
   */
  public function runWatch(): array {
    $urls = array_filter(array_map('trim', preg_split('/\R/', (string) $this->configFactory->get('lasig_calendar.settings')->get('watch_urls'))));
    $summary = ['added' => 0, 'updated' => 0, 'unchanged' => 0, 'held' => 0, 'error' => 0, 'lines' => []];
    foreach ($urls as $url) {
      if (!preg_match('#^https?://#i', $url)) {
        continue;
      }
      foreach ($this->intake->processUrl($url, FALSE, TRUE) as $result) {
        if ($result['status'] === 'created') {
          $updated = count(array_filter($result['items'], fn($i) => $i['updated']));
          $updated ? $summary['updated']++ : $summary['added']++;
        }
        elseif (in_array($result['status'], ['unchanged', 'duplicate'], TRUE)) {
          $summary['unchanged']++;
        }
        elseif ($result['status'] === 'error') {
          $summary['error']++;
        }
        else {
          $summary['held']++;
        }
        $summary['lines'][] = $result['message'];
      }
    }
    $state = $this->state->get(self::STATE, []);
    $state['watch'] = ['ran' => $this->time->getRequestTime(), 'summary' => array_diff_key($summary, ['lines' => TRUE])];
    $this->state->set(self::STATE, $state);
    $this->logger->info('Watched sites: @added added, @updated updated, @unchanged unchanged, @held not added, @error errors.', $this->placeholders($summary));
    return $summary;
  }

  /**
   * When each job last ran, and what it did.
   */
  public function lastRuns(): array {
    return $this->state->get(self::STATE, []);
  }

  /**
   * Log placeholders from counts.
   */
  protected function placeholders(array $summary): array {
    $out = [];
    foreach ($summary as $key => $value) {
      if (is_int($value)) {
        $out['@' . $key] = $value;
      }
    }
    return $out;
  }

}

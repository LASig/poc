<?php

declare(strict_types=1);

namespace Drupal\lasig_calendar\Form;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\lasig_calendar\CalendarScheduler;
use Drupal\lasig_calendar\EmailIntake;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Announcements held for approval: approve (post) or ignore each one.
 */
final class ReviewForm extends FormBase {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EmailIntake $intake,
    private readonly CalendarScheduler $scheduler,
    private readonly DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('lasig_calendar.intake'),
      $container->get('lasig_calendar.scheduler'),
      $container->get('date.formatter'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'lasig_calendar_review';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['status'] = $this->lastRuns();
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('type', 'calendar_intake')
      ->condition('field_intake_verdict', 'needs_review')
      ->sort('changed', 'DESC')
      ->range(0, 50)
      ->execute();
    $form['help'] = [
      '#markup' => '<p>' . $this->t('The screening could not decide about these announcements. <strong>Approve</strong> adds the event and its deadlines to the calendar and publishes the complete ones. <strong>Ignore</strong> marks it as not an event, so it is never processed again.') . '</p>',
    ];
    if (!$ids) {
      $form['empty'] = ['#markup' => '<p><em>' . $this->t('Nothing is waiting for approval.') . '</em></p>'];
      return $form;
    }
    $form['items'] = ['#tree' => TRUE];
    foreach ($storage->loadMultiple($ids) as $node) {
      $record = json_decode((string) $node->get('field_intake_record')->value, TRUE) ?: [];
      $origin = match ($record['origin'] ?? '') {
        'mailbox' => $this->t('Announcements mailbox'),
        'web' => $this->t('Web page'),
        default => $this->t('Pasted'),
      };
      $nid = $node->id();
      $form['items'][$nid] = [
        '#type' => 'details',
        '#title' => $node->label(),
        '#open' => TRUE,
      ];
      $form['items'][$nid]['about'] = [
        '#theme' => 'item_list',
        '#items' => array_filter([
          $this->t('From: @origin, @when', ['@origin' => $origin, '@when' => $this->dateFormatter->format($node->getChangedTime(), 'short')]),
          !$node->get('field_intake_url')->isEmpty() ? $node->get('field_intake_url')->uri : NULL,
          $this->t('Why it was held: @reason', ['@reason' => (string) $node->get('field_intake_reason')->value]),
        ]),
      ];
      $form['items'][$nid]['text'] = [
        '#type' => 'details',
        '#title' => $this->t('Show the announcement'),
        'body' => ['#markup' => '<pre style="white-space: pre-wrap; max-height: 24em; overflow: auto">' . htmlspecialchars(mb_substr((string) $node->get('field_intake_email')->value, 0, 6000)) . '</pre>'],
      ];
      $form['items'][$nid]['approve'] = [
        '#type' => 'submit',
        '#value' => $this->t('Approve'),
        '#name' => "approve_$nid",
        '#nid' => $nid,
        '#submit' => ['::approve'],
        '#button_type' => 'primary',
      ];
      $form['items'][$nid]['ignore'] = [
        '#type' => 'submit',
        '#value' => $this->t('Ignore'),
        '#name' => "ignore_$nid",
        '#nid' => $nid,
        '#submit' => ['::ignore'],
      ];
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {}

  /**
   * Adds a held announcement to the calendar.
   */
  public function approve(array &$form, FormStateInterface $form_state): void {
    $node = $this->entityTypeManager->getStorage('node')->load($form_state->getTriggeringElement()['#nid']);
    if (!$node) {
      return;
    }
    $source = NULL;
    if (!$node->get('field_intake_url')->isEmpty()) {
      $source = ['url' => $node->get('field_intake_url')->uri, 'title' => $node->label(), 'trusted' => FALSE];
    }
    $record = json_decode((string) $node->get('field_intake_record')->value, TRUE) ?: [];
    $result = $this->intake->process((string) $node->get('field_intake_email')->value, TRUE, $source, 'approved', (string) ($record['message_id'] ?? ''));
    $this->messenger()->addMessage($result['message'], $result['status'] === 'created' ? 'status' : 'warning');
  }

  /**
   * Marks a held announcement as not an event.
   */
  public function ignore(array &$form, FormStateInterface $form_state): void {
    $node = $this->entityTypeManager->getStorage('node')->load($form_state->getTriggeringElement()['#nid']);
    if ($node) {
      $node->set('field_intake_verdict', 'not_legitimate');
      $node->set('field_intake_reason', 'Ignored by ' . $this->currentUser()->getDisplayName() . '.');
      $node->save();
      $this->messenger()->addStatus($this->t('Ignored "@title".', ['@title' => $node->label()]));
    }
  }

  /**
   * When the mailbox and the watched sites were last checked.
   */
  private function lastRuns(): array {
    $runs = $this->scheduler->lastRuns();
    $items = [];
    if (!empty($runs['mailbox']['ran'])) {
      $c = $runs['mailbox']['summary'] ?? [];
      $items[] = $this->t('Mailbox last read @ago ago: @posted posted, @held held, @ignored ignored, @error errors.', ['@ago' => $this->dateFormatter->formatTimeDiffSince($runs['mailbox']['ran']), '@posted' => $c['posted'] ?? 0, '@held' => $c['held'] ?? 0, '@ignored' => $c['ignored'] ?? 0, '@error' => $c['error'] ?? 0]);
    }
    else {
      $items[] = $this->t('The mailbox has not been read yet. Set it up at <a href=":url">calendar settings</a>.', [':url' => Url::fromRoute('lasig_calendar.settings')->toString()]);
    }
    if (!empty($runs['watch']['ran'])) {
      $c = $runs['watch']['summary'] ?? [];
      $items[] = $this->t('Watched sites last checked @ago ago: @added added, @updated updated, @unchanged unchanged, @error errors.', ['@ago' => $this->dateFormatter->formatTimeDiffSince($runs['watch']['ran']), '@added' => $c['added'] ?? 0, '@updated' => $c['updated'] ?? 0, '@unchanged' => $c['unchanged'] ?? 0, '@error' => $c['error'] ?? 0]);
    }
    return ['#theme' => 'item_list', '#items' => $items];
  }

}

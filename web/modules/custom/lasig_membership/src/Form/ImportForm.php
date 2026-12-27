<?php

declare(strict_types=1);

namespace Drupal\lasig_membership\Form;

use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\lasig_membership\MemberListParser;
use Drupal\lasig_membership\MembershipManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Upload members: paste or upload a list, preview, then apply.
 */
final class ImportForm extends FormBase {

  /**
   * Rows per batch step.
   */
  const STEP = 20;

  public function __construct(
    private readonly MemberListParser $parser,
    private readonly MembershipManager $manager,
  ) {}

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
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'lasig_membership_import';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $plan = $form_state->get('plan');
    return $plan ? $this->buildPreview($form, $form_state, $plan) : $this->buildInput($form, $form_state);
  }

  /**
   * Step 1: the list and the options.
   */
  private function buildInput(array $form, FormStateInterface $form_state): array {
    $form['#attributes']['enctype'] = 'multipart/form-data';
    $form['help'] = [
      '#markup' => '<p>' . $this->t('Each member needs a first name, last name and email address. Copy the rows from a spreadsheet and paste them below, or upload a CSV file. A header row with column names such as <em>First name</em>, <em>Last name</em>, <em>Email</em> and <em>Expires</em> lets the columns come in any order; without one, the columns are read in that order. Nothing is changed until you confirm on the next page.') . '</p>',
    ];
    $form['list'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Paste the list'),
      '#rows' => 12,
      '#placeholder' => "First name,Last name,Email\nAda,Lovelace,ada@example.org",
      '#default_value' => $form_state->get('list') ?? '',
    ];
    $form['file'] = [
      '#type' => 'file',
      '#title' => $this->t('Or upload a CSV file'),
      '#description' => $this->t('Save the spreadsheet as CSV first. Up to @max rows at a time.', ['@max' => MemberListParser::MAX_ROWS]),
      '#attributes' => ['accept' => '.csv,.txt,text/csv,text/plain'],
    ];
    $form['expires'] = [
      '#type' => 'date',
      '#title' => $this->t('Membership expires'),
      '#required' => TRUE,
      '#default_value' => $form_state->get('expires') ?? $this->manager->defaultExpiry(),
      '#description' => $this->t('Members are current through the end of this day. The default is the end of this month, one year on.'),
    ];
    $form['use_file_dates'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Where a row has its own expiration date, use that instead'),
      '#default_value' => $form_state->get('use_file_dates') ?? TRUE,
    ];
    $form['allow_shorten'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Let an earlier date replace a later one already on an account'),
      '#description' => $this->t('Leave this off for renewals, so nobody loses time already paid for. Turn it on to correct dates.'),
      '#default_value' => $form_state->get('allow_shorten') ?? FALSE,
    ];
    $form['notify'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Email each new member a link to set their password'),
      '#description' => $this->t('Uses the "Welcome (new user created by administrator)" email at <a href=":url">Account settings</a>. Off: accounts are made quietly, and members use "Reset your password" with their email when they first sign in.', [':url' => Url::fromRoute('entity.user.admin_form')->toString()]),
      '#default_value' => $form_state->get('notify') ?? FALSE,
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['preview'] = [
      '#type' => 'submit',
      '#value' => $this->t('Check the list'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  /**
   * Step 2: what will happen, row by row.
   */
  private function buildPreview(array $form, FormStateInterface $form_state, array $plan): array {
    $counts = MembershipManager::counts($plan);
    $form['summary'] = [
      '#markup' => '<p>' . $this->t('<strong>@create new accounts</strong>, <strong>@renew renewals</strong> of existing accounts, @skip rows skipped.', ['@create' => $counts['create'], '@renew' => $counts['renew'], '@skip' => $counts['skip']]) . '</p>'
        . ($form_state->get('notify') && $counts['create'] ? '<p>' . $this->t('New members will be emailed a link to set their password.') . '</p>' : '<p>' . $this->t('No emails will be sent.') . '</p>'),
    ];
    if ($notes = $form_state->get('notes')) {
      $form['notes'] = ['#theme' => 'item_list', '#items' => $notes];
    }
    $labels = ['create' => $this->t('New account'), 'renew' => $this->t('Renew'), 'skip' => $this->t('Skip')];
    $rows = [];
    // Problems first, so they're seen.
    usort($plan, fn($a, $b) => [($a['action'] !== 'skip'), $a['line']] <=> [($b['action'] !== 'skip'), $b['line']]);
    foreach ($plan as $row) {
      $rows[] = [
        'class' => $row['action'] === 'skip' ? ['color-error'] : ($row['notes'] ? ['color-warning'] : []),
        'data' => [
          $row['line'],
          $labels[$row['action']],
          trim($row['first'] . ' ' . $row['last']),
          $row['email'],
          $row['action'] === 'skip' ? '' : $row['expires'],
          implode(' ', array_merge($row['errors'], $row['notes'])),
        ],
      ];
    }
    $form['table'] = [
      '#type' => 'table',
      '#header' => [$this->t('Line'), $this->t('Action'), $this->t('Name'), $this->t('Email'), $this->t('Expires'), $this->t('Notes')],
      '#rows' => $rows,
      '#sticky' => TRUE,
    ];
    $form['actions'] = ['#type' => 'actions'];
    $todo = $counts['create'] + $counts['renew'];
    $form['actions']['apply'] = [
      '#type' => 'submit',
      '#value' => $this->t('Create and renew @n accounts', ['@n' => $todo]),
      '#button_type' => 'primary',
      '#submit' => ['::apply'],
      '#access' => $todo > 0,
    ];
    $form['actions']['back'] = [
      '#type' => 'submit',
      '#value' => $this->t('Back to the list'),
      '#submit' => ['::back'],
      '#limit_validation_errors' => [],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if ($form_state->get('plan')) {
      return;
    }
    $text = trim((string) $form_state->getValue('list'));
    $files = $this->getRequest()->files->get('files', []);
    $upload = $files['file'] ?? NULL;
    if ($upload && $upload->isValid()) {
      if ($upload->getSize() > 2 * 1024 * 1024) {
        $form_state->setErrorByName('file', $this->t('The file is larger than 2 MB.'));
        return;
      }
      if ($text !== '') {
        $form_state->setErrorByName('list', $this->t('Paste a list or upload a file, not both.'));
        return;
      }
      $text = (string) file_get_contents($upload->getRealPath());
    }
    if (trim($text) === '') {
      $form_state->setErrorByName('list', $this->t('Paste a list or upload a CSV file.'));
      return;
    }
    $form_state->set('text', $text);
  }

  /**
   * {@inheritdoc}
   *
   * Step 1 submit: parse and plan, then show the preview.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $parsed = $this->parser->parse((string) $form_state->get('text'));
    foreach (['list', 'expires', 'use_file_dates', 'allow_shorten', 'notify'] as $key) {
      $form_state->set($key, $form_state->getValue($key));
    }
    $plan = $this->manager->plan($parsed['rows'], (string) $form_state->getValue('expires'), (bool) $form_state->getValue('use_file_dates'), (bool) $form_state->getValue('allow_shorten'));
    if (!$plan) {
      $this->messenger()->addError($this->t('No members were found in the list.'));
      return;
    }
    $form_state->set('plan', $plan);
    $form_state->set('notes', $parsed['notes']);
    $form_state->setRebuild();
  }

  /**
   * Back to step 1, keeping what was entered.
   */
  public function back(array &$form, FormStateInterface $form_state): void {
    $form_state->set('plan', NULL);
    $form_state->setRebuild();
  }

  /**
   * Step 2 submit: apply the plan in a batch.
   */
  public function apply(array &$form, FormStateInterface $form_state): void {
    $rows = array_values(array_filter($form_state->get('plan'), fn($r) => $r['action'] !== 'skip'));
    $batch = (new BatchBuilder())
      ->setTitle($this->t('Creating and renewing member accounts'))
      ->setFinishCallback([self::class, 'finished']);
    foreach (array_chunk($rows, self::STEP) as $chunk) {
      $batch->addOperation([self::class, 'step'], [$chunk, (bool) $form_state->get('notify')]);
    }
    batch_set($batch->toArray());
    $form_state->setRedirect('lasig_membership.list');
  }

  /**
   * Batch step: applies some rows.
   */
  public static function step(array $rows, bool $notify, array &$context): void {
    $manager = \Drupal::service('lasig_membership.manager');
    $context['results'] += ['created' => 0, 'renewed' => 0, 'skipped' => 0, 'failed' => []];
    foreach ($rows as $row) {
      try {
        $context['results'][$manager->apply($row, $notify)]++;
      }
      catch (\Exception $e) {
        $context['results']['failed'][] = $row['email'] . ': ' . $e->getMessage();
        \Drupal::logger('lasig_membership')->error('Could not save @mail: @message', ['@mail' => $row['email'], '@message' => $e->getMessage()]);
      }
    }
  }

  /**
   * Batch finished: reports the totals.
   */
  public static function finished(bool $success, array $results): void {
    $messenger = \Drupal::messenger();
    $results += ['created' => 0, 'renewed' => 0, 'failed' => []];
    $messenger->addStatus(t('@created new member accounts, @renewed renewed.', ['@created' => $results['created'], '@renewed' => $results['renewed']]));
    foreach ($results['failed'] as $line) {
      $messenger->addError(t('Not saved: @line', ['@line' => $line]));
    }
    if (!$success) {
      $messenger->addError(t('The upload stopped before the end. Upload the same list again: members already done are simply renewed to the same date.'));
    }
  }

}

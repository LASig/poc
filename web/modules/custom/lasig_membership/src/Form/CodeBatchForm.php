<?php

declare(strict_types=1);

namespace Drupal\lasig_membership\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\lasig_membership\DiscountCodes;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Makes a batch of single-use codes, or one shared code.
 */
final class CodeBatchForm extends FormBase {

  public function __construct(
    private readonly DiscountCodes $codes,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('lasig_membership.codes'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'lasig_membership_code_batch';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('What the codes are for'),
      '#description' => $this->t('For your own records, for example "Speakers 2027" or "SIGGRAPH 2027 booth".'),
      '#required' => TRUE,
      '#maxlength' => 128,
    ];
    $form['kind'] = [
      '#type' => 'radios',
      '#title' => $this->t('Kind'),
      '#options' => [
        'single' => $this->t('Single-use codes: a different code for each person, each usable once'),
        'shared' => $this->t('One shared code for a general promotion: anyone can use it, once per email address'),
      ],
      '#default_value' => 'single',
      '#required' => TRUE,
    ];
    $single = ['visible' => [':input[name="kind"]' => ['value' => 'single']]];
    $shared = ['visible' => [':input[name="kind"]' => ['value' => 'shared']]];
    $form['emails'] = [
      '#type' => 'textarea',
      '#title' => $this->t('For these people (optional)'),
      '#description' => $this->t('One email address per line. Each person gets their own code, which works only with their address. Leave empty to make a number of codes to hand out instead.'),
      '#rows' => 5,
      '#states' => $single,
    ];
    $form['count'] = [
      '#type' => 'number',
      '#title' => $this->t('Or, how many codes to hand out'),
      '#min' => 1,
      '#max' => DiscountCodes::MAX_BATCH,
      '#default_value' => 10,
      '#states' => ['visible' => [':input[name="kind"]' => ['value' => 'single'], ':input[name="emails"]' => ['value' => '']]],
    ];
    $form['prefix'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Start each code with (optional)'),
      '#description' => $this->t('Letters or digits, for example "SPK". The rest is random.'),
      '#maxlength' => 8,
      '#size' => 10,
      '#states' => $single,
    ];
    $form['code'] = [
      '#type' => 'textfield',
      '#title' => $this->t('The code'),
      '#description' => $this->t('Letters and digits, for example SIGGRAPH2027. Spaces, dashes and letter case are ignored when people type it.'),
      '#maxlength' => 32,
      '#states' => $shared + ['required' => [':input[name="kind"]' => ['value' => 'shared']]],
    ];
    $form['max_uses'] = [
      '#type' => 'number',
      '#title' => $this->t('Stop after this many uses (optional)'),
      '#min' => 1,
      '#states' => $shared,
    ];
    $form['discount_type'] = [
      '#type' => 'radios',
      '#title' => $this->t('Gives'),
      '#options' => [
        'free' => $this->t('A free membership'),
        'percent' => $this->t('A percentage off'),
        'amount' => $this->t('An amount off'),
      ],
      '#default_value' => 'free',
      '#required' => TRUE,
    ];
    $form['discount_value'] = [
      '#type' => 'number',
      '#title' => $this->t('How much off'),
      '#description' => $this->t('A percentage (25 for 25% off) or dollars (10 for $10 off).'),
      '#min' => 0.01,
      '#step' => 0.01,
      '#states' => ['invisible' => [':input[name="discount_type"]' => ['value' => 'free']]],
    ];
    $max = (int) ($this->config('lasig_membership.settings')->get('max_code_days') ?: 31);
    $form['starts'] = [
      '#type' => 'date',
      '#title' => $this->t('First day it can be used'),
      '#required' => TRUE,
    ];
    $form['ends'] = [
      '#type' => 'date',
      '#title' => $this->t('Last day it can be used'),
      '#required' => TRUE,
      '#description' => $this->t('Codes work for at most @max days, including both days.', ['@max' => $max]),
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = ['#type' => 'submit', '#value' => $this->t('Make the codes'), '#button_type' => 'primary'];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $v = $form_state->getValues();
    if ($v['kind'] === 'shared') {
      $code = DiscountCodes::normalize((string) $v['code']);
      if (strlen($code) < 4) {
        $form_state->setErrorByName('code', $this->t('A shared code needs at least four letters or digits.'));
      }
      elseif ($this->codes->exists($code)) {
        $form_state->setErrorByName('code', $this->t('That code already exists.'));
      }
    }
    else {
      $emails = DiscountCodes::emails((string) $v['emails']);
      if ($emails['invalid']) {
        $form_state->setErrorByName('emails', $this->t('These are not email addresses: @list', ['@list' => implode(', ', $emails['invalid'])]));
      }
      elseif (count($emails['valid']) > DiscountCodes::MAX_BATCH) {
        $form_state->setErrorByName('emails', $this->t('At most @max people at a time.', ['@max' => DiscountCodes::MAX_BATCH]));
      }
    }
    if ($v['prefix'] !== '' && DiscountCodes::normalize((string) $v['prefix']) !== strtoupper((string) $v['prefix'])) {
      $form_state->setErrorByName('prefix', $this->t('Use only letters and digits.'));
    }
    $max = (int) ($this->config('lasig_membership.settings')->get('max_code_days') ?: 31);
    if ($problem = DiscountCodes::periodProblem((string) $v['starts'], (string) $v['ends'], $max)) {
      $form_state->setErrorByName('ends', $problem);
    }
    if ($v['discount_type'] !== 'free') {
      $value = (float) $v['discount_value'];
      if ($value <= 0) {
        $form_state->setErrorByName('discount_value', $this->t('Enter how much off.'));
      }
      elseif ($v['discount_type'] === 'percent' && $value >= 100) {
        $form_state->setErrorByName('discount_value', $this->t('For 100% off, choose "A free membership".'));
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $id = $this->codes->create($form_state->getValues());
    $this->messenger()->addStatus($this->t('Codes made.'));
    $form_state->setRedirect('lasig_membership.codes_batch', ['batch' => $id]);
  }

}

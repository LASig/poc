<?php

declare(strict_types=1);

namespace Drupal\lasig_calendar\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\lasig_calendar\EmailIntake;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Paste an announcement email to add it to the calendar.
 */
final class IntakeForm extends FormBase {

  public function __construct(
    private readonly EmailIntake $intake,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('lasig_calendar.intake'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'lasig_calendar_intake';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['help'] = [
      '#markup' => '<p>' . $this->t('Paste an event announcement email, including its Subject line if you can. It is checked for legitimacy, then the event and each of its deadlines are added to the calendar. Items with every required detail are published; the rest are saved unpublished with what is missing listed.') . '</p>',
    ];
    $form['email'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Email'),
      '#rows' => 20,
      '#required' => TRUE,
    ];
    $form['force'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Process again'),
      '#description' => $this->t('Process this email even if it was seen before or judged not legitimate, skipping the legitimacy check.'),
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Check and add to calendar'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $result = $this->intake->process((string) $form_state->getValue('email'), (bool) $form_state->getValue('force'));

    $type = match ($result['status']) {
      'created' => 'status',
      'error' => 'error',
      default => 'warning',
    };
    $this->messenger()->addMessage($result['message'], $type);

    foreach ($result['items'] as $item) {
      $node = $item['node'];
      $state = $item['existing'] ? $this->t('already on the calendar')
        : ($node->isPublished() ? $this->t('published') : $this->t('unpublished; missing: @m', ['@m' => implode(', ', $item['missing'])]));
      $this->messenger()->addMessage($this->t('<a href=":url">@title</a> (@state)', [
        ':url' => $node->toUrl()->toString(),
        '@title' => $node->label(),
        '@state' => $state,
      ]), $node->isPublished() || $item['existing'] ? 'status' : 'warning');
    }
    if ($result['intake']) {
      $this->messenger()->addMessage($this->t('<a href=":url">See the record of this email</a>.', [
        ':url' => $result['intake']->toUrl()->toString(),
      ]));
    }
  }

}

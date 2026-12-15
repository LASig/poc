<?php

declare(strict_types=1);

namespace Drupal\lasig_event;

use Drupal\Core\Form\FormStateInterface;
use Drupal\node\NodeInterface;

/**
 * Changes to the event add and edit forms.
 *
 * - The flyer text and description are not editable. They show as a preview
 *   with a button to write them now; otherwise they are written on save.
 * - A button refills the agenda from the start time.
 */
final class EventForm {

  /**
   * Form state key for texts generated with the button but not yet saved.
   */
  private const GENERATED = 'lasig_event_generated';

  /**
   * Alters the event node form.
   */
  public static function alter(array &$form, FormStateInterface $form_state, NodeInterface $node): void {
    $generated = $form_state->get(self::GENERATED);
    $flyer = $generated
      ? EventTextGenerator::flyerToHtml($generated['flyer'])
      : (string) $node->get('field_flyer_description')->value;
    $description = $generated
      ? EventTextGenerator::paragraphsToHtml($generated['description'])
      : (string) $node->get('field_event_description')->value;
    $none = '<em>' . t('Not written yet. It is written when you save, or press the button below.') . '</em>';
    $thin = $form_state->get('lasig_event_thin') ?? (
      $node->isNew() ? [] : \Drupal::service('lasig_event.generator')->thinInputWarnings(\Drupal::service('lasig_event.generator')->inputs($node))
    );

    $form['lasig_generated'] = [
      '#type' => 'details',
      '#title' => t('Flyer text and description (written for you)'),
      '#open' => TRUE,
      '#weight' => 4,
      '#prefix' => '<div id="lasig-event-generated">',
      '#suffix' => '</div>',
      'help' => [
        '#markup' => '<p>' . t('These are written from the title, your notes and the presenters, so every event reads the same way. To change them, change those and save, or press the button.') . '</p>',
      ],
      'thin' => [
        '#theme' => 'item_list',
        '#title' => t('More detail needed'),
        '#items' => $thin,
        '#access' => $thin !== [],
        '#attributes' => ['class' => ['messages', 'messages--warning']],
      ],
      'flyer' => [
        '#type' => 'item',
        '#title' => t('Flyer text'),
        '#markup' => $flyer !== '' ? $flyer : $none,
      ],
      'description' => [
        '#type' => 'item',
        '#title' => t('Event description'),
        '#markup' => $description !== '' ? $description : $none,
      ],
      'generate' => [
        '#type' => 'submit',
        '#value' => $flyer !== '' ? t('Write the text again') : t('Generate text now'),
        '#name' => 'lasig_event_generate',
        '#submit' => [[self::class, 'generateSubmit']],
        '#ajax' => [
          'callback' => [self::class, 'generatedAjax'],
          'wrapper' => 'lasig-event-generated',
          'progress' => ['type' => 'throbber', 'message' => t('Writing…')],
        ],
      ],
    ];

    if (isset($form['field_event_schedule'])) {
      $form['field_event_schedule']['#prefix'] = '<div id="lasig-event-agenda">';
      $form['field_event_schedule']['#suffix'] = '</div>';
      $form['field_event_schedule']['lasig_fill'] = [
        '#type' => 'submit',
        '#value' => t('Fill agenda from start time'),
        '#name' => 'lasig_event_fill_agenda',
        '#submit' => [[self::class, 'fillAgendaSubmit']],
        '#limit_validation_errors' => [['field_event_start']],
        '#ajax' => [
          'callback' => [self::class, 'agendaAjax'],
          'wrapper' => 'lasig-event-agenda',
        ],
        '#weight' => 100,
      ];
    }

    // Show and read the start time in the event time zone (Pacific by
    // default), not the logged-in user's own time zone, so the form, the
    // page and the agenda always agree.
    if (isset($form['field_event_start']['widget'][0]['value'])) {
      $timezone = \Drupal::service('lasig_event.agenda')->timezone()->getName();
      $form['field_event_start']['widget'][0]['value']['#date_timezone'] = $timezone;
    }

    $form['#entity_builders'][] = [self::class, 'entityBuilder'];
  }

  /**
   * Submit handler: writes the texts now, without saving the event.
   */
  public static function generateSubmit(array &$form, FormStateInterface $form_state): void {
    /** @var \Drupal\node\NodeInterface $node */
    $node = $form_state->getFormObject()->buildEntity($form, $form_state);
    $generator = \Drupal::service('lasig_event.generator');
    $form_state->set('lasig_event_thin', $generator->thinInputWarnings($generator->inputs($node)));
    try {
      $form_state->set(self::GENERATED, \Drupal::service('lasig_event.generator')->generate($node));
    }
    catch (\Throwable $e) {
      \Drupal::messenger()->addError(t('The text could not be written: @message', ['@message' => $e->getMessage()]));
    }
    $form_state->setRebuild(TRUE);
  }

  /**
   * Submit handler: refills the agenda field from the start time.
   */
  public static function fillAgendaSubmit(array &$form, FormStateInterface $form_state): void {
    $start = $form_state->getValue(['field_event_start', 0, 'value']);
    $stored = NULL;
    if ($start instanceof \DateTimeInterface) {
      $stored = (new \DateTimeImmutable('@' . $start->getTimestamp()))->format('Y-m-d\TH:i:s');
    }
    elseif (is_object($start) && method_exists($start, 'getPhpDateTime')) {
      $stored = (new \DateTimeImmutable('@' . $start->getPhpDateTime()->getTimestamp()))->format('Y-m-d\TH:i:s');
    }

    if ($stored === NULL) {
      \Drupal::messenger()->addWarning(t('Set the date and start time first.'));
    }
    else {
      $input = $form_state->getUserInput();
      $input['field_event_schedule'][0]['value'] = \Drupal::service('lasig_event.agenda')->build($stored);
      $form_state->setUserInput($input);
    }
    $form_state->setRebuild(TRUE);
  }

  /**
   * Entity builder: puts texts written with the button onto the event.
   *
   * On save, the processor then sees that the inputs have not changed since
   * and keeps these texts instead of writing new ones.
   */
  public static function entityBuilder(string $entity_type, NodeInterface $node, array &$form, FormStateInterface $form_state): void {
    if ($generated = $form_state->get(self::GENERATED)) {
      \Drupal::service('lasig_event.processor')->apply($node, $generated);
    }
  }

  /**
   * AJAX callback for the generate button.
   */
  public static function generatedAjax(array &$form, FormStateInterface $form_state): array {
    return $form['lasig_generated'];
  }

  /**
   * AJAX callback for the agenda button.
   */
  public static function agendaAjax(array &$form, FormStateInterface $form_state): array {
    return $form['field_event_schedule'];
  }

}

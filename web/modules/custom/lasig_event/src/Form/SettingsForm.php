<?php

declare(strict_types=1);

namespace Drupal\lasig_event\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Style guides, example events and agenda template.
 *
 * Changing a style guide makes every event's text out of date; existing
 * events are rewritten the next time they are saved, or all at once with
 * `drush lasig-event:regenerate all`.
 */
final class SettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'lasig_event_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['lasig_event.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['intro'] = [
      '#markup' => '<p>' . $this->t('The AI provider and model are set at <a href=":url">AI settings</a> (the default for "Chat"). Changing anything below makes existing events out of date: each is rewritten the next time it is saved, or run <code>drush lasig-event:regenerate all</code>.', [
        ':url' => '/admin/config/ai/settings',
      ]) . '</p>',
    ];
    $form['timezone'] = [
      '#type' => 'select',
      '#title' => $this->t('Time zone events happen in'),
      '#description' => $this->t('Used for the agenda and to show the event time, whatever time zone the viewer has.'),
      '#options' => array_combine(\DateTimeZone::listIdentifiers(), \DateTimeZone::listIdentifiers()),
      '#config_target' => 'lasig_event.settings:timezone',
    ];
    $form['rules'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Rules for both texts'),
      '#rows' => 6,
      '#config_target' => 'lasig_event.settings:rules',
    ];
    $form['style_flyer'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Flyer text style guide'),
      '#rows' => 6,
      '#config_target' => 'lasig_event.settings:style_flyer',
    ];
    $form['style_description'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Event description style guide'),
      '#rows' => 8,
      '#config_target' => 'lasig_event.settings:style_description',
    ];
    $form['examples'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Example events'),
      '#description' => $this->t('Two or three past events written the way you want, each with its flyer text and description. The AI copies their style, not their facts. Leave empty to use the style guides alone.'),
      '#rows' => 12,
      '#config_target' => 'lasig_event.settings:examples',
    ];
    $form['agenda_template'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Agenda template'),
      '#description' => $this->t('One line per item: minutes after the start, a vertical bar, then the label. For example <code>10|Presentation</code>.'),
      '#rows' => 6,
      '#config_target' => 'lasig_event.settings:agenda_template',
    ];
    return parent::buildForm($form, $form_state);
  }

}

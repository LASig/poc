<?php

declare(strict_types=1);

namespace Drupal\lasig_calendar\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Models and instructions for screening and extracting emails.
 */
final class SettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'lasig_calendar_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['lasig_calendar.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['models'] = [
      '#type' => 'details',
      '#title' => $this->t('Models'),
      '#open' => TRUE,
      '#description' => $this->t('Leave a box empty to use the default chat provider and model set at <a href=":url">AI settings</a>. A small, cheap model suits screening; a more capable one suits extraction. Use the provider and model IDs shown on the AI settings page, for example provider <code>gemini</code> and model <code>models/gemini-3.5-flash-lite</code>.', [':url' => '/admin/config/ai/settings']),
    ];
    foreach (['screen' => $this->t('Screening'), 'extract' => $this->t('Extraction')] as $stage => $label) {
      $form['models']["{$stage}_provider"] = [
        '#type' => 'textfield',
        '#title' => $this->t('@stage provider', ['@stage' => $label]),
        '#config_target' => "lasig_calendar.settings:{$stage}_provider",
      ];
      $form['models']["{$stage}_model"] = [
        '#type' => 'textfield',
        '#title' => $this->t('@stage model', ['@stage' => $label]),
        '#config_target' => "lasig_calendar.settings:{$stage}_model",
      ];
    }
    $form['screen_guide'] = [
      '#type' => 'textarea',
      '#title' => $this->t('What counts as legitimate'),
      '#rows' => 14,
      '#config_target' => 'lasig_calendar.settings:screen_guide',
    ];
    $form['extract_guide'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Extraction rules'),
      '#rows' => 14,
      '#config_target' => 'lasig_calendar.settings:extract_guide',
    ];
    $form['trusted_hosts'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Pre-approved sites'),
      '#description' => $this->t('One site per line; subdomains are included (siggraph.org covers san-francisco.siggraph.org). Pages from these sites, and event pages reached from them, skip the legitimacy check and are published automatically when complete. Everything else waits for review.'),
      '#rows' => 5,
      '#config_target' => 'lasig_calendar.settings:trusted_hosts',
    ];
    $form['max_hops'] = [
      '#type' => 'number',
      '#title' => $this->t('Links to follow from a listing page'),
      '#description' => $this->t('How many links deep to go from a home page or listing to reach an event page.'),
      '#min' => 0,
      '#max' => 4,
      '#config_target' => 'lasig_calendar.settings:max_hops',
    ];
    $form['max_events'] = [
      '#type' => 'number',
      '#title' => $this->t('Most events from one web address'),
      '#min' => 1,
      '#max' => 20,
      '#config_target' => 'lasig_calendar.settings:max_events',
    ];
    $form['auto_publish'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Publish complete items from legitimate emails automatically'),
      '#description' => $this->t('Untick to keep every new item unpublished for review.'),
      '#config_target' => 'lasig_calendar.settings:auto_publish',
    ];
    return parent::buildForm($form, $form_state);
  }

}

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
    $form['mailbox'] = [
      '#type' => 'details',
      '#title' => $this->t('Announcements mailbox'),
      '#open' => TRUE,
      '#description' => $this->t('Every hour (with cron), new emails in this mailbox are screened. Good announcements are posted, spam and non-events are ignored, and uncertain ones are held on the <a href=":review">Held for approval</a> page. Emails are only marked read; nothing is moved or deleted. Test with <code>drush lasig-calendar:mailbox</code>.', [':review' => '/admin/content/calendar-review']),
    ];
    $form['mailbox']['mailbox_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Read the mailbox'),
      '#config_target' => 'lasig_calendar.settings:mailbox_enabled',
    ];
    $form['mailbox']['imap_user'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Mailbox (user name)'),
      '#config_target' => 'lasig_calendar.settings:imap_user',
    ];
    $form['mailbox']['imap_password_key'] = [
      '#type' => 'key_select',
      '#title' => $this->t('Key holding the mailbox password'),
      '#empty_option' => $this->t('- None -'),
      '#config_target' => 'lasig_calendar.settings:imap_password_key',
    ];
    $form['mailbox']['imap_host'] = [
      '#type' => 'textfield',
      '#title' => $this->t('IMAP server'),
      '#description' => $this->t('From the mail provider, for example mail.la-siggraph.org or imap.gmail.com.'),
      '#config_target' => 'lasig_calendar.settings:imap_host',
    ];
    $form['mailbox']['imap_port'] = [
      '#type' => 'number',
      '#title' => $this->t('Port'),
      '#config_target' => 'lasig_calendar.settings:imap_port',
    ];
    $form['mailbox']['imap_encryption'] = [
      '#type' => 'select',
      '#title' => $this->t('Encryption'),
      '#options' => ['ssl' => $this->t('SSL/TLS (usually port 993)'), 'starttls' => $this->t('STARTTLS (usually port 143)')],
      '#config_target' => 'lasig_calendar.settings:imap_encryption',
    ];
    $form['mailbox']['imap_folder'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Folder'),
      '#config_target' => 'lasig_calendar.settings:imap_folder',
    ];
    $form['mailbox']['mailbox_minutes'] = [
      '#type' => 'number',
      '#title' => $this->t('Minutes between reads'),
      '#min' => 5,
      '#config_target' => 'lasig_calendar.settings:mailbox_minutes',
    ];
    $form['mailbox']['mailbox_publish'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Publish complete items from good emails automatically'),
      '#description' => $this->t('Untick to hold every mailbox item unpublished for review.'),
      '#config_target' => 'lasig_calendar.settings:mailbox_publish',
    ];

    $form['watch'] = [
      '#type' => 'details',
      '#title' => $this->t('Watched sites'),
      '#open' => TRUE,
      '#description' => $this->t('Visited once a week (with cron) for upcoming events: new events are added, and events whose pages changed are updated. Pages on the pre-approved sites above are published when complete; others are checked and held for review. Test with <code>drush lasig-calendar:watch</code>.'),
    ];
    $form['watch']['watch_urls'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Addresses to visit'),
      '#description' => $this->t('One per line: a chapter\'s events page or home page works best, for example https://sandiego.siggraph.org/events.'),
      '#rows' => 6,
      '#config_target' => 'lasig_calendar.settings:watch_urls',
    ];
    $form['watch']['watch_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Days between visits'),
      '#min' => 1,
      '#config_target' => 'lasig_calendar.settings:watch_days',
    ];
    return parent::buildForm($form, $form_state);
  }

}

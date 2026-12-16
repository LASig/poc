<?php

declare(strict_types=1);

namespace Drupal\lasig_registration\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Chapter accounts and defaults for registration pages.
 *
 * Secrets are not entered here: they live in Keys (Configuration » System »
 * Keys) whose values come from files outside the web root.
 */
final class SettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'lasig_registration_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['lasig_registration.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['intro'] = [
      '#markup' => '<p>' . $this->t('Secrets are never typed here. Put each in a file outside the web root, make a Key for it at <a href=":keys">Keys</a> with the File provider, and choose the Key below. After saving, run <code>drush lasig-registration:check</code> to test both accounts. See the module README for setting up each account.', [':keys' => '/admin/config/system/keys']) . '</p>',
    ];

    $form['zoom'] = ['#type' => 'details', '#title' => $this->t('Zoom'), '#open' => TRUE];
    $form['zoom']['zoom_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Make Zoom registration pages'),
      '#config_target' => 'lasig_registration.settings:zoom_enabled',
    ];
    $form['zoom']['zoom_kind'] = [
      '#type' => 'radios',
      '#title' => $this->t('Make a'),
      '#options' => [
        'webinar' => $this->t('Webinar (needs the Zoom Webinars add-on on the host)'),
        'meeting' => $this->t('Meeting with registration'),
      ],
      '#config_target' => 'lasig_registration.settings:zoom_kind',
    ];
    $form['zoom']['zoom_account_id'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Account ID'),
      '#description' => $this->t('From the Server-to-Server OAuth app\'s App Credentials page.'),
      '#config_target' => 'lasig_registration.settings:zoom_account_id',
    ];
    $form['zoom']['zoom_client_id'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Client ID'),
      '#config_target' => 'lasig_registration.settings:zoom_client_id',
    ];
    $form['zoom']['zoom_secret_key'] = [
      '#type' => 'key_select',
      '#title' => $this->t('Key holding the client secret'),
      '#empty_option' => $this->t('- None -'),
      '#config_target' => 'lasig_registration.settings:zoom_secret_key',
    ];
    $form['zoom']['zoom_user'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Host'),
      '#description' => $this->t('The Zoom user who hosts the webinars: their email address, or <code>me</code> for the user who made the app.'),
      '#config_target' => 'lasig_registration.settings:zoom_user',
    ];

    $form['eventbrite'] = ['#type' => 'details', '#title' => $this->t('Eventbrite'), '#open' => TRUE];
    $form['eventbrite']['eventbrite_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Make Eventbrite events'),
      '#config_target' => 'lasig_registration.settings:eventbrite_enabled',
    ];
    $form['eventbrite']['eventbrite_token_key'] = [
      '#type' => 'key_select',
      '#title' => $this->t('Key holding the private token'),
      '#empty_option' => $this->t('- None -'),
      '#config_target' => 'lasig_registration.settings:eventbrite_token_key',
    ];
    $form['eventbrite']['eventbrite_organization_id'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Organization ID'),
      '#description' => $this->t('Run <code>drush lasig-registration:check</code> to list the organizations the token can use.'),
      '#config_target' => 'lasig_registration.settings:eventbrite_organization_id',
    ];
    $form['eventbrite']['eventbrite_listed'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('List events in Eventbrite search once published'),
      '#config_target' => 'lasig_registration.settings:eventbrite_listed',
    ];
    $form['eventbrite']['eventbrite_ticket_name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Ticket name'),
      '#config_target' => 'lasig_registration.settings:eventbrite_ticket_name',
    ];
    $form['eventbrite']['default_capacity'] = [
      '#type' => 'number',
      '#min' => 1,
      '#title' => $this->t('Default ticket limit'),
      '#description' => $this->t('Used when an event has no ticket limit of its own.'),
      '#config_target' => 'lasig_registration.settings:default_capacity',
    ];
    $form['eventbrite']['eventbrite_currency'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Currency'),
      '#size' => 4,
      '#config_target' => 'lasig_registration.settings:eventbrite_currency',
    ];

    $form['update_on_save'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('When an event with pages is saved with changes, update its pages'),
      '#config_target' => 'lasig_registration.settings:update_on_save',
    ];
    return parent::buildForm($form, $form_state);
  }

}

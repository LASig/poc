<?php

declare(strict_types=1);

namespace Drupal\lasig_membership\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Membership length and expiry behaviour.
 */
final class SettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'lasig_membership_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['lasig_membership.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['default_months'] = [
      '#type' => 'number',
      '#min' => 1,
      '#max' => 60,
      '#title' => $this->t('Default membership length (months)'),
      '#description' => $this->t('The upload page suggests the end of the month this many months after the current one: 12 gives one year from the end of this month.'),
      '#config_target' => 'lasig_membership.settings:default_months',
    ];
    $form['remove_role_on_expiry'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Remove the Member role the day after a membership expires'),
      '#description' => $this->t('Checked once a day by cron. The account and its dates are kept; renewing gives the role back.'),
      '#config_target' => 'lasig_membership.settings:remove_role_on_expiry',
    ];
    $form['max_code_days'] = [
      '#type' => 'number',
      '#min' => 1,
      '#max' => 366,
      '#title' => $this->t('Longest period a discount code can work (days)'),
      '#config_target' => 'lasig_membership.settings:max_code_days',
    ];
    return parent::buildForm($form, $form_state);
  }

}

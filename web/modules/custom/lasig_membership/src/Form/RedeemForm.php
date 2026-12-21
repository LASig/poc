<?php

declare(strict_types=1);

namespace Drupal\lasig_membership\Form;

use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\lasig_membership\DiscountCodes;
use Drupal\lasig_membership\MembershipManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Where a free-membership code makes or renews a membership.
 *
 * Codes for a percentage or amount off are checked and explained, but can't
 * be used until online sign-up with payment exists.
 */
final class RedeemForm extends FormBase {

  /**
   * Failed attempts allowed per hour from one address, against guessing.
   */
  const FLOOD_LIMIT = 10;
  const FLOOD_EVENT = 'lasig_membership.redeem';

  public function __construct(
    private readonly DiscountCodes $codes,
    private readonly MembershipManager $members,
    private readonly FloodInterface $flood,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('lasig_membership.codes'),
      $container->get('lasig_membership.manager'),
      $container->get('flood'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'lasig_membership_redeem';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $user = $this->currentUser();
    $account = $user->isAuthenticated() ? \Drupal::entityTypeManager()->getStorage('user')->load($user->id()) : NULL;
    $form['help'] = [
      '#markup' => '<p>' . $this->t('Have a membership code? Enter it with your name and email address. A code for a free membership makes you a member right away, or adds a year if you already are one; we email new members a link to set their password.') . '</p>',
    ];
    $form['first'] = [
      '#type' => 'textfield',
      '#title' => $this->t('First name'),
      '#required' => TRUE,
      '#maxlength' => 100,
      '#default_value' => $account?->get('field_first_name')->value,
    ];
    $form['last'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Last name'),
      '#required' => TRUE,
      '#maxlength' => 100,
      '#default_value' => $account?->get('field_last_name')->value,
    ];
    $form['email'] = [
      '#type' => 'email',
      '#title' => $this->t('Email address'),
      '#required' => TRUE,
      '#default_value' => $account?->getEmail(),
      '#description' => $this->t('If the code was sent to you, use the address it was sent to.'),
    ];
    $form['code'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Code'),
      '#required' => TRUE,
      '#maxlength' => 64,
      '#size' => 20,
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = ['#type' => 'submit', '#value' => $this->t('Use the code'), '#button_type' => 'primary'];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if ($form_state->getErrors()) {
      return;
    }
    if (!$this->flood->isAllowed(self::FLOOD_EVENT, self::FLOOD_LIMIT, 3600)) {
      $form_state->setErrorByName('code', $this->t('Too many tries. Please wait an hour and try again.'));
      return;
    }
    $email = strtolower(trim((string) $form_state->getValue('email')));
    $check = $this->codes->check((string) $form_state->getValue('code'), $email);
    if (!$check['ok']) {
      $this->flood->register(self::FLOOD_EVENT, 3600);
      $form_state->setErrorByName('code', $check['message']);
      return;
    }
    if ($check['batch']['discount_type'] !== 'free') {
      $form_state->setErrorByName('code', $this->t('This code gives @what the membership fee. It can be used when online sign-up opens; please keep it until then.', ['@what' => mb_strtolower(DiscountCodes::describe($check['batch']))]));
      return;
    }
    $form_state->set('email', $email);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $email = (string) $form_state->get('email');
    $account = $this->members->findByEmail($email);
    $expires = $this->members->renewalExpiry($account);
    try {
      // Record the use first: if the code was just used up, nothing changes.
      $this->codes->redeem((string) $form_state->getValue('code'), $email, $account ? (int) $account->id() : 0, 'free membership through ' . $expires);
      $result = $this->members->apply([
        'action' => $account ? 'renew' : 'create',
        'first' => trim((string) $form_state->getValue('first')),
        'last' => trim((string) $form_state->getValue('last')),
        'email' => $email,
        'expires' => $expires,
      ], TRUE);
    }
    catch (\RuntimeException $e) {
      $this->messenger()->addError($e->getMessage());
      return;
    }
    catch (\Exception $e) {
      $this->logger('lasig_membership')->error('Code used by @mail but the membership was not saved: @message', ['@mail' => $email, '@message' => $e->getMessage()]);
      $this->messenger()->addError($this->t('Your code was accepted, but your membership could not be saved. Please contact the chapter and mention this code.'));
      return;
    }
    $date = (new \DateTimeImmutable($expires))->format('F j, Y');
    $this->messenger()->addStatus($result === 'created'
      ? $this->t('Welcome! Your membership runs through @date. Check your email for a link to set your password.', ['@date' => $date])
      : $this->t('Thank you! Your membership now runs through @date.', ['@date' => $date]));
    $form_state->setRedirect('<front>');
  }

}

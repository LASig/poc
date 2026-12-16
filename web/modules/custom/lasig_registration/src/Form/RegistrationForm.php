<?php

declare(strict_types=1);

namespace Drupal\lasig_registration\Form;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\lasig_registration\RegistrationManager;
use Drupal\lasig_registration\ServiceException;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The Registration tab on an event.
 */
final class RegistrationForm extends FormBase {

  public function __construct(
    private readonly RegistrationManager $manager,
    private readonly DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('lasig_registration.manager'),
      $container->get('date.formatter'),
    );
  }

  /**
   * Only events have the tab.
   */
  public static function access(NodeInterface $node): AccessResultInterface {
    return AccessResult::allowedIf($node->bundle() === 'event')->addCacheableDependency($node);
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'lasig_registration_node';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $node = NULL): array {
    $form_state->set('nid', $node->id());
    $preview = $this->manager->preview($node);
    $state = $this->manager->state($node);

    $form['intro'] = [
      '#markup' => '<p>' . $this->t('Makes the registration pages with the chapter accounts, from this event\'s title, start, agenda, flyer text, description and location. Edit those on the <a href=":edit">Edit</a> tab; once a page exists, saving the event updates it.', [':edit' => $node->toUrl('edit-form')->toString()]) . '</p>'
        . '<ul><li>' . $this->t('<strong>Zoom:</strong> registration opens as soon as the page is made, and people who register get the join link from Zoom.') . '</li>'
        . '<li>' . $this->t('<strong>Eventbrite:</strong> the event is made as a draft with free tickets. Check it and publish it on Eventbrite; the event page links to it once it is live.') . '</li></ul>',
    ];

    if ($preview['problems']['errors']) {
      $form['errors'] = [
        '#theme' => 'item_list',
        '#title' => $this->t('Fix these first'),
        '#items' => $preview['problems']['errors'],
        '#wrapper_attributes' => ['class' => ['messages', 'messages--error']],
      ];
    }
    if ($preview['problems']['warnings']) {
      $form['warnings'] = [
        '#theme' => 'item_list',
        '#title' => $this->t('Worth checking'),
        '#items' => $preview['problems']['warnings'],
        '#wrapper_attributes' => ['class' => ['messages', 'messages--warning']],
      ];
    }

    foreach (RegistrationManager::SERVICES as $service => $label) {
      $form[$service] = $this->servicePanel($service, $label, $node, $state[$service] ?? NULL, (bool) $preview['problems']['errors']);
    }

    if ($state) {
      $form['refresh'] = [
        '#type' => 'submit',
        '#value' => $this->t('Check status on Zoom and Eventbrite'),
        '#name' => 'refresh',
        '#submit' => ['::refresh'],
      ];
    }

    if ($preview['zoom']) {
      $form['preview'] = [
        '#type' => 'details',
        '#title' => $this->t('What will be sent'),
        '#open' => FALSE,
      ];
      $zoom = $preview['zoom'];
      $form['preview']['zoom'] = [
        '#type' => 'item',
        '#title' => $this->t('Zoom'),
        '#markup' => '<p><strong>' . htmlspecialchars($zoom['topic']) . '</strong><br>'
          . htmlspecialchars($zoom['start_time'] . ' UTC, ' . $zoom['duration'] . ' minutes') . '</p>'
          . '<pre style="white-space: pre-wrap">' . htmlspecialchars($zoom['agenda']) . '</pre>',
      ];
      $eb = $preview['eventbrite'];
      $venue = $eb['venue']['venue'] ?? NULL;
      $form['preview']['eventbrite'] = [
        '#type' => 'item',
        '#title' => $this->t('Eventbrite'),
        '#markup' => '<p><strong>' . $eb['event']['event']['name']['html'] . '</strong><br>'
          . htmlspecialchars($eb['event']['event']['summary']) . '<br>'
          . htmlspecialchars(($venue ? $venue['name'] . ', ' . $venue['address']['city'] : 'Online') . ' · ' . $eb['ticket']['ticket_class']['quantity_total'] . ' free tickets') . '</p>'
          // Built by PayloadBuilder::eventbriteDescription() from filtered text.
          . '<div class="lasig-registration-description">' . $eb['description'] . '</div>',
      ];
    }

    $form['#cache']['max-age'] = 0;
    return $form;
  }

  /**
   * One service's status and buttons.
   */
  private function servicePanel(string $service, string $label, NodeInterface $node, ?array $state, bool $blocked): array {
    $panel = ['#type' => 'fieldset', '#title' => $label];
    if (!$this->manager->configured($service)) {
      $panel['status'] = ['#markup' => '<p>' . $this->t('Not set up yet. An administrator enters the chapter account at <a href=":url">Zoom and Eventbrite registration</a>.', [':url' => Url::fromRoute('lasig_registration.settings')->toString()]) . '</p>'];
      return $panel;
    }
    $what = $service === 'zoom' ? $this->t('Zoom @kind', ['@kind' => $state['kind'] ?? $this->config('lasig_registration.settings')->get('zoom_kind')]) : $this->t('Eventbrite event');
    if ($state) {
      $link = $service === 'zoom' ? ($state['registration_url'] ?? '') : ($state['url'] ?? '');
      $lines = [];
      $lines[] = $this->t('@what @id', ['@what' => $what, '@id' => $state['id']]);
      if ($link !== '') {
        $lines[] = $this->t('<a href=":url">@url</a>', [':url' => $link, '@url' => $link]);
      }
      if (!empty($state['status'])) {
        $lines[] = $this->t('Status on @service: @status', ['@service' => $label, '@status' => $state['status']]);
      }
      if (!empty($state['missing'])) {
        $lines[] = $this->t('@service no longer has this page.', ['@service' => $label]);
      }
      $lines[] = $this->t('Last sent @ago ago.', ['@ago' => $this->dateFormatter->formatTimeDiffSince((int) ($state['synced'] ?? 0))]);
      $lines[] = $this->manager->outOfDate($node, $service)
        ? $this->t('<strong>Out of date:</strong> the event has changed since.')
        : $this->t('Up to date.');
      $panel['status'] = ['#theme' => 'item_list', '#items' => $lines];
    }
    else {
      $panel['status'] = ['#markup' => '<p>' . $this->t('No page yet.') . '</p>'];
    }
    $panel['push_' . $service] = [
      '#type' => 'submit',
      '#value' => $state ? $this->t('Update the @what', ['@what' => $what]) : $this->t('Create the @what', ['@what' => $what]),
      '#name' => 'push_' . $service,
      '#submit' => ['::push'],
      '#service' => $service,
      '#disabled' => $blocked,
      '#button_type' => $state ? 'default' : 'primary',
    ];
    if ($state) {
      $panel['forget_' . $service] = [
        '#type' => 'submit',
        '#value' => $this->t('Unlink'),
        '#name' => 'forget_' . $service,
        '#submit' => ['::forget'],
        '#service' => $service,
        '#suffix' => '<div class="description">' . $this->t('Forgets this page here so a new one can be made. The page itself stays on @service; delete it there if it is not wanted.', ['@service' => $label]) . '</div>',
      ];
    }
    return $panel;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {}

  /**
   * Creates or updates one page.
   */
  public function push(array &$form, FormStateInterface $form_state): void {
    $service = $form_state->getTriggeringElement()['#service'];
    try {
      $this->messenger()->addStatus($this->manager->push($this->node($form_state), $service));
    }
    catch (ServiceException $e) {
      $this->messenger()->addError($e->getMessage());
    }
  }

  /**
   * Re-reads both pages' status.
   */
  public function refresh(array &$form, FormStateInterface $form_state): void {
    foreach ($this->manager->refresh($this->node($form_state)) as $line) {
      $this->messenger()->addStatus($line);
    }
  }

  /**
   * Unlinks one page.
   */
  public function forget(array &$form, FormStateInterface $form_state): void {
    $service = $form_state->getTriggeringElement()['#service'];
    $this->manager->forget($this->node($form_state), $service);
    $this->messenger()->addStatus($this->t('Unlinked. The page is still on @service.', ['@service' => RegistrationManager::SERVICES[$service]]));
  }

  /**
   * The event, freshly loaded.
   */
  private function node(FormStateInterface $form_state): NodeInterface {
    return \Drupal::entityTypeManager()->getStorage('node')->load($form_state->get('nid'));
  }

}

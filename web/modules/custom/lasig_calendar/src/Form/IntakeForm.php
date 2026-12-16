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
    $settings = $this->config('lasig_calendar.settings');
    $trusted = array_filter(array_map('trim', preg_split('/\R/', (string) $settings->get('trusted_hosts'))));
    $hops = (int) ($settings->get('max_hops') ?? 2);
    $events = (int) ($settings->get('max_events') ?? 5);

    $form['help'] = [
      '#markup' => '<p>' . $this->t('Give a web address or paste an announcement email. The event and each of its deadlines are added to the calendar as separate items, and updated if an earlier announcement already added them.') . '</p>',
    ];
    $form['rules'] = [
      '#type' => 'details',
      '#title' => $this->t('What happens, and what is published'),
      '#open' => TRUE,
      'sources' => [
        '#theme' => 'item_list',
        '#title' => $this->t('By source'),
        '#items' => [
          $this->t('<strong>Pre-approved sites</strong> (@sites, including their subdomains): no legitimacy check. Complete items are <strong>published automatically</strong>; so are events reached by following links from these sites.', [
            '@sites' => $trusted ? implode(', ', $trusted) : $this->t('none set'),
          ]),
          $this->t('<strong>Pasted emails</strong>: assumed good, so no legitimacy check. Items are <strong>never published automatically</strong>; review them and publish. If the email leaves details out but links to the event\'s site, that page is read to fill them in.'),
          $this->t('<strong>Other web addresses</strong>: checked for legitimacy first. Not legitimate: nothing is added and the address is flagged. Legitimate: items are saved but <strong>not published</strong> until reviewed.'),
        ],
      ],
      'items' => [
        '#theme' => 'item_list',
        '#title' => $this->t('Calendar items'),
        '#items' => [
          $this->t('Every item needs a title, date, description, location and more-information link to be published. Items missing any of these stay unpublished, with what is missing listed on the item.'),
          $this->t('A date given without a time becomes an all-day item.'),
          $this->t('Times are shown in Pacific time; the time zone the announcement used is kept on the item.'),
          $this->t('Changed dates: when an announcement updates an event or a deadline already on the calendar, that item is changed (the old version stays in its revisions) instead of a second one being added.'),
          $this->t('Past items stay on the calendar; the calendar opens on the current month.'),
        ],
      ],
      'limits' => [
        '#theme' => 'item_list',
        '#title' => $this->t('Restrictions'),
        '#items' => [
          $this->t('Give either a web address or an email, not both.'),
          $this->t('Web addresses must be public <code>http</code> or <code>https</code> pages. Addresses on this server or a private network are refused.'),
          $this->t('From a home page or listing, links are followed up to @hops deep, and at most @events events are taken from one address.', ['@hops' => $hops, '@events' => $events]),
          $this->t('Each page is read for at most 15 seconds and 2 MB, with up to 5 redirects. Pages that build their content with JavaScript, pages behind a login, and PDFs may not be readable.'),
          $this->t('An email or page already processed is not processed again. Tick "Process again" to override, for example after a wrong "not legitimate" verdict; this also skips the legitimacy check.'),
          $this->t('Each address or email can take several AI requests (reading a listing, then two per event), so allow a few seconds.'),
        ],
      ],
    ];
    $form['url'] = [
      '#type' => 'url',
      '#title' => $this->t('Web page address'),
      '#description' => $this->t("The event's page, or a page that links to it, such as a chapter's home page or an events listing. Links are followed to reach the event's own page."),
      '#maxlength' => 2048,
    ];
    $form['email'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Or paste an email'),
      '#rows' => 18,
    ];
    $form['force'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Process again'),
      '#description' => $this->t('Process even if it was seen before or judged not legitimate, skipping the legitimacy check.'),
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
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $url = trim((string) $form_state->getValue('url'));
    $email = trim((string) $form_state->getValue('email'));
    if (($url === '') === ($email === '')) {
      $form_state->setErrorByName('url', $this->t('Give either a web page address or an email, not both.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $force = (bool) $form_state->getValue('force');
    $url = trim((string) $form_state->getValue('url'));
    $results = $url !== ''
      ? $this->intake->processUrl($url, $force)
      : [$this->intake->process((string) $form_state->getValue('email'), $force)];
    foreach ($results as $result) {
      $this->report($result);
    }
  }

  /**
   * Shows the outcome for one email or web page.
   */
  private function report(array $result): void {

    $type = match ($result['status']) {
      'created' => 'status',
      'error' => 'error',
      default => 'warning',
    };
    $this->messenger()->addMessage($result['message'], $type);

    foreach ($result['items'] as $item) {
      $node = $item['node'];
      $parts = [];
      if ($item['updated']) {
        $parts[] = $item['changes']
          ? $this->t('updated: @c changed', ['@c' => implode(', ', $item['changes'])])
          : $this->t('updated, no date change');
      }
      $parts[] = $node->isPublished() ? $this->t('published') : $this->t('not published');
      if ($item['missing']) {
        $parts[] = $this->t('missing: @m', ['@m' => implode(', ', $item['missing'])]);
      }
      $state = implode('; ', array_map('strval', $parts));
      $this->messenger()->addMessage($this->t('<a href=":url">@title</a> (@state)', [
        ':url' => $node->toUrl()->toString(),
        '@title' => $node->label(),
        '@state' => $state,
      ]), $node->isPublished() ? 'status' : 'warning');
    }
    if ($result['intake']) {
      $this->messenger()->addMessage($this->t('<a href=":url">See the record of this announcement</a>.', [
        ':url' => $result['intake']->toUrl()->toString(),
      ]));
    }
  }

}

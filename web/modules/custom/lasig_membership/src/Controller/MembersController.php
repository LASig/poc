<?php

declare(strict_types=1);

namespace Drupal\lasig_membership\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\lasig_membership\MembershipManager;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * The members list: everyone with a membership date, soonest to end first.
 */
final class MembersController extends ControllerBase {

  public function __construct(
    private readonly MembershipManager $manager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('lasig_membership.manager'));
  }

  /**
   * Lists members, filtered by status.
   */
  public function list(Request $request): array {
    $filter = (string) $request->query->get('status', 'all');
    $labels = [
      'all' => $this->t('All'),
      'current' => $this->t('Current'),
      'ending' => $this->t('Ending within 30 days'),
      'expired' => $this->t('Expired'),
    ];
    if (!isset($labels[$filter])) {
      $filter = 'all';
    }
    $today = $this->manager->today();
    $query = $this->entityTypeManager()->getStorage('user')->getQuery()->accessCheck(FALSE)
      ->exists('field_member_expires')
      ->sort('field_member_expires')
      ->sort('field_last_name');
    $soon = $today->modify('+30 days')->format('Y-m-d');
    match ($filter) {
      'current' => $query->condition('field_member_expires', $today->format('Y-m-d'), '>='),
      'ending' => $query->condition('field_member_expires', [$today->format('Y-m-d'), $soon], 'BETWEEN'),
      'expired' => $query->condition('field_member_expires', $today->format('Y-m-d'), '<'),
      default => NULL,
    };
    $count = (clone $query)->count()->execute();
    $ids = $query->pager(100)->execute();

    $links = [];
    foreach ($labels as $key => $label) {
      $links[$key] = [
        'title' => $label,
        'url' => Url::fromRoute('lasig_membership.list', [], ['query' => $key === 'all' ? [] : ['status' => $key]]),
        'attributes' => $key === $filter ? ['aria-current' => 'page', 'style' => 'font-weight: bold'] : [],
      ];
    }
    $status_labels = ['current' => $this->t('Current'), 'ending' => $this->t('Ending soon'), 'expired' => $this->t('Expired'), 'none' => ''];
    $rows = [];
    foreach ($this->entityTypeManager()->getStorage('user')->loadMultiple($ids) as $account) {
      /** @var \Drupal\user\UserInterface $account */
      $rows[] = [
        trim($account->get('field_last_name')->value . ', ' . $account->get('field_first_name')->value, ', '),
        $account->getEmail(),
        $this->manager->expiry($account),
        $status_labels[$this->manager->status($account)],
        $account->isActive() ? $this->t('Active') : $this->t('Blocked'),
        ['data' => ['#type' => 'link', '#title' => $this->t('Edit'), '#url' => $account->toUrl('edit-form', ['query' => $this->getDestinationArray()])]],
      ];
    }
    return [
      'filters' => ['#theme' => 'links', '#links' => $links, '#attributes' => ['class' => ['inline']]],
      'count' => ['#markup' => '<p>' . $this->formatPlural($count, '1 member.', '@count members.') . '</p>'],
      'table' => [
        '#type' => 'table',
        '#header' => [$this->t('Name'), $this->t('Email'), $this->t('Expires'), $this->t('Membership'), $this->t('Account'), ''],
        '#rows' => $rows,
        '#empty' => $this->t('No members yet. <a href=":url">Upload members</a>.', [':url' => Url::fromRoute('lasig_membership.import')->toString()]),
      ],
      'pager' => ['#type' => 'pager'],
      '#cache' => ['max-age' => 0],
    ];
  }

}

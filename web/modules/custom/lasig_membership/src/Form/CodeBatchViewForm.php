<?php

declare(strict_types=1);

namespace Drupal\lasig_membership\Form;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\lasig_membership\DiscountCodes;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * One batch: its codes, who used them, download, withdraw.
 */
final class CodeBatchViewForm extends FormBase {

  public function __construct(
    private readonly DiscountCodes $codes,
    private readonly DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('lasig_membership.codes'), $container->get('date.formatter'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'lasig_membership_code_batch_view';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $batch = NULL): array {
    $info = $this->codes->batch((int) $batch);
    if (!$info) {
      throw new NotFoundHttpException();
    }
    $form_state->set('batch', $info['id']);
    $form['#title'] = $info['label'];
    $kind = $info['kind'] === 'shared' ? $this->t('Shared code, once per email address') : $this->t('Single-use codes');
    $valid = trim(($info['starts'] ? $this->t('from @d', ['@d' => $info['starts']]) . ' ' : '') . ($info['ends'] ? $this->t('until @d', ['@d' => $info['ends']]) : ''));
    $form['summary'] = [
      '#theme' => 'item_list',
      '#items' => array_filter([
        $kind,
        DiscountCodes::describe($info),
        $valid !== '' ? $this->t('Valid @dates', ['@dates' => $valid]) : $this->t('Valid any time'),
        $info['kind'] === 'shared' && $info['max_uses'] ? $this->t('Stops after @n uses', ['@n' => $info['max_uses']]) : NULL,
        $info['status'] ? $this->t('Active') : $this->t('Withdrawn: the codes no longer work'),
      ]),
    ];
    $rows = [];
    foreach ($this->codes->codes((int) $info['id']) as $code) {
      $rows[] = [
        ['data' => ['#markup' => '<code>' . DiscountCodes::display($code['code'], $info['kind']) . '</code>']],
        $code['email'] ?: $this->t('Anyone'),
        $code['uses'],
        implode(', ', $code['used_by']),
        $code['last_used'] ? $this->dateFormatter->format($code['last_used'], 'short') : '',
      ];
    }
    $form['codes'] = [
      '#type' => 'table',
      '#header' => [$this->t('Code'), $this->t('For'), $this->t('Uses'), $this->t('Used by'), $this->t('Last used')],
      '#rows' => $rows,
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['csv'] = [
      '#type' => 'link',
      '#title' => $this->t('Download as CSV'),
      '#url' => Url::fromRoute('lasig_membership.codes_csv', ['batch' => $info['id']]),
      '#attributes' => ['class' => ['button']],
    ];
    $form['actions']['status'] = [
      '#type' => 'submit',
      '#value' => $info['status'] ? $this->t('Withdraw these codes') : $this->t('Make these codes work again'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $info = $this->codes->batch((int) $form_state->get('batch'));
    $this->codes->setStatus((int) $info['id'], !$info['status']);
    $this->messenger()->addStatus($info['status'] ? $this->t('Withdrawn. Codes already used are unaffected.') : $this->t('The codes work again.'));
  }

}

<?php

declare(strict_types=1);

namespace Drupal\lasig_membership\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\lasig_membership\DiscountCodes;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The list of discount code batches, and their CSV download.
 */
final class CodesController extends ControllerBase {

  public function __construct(
    private readonly DiscountCodes $codes,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('lasig_membership.codes'));
  }

  /**
   * Lists batches, newest first.
   */
  public function list(): array {
    $rows = [];
    foreach ($this->codes->batches() as $batch) {
      if ($batch['kind'] === 'shared') {
        $codes = $this->codes->codes((int) $batch['id']);
        $what = DiscountCodes::display((string) (reset($codes)['code'] ?? ''), 'shared');
        $used = $this->formatPlural((int) $batch['used'], '1 use', '@count uses') . ($batch['max_uses'] ? ' / ' . $batch['max_uses'] : '');
      }
      else {
        $what = $this->formatPlural((int) $batch['codes'], '1 single-use code', '@count single-use codes');
        $used = $this->t('@used used', ['@used' => $batch['used']]);
      }
      $rows[] = [
        ['data' => ['#type' => 'link', '#title' => $batch['label'] ?: $this->t('(no label)'), '#url' => Url::fromRoute('lasig_membership.codes_batch', ['batch' => $batch['id']])]],
        $what,
        DiscountCodes::describe($batch),
        $this->dates($batch),
        $used,
        $batch['status'] ? $this->t('Active') : $this->t('Withdrawn'),
      ];
    }
    return [
      'help' => ['#markup' => '<p>' . $this->t('Codes are made ahead of time and work for a set period of up to a month. <strong>Single-use</strong> codes work once each; made for named people, each works only with the email address it was made for. A <strong>shared</strong> code (such as SIGGRAPH2027) is for a general promotion and works for anyone, once per email address. Codes apply to membership fees; events are free to members. Free-membership codes can be used now on the <a href=":redeem">redeem page</a>; percentage and amount codes are ready for when online sign-up opens.', [':redeem' => Url::fromRoute('lasig_membership.redeem')->toString()]) . '</p>'],
      'table' => [
        '#type' => 'table',
        '#header' => [$this->t('For'), $this->t('Codes'), $this->t('Gives'), $this->t('Valid'), $this->t('Used'), $this->t('Status')],
        '#rows' => $rows,
        '#empty' => $this->t('No discount codes yet.'),
      ],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * A batch's codes as CSV, for a mail merge.
   */
  public function csv(int $batch): Response {
    $info = $this->codes->batch($batch);
    if (!$info) {
      throw new NotFoundHttpException();
    }
    $out = fopen('php://temp', 'r+');
    fputcsv($out, ['Code', 'For', 'Gives', 'Valid from', 'Valid until', 'Uses', 'Used by'], ',', '"', '');
    foreach ($this->codes->codes($batch) as $code) {
      fputcsv($out, [
        DiscountCodes::display($code['code'], $info['kind']),
        $code['email'],
        DiscountCodes::describe($info),
        $info['starts'] ?? '',
        $info['ends'] ?? '',
        $code['uses'],
        implode(' ', $code['used_by']),
      ], ',', '"', '');
    }
    rewind($out);
    $name = preg_replace('/[^a-z0-9]+/', '-', strtolower($info['label'] ?: 'codes')) . '-codes.csv';
    return new Response(stream_get_contents($out), 200, [
      'Content-Type' => 'text/csv; charset=utf-8',
      'Content-Disposition' => 'attachment; filename="' . trim($name, '-') . '"',
      'Cache-Control' => 'private, no-store',
    ]);
  }

  /**
   * "Dec 1, 2026 – Jan 31, 2027", "Until …", "From …" or "Any time".
   */
  private function dates(array $batch): string {
    $f = fn($d) => (new \DateTimeImmutable($d))->format('M j, Y');
    return match (TRUE) {
      !empty($batch['starts']) && !empty($batch['ends']) => $f($batch['starts']) . ' – ' . $f($batch['ends']),
      !empty($batch['ends']) => (string) $this->t('Until @d', ['@d' => $f($batch['ends'])]),
      !empty($batch['starts']) => (string) $this->t('From @d', ['@d' => $f($batch['starts'])]),
      default => (string) $this->t('Any time'),
    };
  }

}

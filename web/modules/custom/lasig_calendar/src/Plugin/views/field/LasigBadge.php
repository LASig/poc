<?php

declare(strict_types=1);

namespace Drupal\lasig_calendar\Plugin\views\field;

use Drupal\node\NodeInterface;
use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\FieldPluginBase;
use Drupal\views\ResultRow;

/**
 * Marks chapter events on the calendar.
 *
 * For an event, shows its postcard image very small, with "LASig" to the
 * right; without a postcard, just "LASig". Community events and other
 * content get nothing.
 */
#[ViewsField("lasig_calendar_badge")]
class LasigBadge extends FieldPluginBase {

  /**
   * {@inheritdoc}
   */
  public function query(): void {
    // Nothing to add: everything comes from the loaded entity.
  }

  /**
   * {@inheritdoc}
   */
  public function clickSortable() {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function render(ResultRow $values) {
    $node = $this->getEntity($values);
    if (!$node instanceof NodeInterface || $node->bundle() !== 'event') {
      return [];
    }
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['lasig-cal-badge']],
      '#attached' => ['library' => ['lasig_calendar/calendar']],
      '#cache' => ['tags' => $node->getCacheTags()],
    ];
    if ($node->hasField('field_postcard') && !$node->get('field_postcard')->isEmpty()) {
      $item = $node->get('field_postcard')->first();
      $file = $item->entity;
      if ($file) {
        $build['image'] = [
          '#theme' => 'image_style',
          '#style_name' => 'lasig_calendar_thumb',
          '#uri' => $file->getFileUri(),
          '#alt' => $item->alt ?: $node->label(),
          '#width' => $item->width,
          '#height' => $item->height,
          '#attributes' => ['class' => ['lasig-cal-badge__image']],
        ];
        $build['#cache']['tags'] = array_merge($build['#cache']['tags'], $file->getCacheTags());
      }
    }
    $build['label'] = [
      '#markup' => '<span class="lasig-cal-badge__label">LASig</span>',
    ];
    return $build;
  }

}

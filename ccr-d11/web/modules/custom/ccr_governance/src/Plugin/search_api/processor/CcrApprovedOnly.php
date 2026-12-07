<?php

declare(strict_types=1);

namespace Drupal\ccr_governance\Plugin\search_api\processor;

use Drupal\node\NodeInterface;
use Drupal\search_api\Attribute\SearchApiProcessor;
use Drupal\search_api\Processor\ProcessorPluginBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Indexes approved CCR records only (spec 15, indexing rule 2).
 *
 * Search API re-indexes an item on every save, so a record that moves to
 * needs_refresh or retired is removed from the index on that save. Query
 * results are still re-checked by the governance filter, so a stale index
 * can never leak content.
 */
#[SearchApiProcessor(
  id: 'ccr_approved_only',
  label: new TranslatableMarkup('CCR: approved records only'),
  description: new TranslatableMarkup('Excludes CCR records whose moderation state is not approved.'),
  stages: ['alter_items' => 0],
)]
final class CcrApprovedOnly extends ProcessorPluginBase {

  public function alterIndexedItems(array &$items): void {
    foreach ($items as $id => $item) {
      $entity = $item->getOriginalObject()?->getValue();
      if ($entity instanceof NodeInterface && $entity->hasField('moderation_state')
        && $entity->get('moderation_state')->value !== 'approved') {
        unset($items[$id]);
      }
    }
  }

}

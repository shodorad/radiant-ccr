<?php

declare(strict_types=1);

namespace Drupal\ccr_governance\Plugin\EntityReferenceSelection;

use Drupal\Core\Entity\Attribute\EntityReferenceSelection;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\taxonomy\Plugin\EntityReferenceSelection\TermSelection;

/**
 * Term picker that hides deprecated terms (spec 12, field_deprecated).
 *
 * Existing references to a deprecated term stay valid, so history is kept;
 * the term just stops being offered.
 */
#[EntityReferenceSelection(
  id: "ccr:taxonomy_term",
  label: new TranslatableMarkup("CCR terms (hides deprecated)"),
  entity_types: ["taxonomy_term"],
  group: "ccr",
  weight: 2,
)]
final class CcrTermSelection extends TermSelection {

  protected function buildEntityQuery($match = NULL, $match_operator = 'CONTAINS') {
    $query = parent::buildEntityQuery($match, $match_operator);
    $or = $query->orConditionGroup()
      ->notExists('field_deprecated')
      ->condition('field_deprecated', 0);
    $query->condition($or);
    return $query;
  }

  public function getReferenceableEntities($match = NULL, $match_operator = 'CONTAINS', $limit = 0) {
    // TermSelection builds a hierarchy tree and bypasses buildEntityQuery()
    // when there is no match string; filter its output instead.
    $options = parent::getReferenceableEntities($match, $match_operator, $limit);
    $ids = [];
    foreach ($options as $terms) {
      $ids = array_merge($ids, array_keys($terms));
    }
    if (!$ids) {
      return $options;
    }
    $deprecated = $this->entityTypeManager->getStorage('taxonomy_term')->getQuery()
      ->accessCheck(FALSE)
      ->condition('tid', $ids, 'IN')
      ->condition('field_deprecated', 1)
      ->execute();
    foreach ($options as $bundle => $terms) {
      $options[$bundle] = array_diff_key($terms, array_flip($deprecated));
    }
    return $options;
  }

}

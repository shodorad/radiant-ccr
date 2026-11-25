<?php

declare(strict_types=1);

namespace Drupal\ccr_api;

use Drupal\ccr_governance\Retrievability;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;

/**
 * Keyword search (and semantic search once ccr_semantic exists).
 *
 * Every hit is re-checked by the governance filter, so a stale index can
 * never leak content (spec 15, indexing rule 3).
 */
final class CcrSearch {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Retrievability $retrievability,
    private readonly RecordNormalizer $normalizer,
    private readonly RecordLookup $lookup,
  ) {}

  /**
   * @param string[] $bundles
   * @param string[] $marketKeys
   * @param string[] $productKeys
   */
  public function search(string $text, array $bundles = [], array $marketKeys = [], array $productKeys = [], int $limit = 20): array {
    $hits = [];
    $sources = [];
    foreach (['ccr_semantic', 'ccr_keyword'] as $indexId) {
      $index = $this->entityTypeManager->getStorage('search_api_index')->load($indexId);
      if (!$index || !$index->status()) {
        continue;
      }
      $sources[] = $indexId;
      $query = $index->query(['limit' => $limit * 3]);
      $query->keys($text);
      if ($bundles) {
        $query->addCondition('type', $bundles, 'IN');
      }
      $query->setOption('search_api_bypass_access', TRUE);
      foreach ($query->execute()->getResultItems() as $item) {
        $node = $item->getOriginalObject()?->getValue();
        if ($node instanceof NodeInterface && !isset($hits[$node->id()])) {
          $hits[$node->id()] = ['node' => $node, 'score' => $item->getScore(), 'index' => $indexId];
        }
      }
    }

    $marketIds = $this->ids($marketKeys);
    $productIds = $this->ids($productKeys);
    $results = [];
    $excluded = 0;
    foreach ($hits as $hit) {
      /** @var \Drupal\node\NodeInterface $node */
      $node = $hit['node'];
      if ($this->retrievability->check($node) !== NULL) {
        $excluded++;
        continue;
      }
      if ($marketIds && !$this->references($node, ['field_ref_markets', 'field_ref_market', 'field_ref_markets_featured'], $marketIds)) {
        continue;
      }
      if ($productIds && !$this->references($node, ['field_ref_products', 'field_ref_product', 'field_ref_subject_product'], $productIds)) {
        continue;
      }
      $results[] = $this->normalizer->summary($node) + ['score' => round((float) $hit['score'], 3), 'index' => $hit['index']];
      if (count($results) >= $limit) {
        break;
      }
    }
    return [
      'status' => 'ok',
      'query' => $text,
      'indexes' => $sources,
      'results' => $results,
      'excluded_count' => $excluded,
    ];
  }

  private function ids(array $keys): array {
    $ids = [];
    foreach ($keys as $key) {
      if ($node = $this->lookup->load($key)) {
        $ids[] = (int) $node->id();
      }
    }
    return $ids;
  }

  private function references(NodeInterface $node, array $fields, array $ids): bool {
    foreach ($fields as $field) {
      if ($node->hasField($field) && array_intersect(array_map('intval', array_column($node->get($field)->getValue(), 'target_id')), $ids)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}

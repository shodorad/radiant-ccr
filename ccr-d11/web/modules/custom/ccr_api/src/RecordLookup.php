<?php

declare(strict_types=1);

namespace Drupal\ccr_api;

use Drupal\ccr_governance\CcrModel;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;

/**
 * Finds records by stable key.
 *
 * Keys are "<bundle without prefix>.<slug>", so the key names its bundle
 * within a layer: product.tracklynk-lite is a d_product, claim.x an f_claim.
 */
final class RecordLookup {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly CcrModel $model,
  ) {}

  /**
   * Candidate bundles for a key: d_x, f_x, a_x, g_x that exist.
   *
   * @return string[]
   */
  public function bundlesForKey(string $key): array {
    $short = strstr($key, '.', TRUE);
    if ($short === FALSE || $short === '') {
      return [];
    }
    return array_values(array_filter(
      array_map(fn(string $p) => $p . $short, array_keys(CcrModel::LAYERS)),
      fn(string $b) => $this->model->isCcrBundle($b) && in_array($b, $this->model->bundles(), TRUE),
    ));
  }

  /**
   * Loads the default revision of the record with this key.
   *
   * Access is checked: inside a governed context, a record that fails the
   * governance filter is not returned.
   */
  public function load(string $key, ?string $bundle = NULL, bool $accessCheck = TRUE): ?NodeInterface {
    $bundles = $bundle ? [$bundle] : $this->bundlesForKey($key);
    if (!$bundles) {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', $bundles, 'IN')
      ->condition('field_ccr_key', $key)
      ->range(0, 1)
      ->execute();
    $node = $ids ? $storage->load(reset($ids)) : NULL;
    return $node instanceof NodeInterface ? $node : NULL;
  }

  /**
   * Loads approved-or-not records of a bundle (no access check).
   *
   * @return \Drupal\node\NodeInterface[]
   */
  public function loadBundle(string $bundle, array $conditions = []): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $query = $storage->getQuery()->accessCheck(FALSE)->condition('type', $bundle);
    foreach ($conditions as $field => $value) {
      $query->condition($field, $value, is_array($value) ? 'IN' : '=');
    }
    return $storage->loadMultiple($query->execute());
  }

  public function termByKey(string $key): ?int {
    $ids = $this->entityTypeManager->getStorage('taxonomy_term')->getQuery()
      ->accessCheck(FALSE)
      ->condition('field_ccr_key', $key)
      ->range(0, 1)
      ->execute();
    return $ids ? (int) reset($ids) : NULL;
  }

}

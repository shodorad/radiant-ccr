<?php

declare(strict_types=1);

namespace Drupal\ccr_governance;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\field\FieldConfigInterface;

/**
 * Reads the CCR content model from bundle and field metadata.
 *
 * The model is configuration: scripts/build-model.php writes each bundle's
 * layer, schema.org type and rules into third-party settings, and each
 * field's limits and predicate into the field's third-party settings. This
 * service is the only reader, so nothing else hard-codes bundle names.
 */
final class CcrModel {

  public const LAYERS = [
    'd_' => 'domain',
    'f_' => 'fragment',
    'a_' => 'assembly',
    'g_' => 'generation',
  ];

  public const LAYER_RANK = [
    'taxonomy' => 0,
    'domain' => 1,
    'fragment' => 2,
    'assembly' => 3,
    'generation' => 4,
  ];

  /**
   * Per-request cache of node type metadata.
   *
   * @var array<string, array>
   */
  private array $bundleMeta = [];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityFieldManagerInterface $entityFieldManager,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * The layer of a node bundle, or NULL when it is not a CCR bundle.
   */
  public function layer(string $bundle): ?string {
    foreach (self::LAYERS as $prefix => $layer) {
      if (str_starts_with($bundle, $prefix)) {
        return $layer;
      }
    }
    return NULL;
  }

  public function isCcrBundle(string $bundle): bool {
    return $this->layer($bundle) !== NULL;
  }

  /**
   * Bundle without its layer prefix: d_product -> product.
   */
  public function shortName(string $bundle): string {
    return preg_replace('/^[dfagt]_/', '', $bundle);
  }

  /**
   * Third-party metadata written by the model builder.
   */
  public function bundleMeta(string $bundle): array {
    if (!isset($this->bundleMeta[$bundle])) {
      $type = $this->entityTypeManager->getStorage('node_type')->load($bundle);
      $this->bundleMeta[$bundle] = $type ? $type->getThirdPartySettings('ccr_governance') : [];
    }
    return $this->bundleMeta[$bundle];
  }

  /**
   * Validation rules for a bundle.
   *
   * @return array<int, array>
   */
  public function rules(string $bundle): array {
    return $this->bundleMeta($bundle)['rules'] ?? [];
  }

  /**
   * Field definitions for a node bundle that carry CCR metadata.
   *
   * @return array<string, \Drupal\field\FieldConfigInterface>
   */
  public function fieldConfigs(string $entityTypeId, string $bundle): array {
    $out = [];
    foreach ($this->entityFieldManager->getFieldDefinitions($entityTypeId, $bundle) as $name => $definition) {
      if ($definition instanceof FieldConfigInterface) {
        $out[$name] = $definition;
      }
    }
    return $out;
  }

  /**
   * CCR metadata for one field instance.
   */
  public function fieldMeta(string $entityTypeId, string $bundle, string $fieldName): array {
    $configs = $this->fieldConfigs($entityTypeId, $bundle);
    return isset($configs[$fieldName]) ? $configs[$fieldName]->getThirdPartySettings('ccr_governance') : [];
  }

  /**
   * Node reference fields on a bundle, keyed by field name.
   *
   * @return array<string, \Drupal\field\FieldConfigInterface>
   */
  public function nodeReferenceFields(string $bundle): array {
    return array_filter(
      $this->fieldConfigs('node', $bundle),
      fn(FieldConfigInterface $f) => $f->getType() === 'entity_reference' && $f->getSetting('target_type') === 'node',
    );
  }

  /**
   * Every CCR node bundle, optionally limited to one layer.
   *
   * @return string[]
   */
  public function bundles(?string $layer = NULL): array {
    $ids = array_keys($this->entityTypeManager->getStorage('node_type')->loadMultiple());
    $ids = array_values(array_filter($ids, fn(string $id) => $this->isCcrBundle($id) && ($layer === NULL || $this->layer($id) === $layer)));
    sort($ids);
    return $ids;
  }

  /**
   * Default review window for a bundle, in months.
   */
  public function reviewMonths(string $bundle): int {
    $settings = $this->configFactory->get('ccr_governance.settings');
    foreach ($settings->get('review_months') ?? [] as $row) {
      if (($row['bundle'] ?? NULL) === $bundle) {
        return (int) $row['months'];
      }
    }
    return (int) ($settings->get('review_months_default') ?? 12);
  }

  /**
   * Stable URI for a record (spec 22).
   */
  public function uri(string $bundle, string $key): string {
    $pattern = $this->configFactory->get('ccr_governance.settings')->get('uri_pattern')
      ?: 'https://ccr.radiant.digital/id/{bundle}/{key}';
    return strtr($pattern, ['{bundle}' => $bundle, '{key}' => $key]);
  }

}

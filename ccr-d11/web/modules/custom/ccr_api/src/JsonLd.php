<?php

declare(strict_types=1);

namespace Drupal\ccr_api;

use Drupal\ccr_governance\CcrModel;
use Drupal\node\NodeInterface;

/**
 * JSON-LD export and the predicate registry (spec 22).
 *
 * The registry maps every field_ref_* to one named predicate with its domain
 * and range bundles. The export emits approved records as a JSON-LD graph
 * using schema.org types and properties where the model records them, and
 * ccr: / prov: terms elsewhere. Schema.org Blueprints' JSON-LD sub-module is
 * not enabled in v1.0 (pending its security review); this covers the
 * "turn on JSON-LD output" requirement from the model's own mapping.
 */
final class JsonLd {

  public const CONTEXT = [
    'schema' => 'https://schema.org/',
    'ccr' => 'https://ccr.radiant.digital/ns#',
    'prov' => 'http://www.w3.org/ns/prov#',
  ];

  public function __construct(
    private readonly CcrModel $model,
    private readonly RecordLookup $lookup,
    private readonly RecordNormalizer $normalizer,
  ) {}

  /**
   * @return array<int, array{field: string, predicate: string, domain: string, range: string[]}>
   */
  public function predicateRegistry(): array {
    $out = [];
    foreach ($this->model->bundles() as $bundle) {
      foreach ($this->model->fieldConfigs('node', $bundle) as $name => $field) {
        $predicate = $field->getThirdPartySetting('ccr_governance', 'predicate');
        if (!$predicate) {
          continue;
        }
        $targets = $field->getSetting('handler_settings')['target_bundles'] ?? NULL;
        $out[] = [
          'field' => $name,
          'predicate' => $predicate,
          'domain' => $bundle,
          'range' => $targets ? array_values($targets) : [$field->getSetting('target_type')],
        ];
      }
    }
    return $out;
  }

  /**
   * Approved, AI-usable, non-restricted records as one JSON-LD graph.
   */
  public function exportGraph(): array {
    $graph = [];
    foreach ($this->model->bundles() as $bundle) {
      foreach ($this->lookup->loadBundle($bundle) as $node) {
        if ($node->get('moderation_state')->value !== 'approved'
          || $node->get('field_ai_use')->value === 'prohibited'
          || $node->get('field_sensitivity')->value === 'restricted') {
          continue;
        }
        $graph[] = $this->node($node);
      }
    }
    return ['@context' => self::CONTEXT, '@graph' => $graph];
  }

  public function node(NodeInterface $node): array {
    $record = $this->normalizer->normalize($node);
    $type = $record['schema_type'] ? 'schema:' . $record['schema_type'] : 'ccr:' . str_replace(' ', '', ucwords(str_replace('_', ' ', substr($node->bundle(), 2))));
    $out = ['@id' => $record['id'], '@type' => $type, 'schema:name' => $record['title'], 'ccr:key' => $record['key']];
    foreach ($this->model->fieldConfigs('node', $node->bundle()) as $name => $field) {
      $public = preg_replace('/^field_/', '', $name);
      $value = $record['fields'][$public] ?? $record['references'][$public] ?? $record['governance'][$public] ?? NULL;
      if ($value === NULL) {
        continue;
      }
      $predicate = $field->getThirdPartySetting('ccr_governance', 'predicate')
        ?: ($field->getThirdPartySetting('ccr_governance', 'schema_org') ? 'schema:' . $field->getThirdPartySetting('ccr_governance', 'schema_org') : 'ccr:' . lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $public)))));
      if ($field->getType() === 'entity_reference' && $field->getSetting('target_type') === 'node') {
        $targets = $field->getSetting('handler_settings')['target_bundles'] ?? [];
        $value = array_map(fn(string $k) => ['@id' => $this->model->uri($this->bundleForKey($k, $targets), $k)], (array) $value);
      }
      $out[$predicate] = $value;
    }
    return $out;
  }

  private function bundleForKey(string $key, array $targets): string {
    $short = strstr($key, '.', TRUE);
    foreach ($targets as $t) {
      if (substr($t, 2) === $short) {
        return $t;
      }
    }
    return (string) reset($targets);
  }

}

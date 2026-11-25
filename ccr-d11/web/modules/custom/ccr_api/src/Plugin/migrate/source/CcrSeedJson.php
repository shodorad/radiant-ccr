<?php

declare(strict_types=1);

namespace Drupal\ccr_api\Plugin\migrate\source;

use Drupal\migrate\Attribute\MigrateSource;
use Drupal\migrate\Plugin\migrate\source\SourcePluginBase;

/**
 * Reads one seed file: a JSON array of records keyed by field_ccr_key.
 */
#[MigrateSource(id: 'ccr_seed_json')]
final class CcrSeedJson extends SourcePluginBase {

  public function __toString(): string {
    return (string) ($this->configuration['path'] ?? 'ccr_seed_json');
  }

  public function getIds(): array {
    return ['field_ccr_key' => ['type' => 'string', 'max_length' => 128]];
  }

  public function fields(): array {
    $fields = [];
    foreach ($this->records() as $record) {
      foreach (array_keys($record) as $k) {
        $fields[$k] = $k;
      }
    }
    return $fields;
  }

  protected function initializeIterator(): \ArrayIterator {
    return new \ArrayIterator($this->records());
  }

  private function records(): array {
    $path = $this->configuration['path'] ?? '';
    if (!is_readable($path)) {
      return [];
    }
    $records = json_decode((string) file_get_contents($path), TRUE, 64, JSON_THROW_ON_ERROR);
    return array_values(array_filter($records, fn($r) => is_array($r) && !empty($r['field_ccr_key'])));
  }

}

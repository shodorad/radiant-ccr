<?php

declare(strict_types=1);

namespace Drupal\ccr_api\Plugin\migrate\process;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Resolves stable keys to entity IDs.
 *
 * Configuration:
 *  - entity_type: node or taxonomy_term
 *  - bundles: bundles to search (the field's target bundles)
 *  - own: TRUE when looking up the destination record itself (update by key)
 *
 * Unresolved keys are reported as migrate messages and left out. ccr:seed
 * runs twice, so references to records seeded later in the load order (and
 * self-references, for example a parent organization) resolve on the second
 * pass.
 */
#[MigrateProcess(id: 'ccr_key_lookup', handle_multiples: TRUE)]
final class CcrKeyLookup extends ProcessPluginBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static($configuration, $plugin_id, $plugin_definition, $container->get('entity_type.manager'));
  }

  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    if ($value === NULL || $value === '' || $value === []) {
      return NULL;
    }
    $keys = is_array($value) ? $value : [$value];
    $entityType = $this->configuration['entity_type'] ?? 'node';
    $storage = $this->entityTypeManager->getStorage($entityType);
    $bundleKey = $entityType === 'node' ? 'type' : 'vid';
    $ids = [];
    foreach ($keys as $key) {
      $query = $storage->getQuery()->accessCheck(FALSE)->condition('field_ccr_key', (string) $key);
      if (!empty($this->configuration['bundles'])) {
        $query->condition($bundleKey, $this->configuration['bundles'], 'IN');
      }
      $found = $query->range(0, 1)->execute();
      if ($found) {
        $ids[] = (int) reset($found);
      }
      elseif (empty($this->configuration['own'])) {
        $migrate_executable->saveMessage(sprintf('%s: key "%s" not found (yet) for %s.', $row->getSourceProperty('field_ccr_key'), $key, $destination_property), 3);
      }
    }
    if (!empty($this->configuration['own'])) {
      return $ids[0] ?? NULL;
    }
    return is_array($value) ? $ids : ($ids[0] ?? NULL);
  }

  public function multiple(): bool {
    return TRUE;
  }

}

<?php

declare(strict_types=1);

namespace Drupal\ccr_api\Plugin\migrate;

use Drupal\ccr_api\SeedRunner;
use Drupal\Component\Plugin\Derivative\DeriverBase;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Plugin\Discovery\ContainerDeriverInterface;
use Drupal\field\FieldConfigInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * One migration per seed file, with process built from the field model.
 *
 * Seed files (spec 16): seed/<layer>/<bundle>.json, an array of records
 * keyed by field_ccr_key. References are written as stable keys and
 * resolved by ccr_key_lookup. Every record lands in draft (or retired, for
 * history-only positioning); nothing is auto-approved. Re-running updates
 * by key and never duplicates: the destination ID is looked up from the key.
 */
final class CcrSeedDeriver extends DeriverBase implements ContainerDeriverInterface {

  public function __construct(
    private readonly EntityFieldManagerInterface $entityFieldManager,
  ) {}

  public static function create(ContainerInterface $container, $base_plugin_id): static {
    return new static($container->get('entity_field.manager'));
  }

  public function getDerivativeDefinitions($base_plugin_definition): array {
    $this->derivatives = [];
    foreach (SeedRunner::seedFiles() as $file) {
      $layer = basename(dirname($file));
      $bundle = basename($file, '.json');
      $isTerm = $layer === 'taxonomy';
      $entityType = $isTerm ? 'taxonomy_term' : 'node';
      $definitions = $this->entityFieldManager->getFieldDefinitions($entityType, $bundle);
      if (!$definitions) {
        continue;
      }
      $records = json_decode((string) file_get_contents($file), TRUE) ?: [];
      $present = [];
      foreach ($records as $record) {
        $present += array_fill_keys(array_keys($record), TRUE);
      }

      $process = [
        ($isTerm ? 'tid' : 'nid') => [['plugin' => 'ccr_key_lookup', 'source' => 'field_ccr_key', 'entity_type' => $entityType, 'bundles' => [$bundle], 'own' => TRUE]],
        ($isTerm ? 'vid' : 'type') => ['plugin' => 'default_value', 'default_value' => $bundle],
        'field_ccr_key' => 'field_ccr_key',
      ];
      $overwrite = [];
      foreach (array_keys($present) as $name) {
        if ($name === 'field_ccr_key' || $name === 'moderation_state' || str_starts_with($name, '_')) {
          continue;
        }
        if ($name === 'parent' && $isTerm) {
          $process['parent'] = [['plugin' => 'ccr_key_lookup', 'source' => 'parent', 'entity_type' => 'taxonomy_term', 'bundles' => [$bundle]]];
          $overwrite[] = 'parent';
          continue;
        }
        $field = $definitions[$name] ?? NULL;
        if (!$field) {
          continue;
        }
        $overwrite[] = $name;
        if ($field instanceof FieldConfigInterface && $field->getType() === 'entity_reference') {
          $target = $field->getSetting('target_type');
          if ($target === 'user') {
            $process[$name] = [['plugin' => 'ccr_user_lookup', 'source' => $name]];
          }
          elseif (in_array($target, ['node', 'taxonomy_term'], TRUE)) {
            $process[$name] = [['plugin' => 'ccr_key_lookup', 'source' => $name, 'entity_type' => $target, 'bundles' => array_values($field->getSetting('handler_settings')['target_bundles'] ?? [])]];
          }
          // Media is uploaded by editors, never seeded.
          continue;
        }
        $process[$name] = $name;
      }

      $destinationConfig = ['plugin' => "entity:$entityType", 'overwrite_properties' => $overwrite];
      if (!$isTerm) {
        $process['moderation_state'] = [
          ['plugin' => 'default_value', 'source' => 'moderation_state', 'default_value' => 'draft'],
          ['plugin' => 'static_map', 'map' => ['draft' => 'draft', 'retired' => 'retired'], 'default_value' => 'draft'],
        ];
        $process['uid'] = ['plugin' => 'default_value', 'default_value' => 1];
        $process['new_revision'] = ['plugin' => 'default_value', 'default_value' => TRUE];
        $process['revision_log'] = ['plugin' => 'default_value', 'default_value' => "Seeded from seed/$layer/$bundle.json"];
        $destinationConfig['overwrite_properties'][] = 'moderation_state';
        $destinationConfig['overwrite_properties'][] = 'revision_log';
      }

      $id = "{$layer}__{$bundle}";
      $this->derivatives[$id] = [
        'id' => "ccr_seed:$id",
        'label' => "CCR seed: $bundle",
        'source' => ['plugin' => 'ccr_seed_json', 'path' => $file, 'track_changes' => TRUE],
        'process' => $process,
        'destination' => $destinationConfig,
        'weight' => SeedRunner::weight($bundle),
      ] + $base_plugin_definition;
    }
    return $this->derivatives;
  }

}

<?php

/**
 * @file
 * Writes the CCR content model from active config into recipes/ccr_model.
 *
 * Usage: ddev drush php:script scripts/export-recipe.php
 *
 * Exports only the config the model builder owns (bundles, fields, form
 * displays, vocabularies, workflow, roles, JSON:API resources, search,
 * OAuth scopes), without UUIDs, so the recipe applies to any fresh site.
 * Simple configuration changes live as config actions in recipe.yml.
 */

declare(strict_types=1);

use Drupal\Core\Serialization\Yaml;

$recipeDir = dirname(__DIR__) . '/recipes/ccr_model';
$configDir = "$recipeDir/config";
if (!is_dir($configDir)) {
  mkdir($configDir, 0775, TRUE);
}
foreach (glob("$configDir/*.yml") as $old) {
  unlink($old);
}

$roles = ['ccr_admin', 'content_architect', 'content_editor', 'sme_verifier', 'approver', 'generation_editor', 'ccr_rendering_service', 'ccr_channel_reader', 'ccr_generator', 'ccr_fact_editor'];
$patterns = [
  '/^node\.type\.[dfag]_/',
  '/^field\.storage\.node\.field_/',
  '/^field\.field\.node\.[dfag]_/',
  '/^core\.base_field_override\.node\.[dfag]_/',
  '/^core\.entity_form_display\.node\.[dfag]_/',
  '/^taxonomy\.vocabulary\.t_/',
  '/^field\.storage\.taxonomy_term\.field_/',
  '/^field\.field\.taxonomy_term\.t_/',
  '/^core\.entity_form_display\.taxonomy_term\.t_/',
  '/^workflows\.workflow\.ccr_editorial$/',
  '/^user\.role\.(' . implode('|', $roles) . ')$/',
  '/^jsonapi_extras\.jsonapi_resource_config\./',
  '/^search_api\.(server\.ccr_db|index\.ccr_keyword)$/',
  '/^simple_oauth\.oauth2_scope\.ccr_/',
];

$storage = \Drupal::service('config.storage');
$count = 0;
foreach ($storage->listAll() as $name) {
  $match = FALSE;
  foreach ($patterns as $p) {
    if (preg_match($p, $name)) {
      $match = TRUE;
      break;
    }
  }
  if (!$match) {
    continue;
  }
  $data = $storage->read($name);
  unset($data['uuid'], $data['_core']);
  file_put_contents("$configDir/$name.yml", Yaml::encode($data));
  $count++;
}
print "Exported $count config items to $configDir\n";

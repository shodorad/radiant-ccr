<?php

/**
 * @file
 * Builds the CCR content model from model/*.yml.
 *
 * Usage: ddev drush php:script scripts/build-model.php
 *
 * Creates (or updates in place) every role, vocabulary, bundle, field, form
 * display, the ccr_editorial workflow, JSON:API resources, the keyword
 * search index and OAuth scopes. scripts/export-recipe.sh then writes the
 * result into recipes/ccr_model/config so a fresh instance builds from
 * Composer plus the recipe with no manual clicks (spec 18, 20).
 *
 * The builder is idempotent: running it twice changes nothing.
 */

declare(strict_types=1);

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Field\Entity\BaseFieldOverride;
use Drupal\Core\Recipe\Recipe;
use Drupal\Core\Recipe\RecipeRunner;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\Role;
use Drupal\workflows\Entity\Workflow;
use Symfony\Component\Yaml\Yaml;

$root = dirname(__DIR__);
$modelDir = "$root/model";
$log = fn(string $m) => print("  $m\n");

// ------------------------------------------------------------------ model
$gov = Yaml::parseFile("$modelDir/governance.yml");
$domain = Yaml::parseFile("$modelDir/domain.yml");
$fragment = Yaml::parseFile("$modelDir/fragment.yml");
$assembly = Yaml::parseFile("$modelDir/assembly.yml");
$generation = Yaml::parseFile("$modelDir/generation.yml");
$taxonomy = Yaml::parseFile("$modelDir/taxonomy.yml");
$workflowModel = Yaml::parseFile("$modelDir/workflow.yml");

$bundles = [];
foreach ($domain as $id => $b) {
  $bundles[$id] = $b + ['layer' => 'domain'];
}
foreach ($fragment as $id => $b) {
  $bundles[$id] = $b + ['layer' => 'fragment'];
}
foreach ($assembly['bundles'] as $id => $b) {
  $b['title'] = $assembly['common']['title'];
  $b['fields'] = $assembly['common']['fields'] + $b['fields'];
  $bundles[$id] = $b + ['layer' => 'assembly'];
}
foreach ($generation as $id => $b) {
  $bundles[$id] = $b + ['layer' => 'generation'];
}

// ---------------------------------------------------------------- modules
print "Modules\n";
$modules = [
  'node', 'field', 'field_ui', 'text', 'options', 'datetime', 'link', 'telephone',
  'taxonomy', 'file', 'image', 'media', 'media_library',
  'workflows', 'content_moderation', 'serialization', 'jsonapi',
  'language', 'content_translation',
  'field_group', 'field_permissions', 'inline_entity_form',
  'entity_usage', 'entity_reference_integrity', 'entity_reference_integrity_enforce',
  'key', 'config_split', 'admin_toolbar', 'admin_toolbar_tools',
  'search_api', 'search_api_db', 'consumers', 'simple_oauth', 'jsonapi_extras',
  'mcp', 'ai', 'ai_observability',
  'migrate', 'migrate_plus', 'migrate_tools',
  'ccr_governance', 'ccr_api', 'ccr_mcp',
];
$available = \Drupal::service('extension.list.module')->getList();
$missing = array_diff($modules, array_keys($available));
if ($missing) {
  $log('Not available, skipped: ' . implode(', ', $missing));
}
\Drupal::service('module_installer')->install(array_values(array_intersect($modules, array_keys($available))));
$log('enabled ' . count($modules) . ' modules');

\Drupal::service('theme_installer')->install(['gin']);
\Drupal::configFactory()->getEditable('system.theme')->set('default', 'gin')->set('admin', 'gin')->save();
\Drupal::configFactory()->getEditable('node.settings')->set('use_admin_theme', TRUE)->save();
\Drupal::configFactory()->getEditable('system.site')->set('page.front', '/user/login')->save();
// Spec 6 rule 5: deletion is blocked while a record is referenced. The
// enforce sub-module ships with no entity types enabled.
\Drupal::configFactory()->getEditable('entity_reference_integrity_enforce.settings')
  ->set('enabled_entity_type_ids', ['node' => 'node', 'taxonomy_term' => 'taxonomy_term', 'media' => 'media'])
  ->save();

// Core media types (image, document) come from core recipes.
foreach (['image_media_type', 'document_media_type'] as $recipe) {
  if (!\Drupal::entityTypeManager()->getStorage('media_type')->load(str_replace('_media_type', '', $recipe))) {
    RecipeRunner::processRecipe(Recipe::createFromDirectory(DRUPAL_ROOT . "/core/recipes/$recipe"));
    $log("applied core recipe $recipe");
  }
}

// ------------------------------------------------------------------ roles
print "Roles\n";
foreach ($workflowModel['roles'] as $rid => $r) {
  $role = Role::load($rid) ?? Role::create(['id' => $rid, 'label' => $r['label']]);
  $role->set('label', $r['label']);
  $role->setIsAdmin(!empty($r['is_admin']));
  $role->save();
}
$log(count($workflowModel['roles']) . ' roles');

// --------------------------------------------------------------- helpers
$machine = function (string $label): string {
  $k = strtolower(preg_replace('/[^A-Za-z0-9]+/', '_', $label));
  return trim($k, '_');
};

$allowedValues = function (array $f) use ($machine): array {
  $out = [];
  $values = $f['values'] ?? [];
  $isMap = array_keys($values) !== range(0, count($values) - 1);
  foreach ($values as $k => $label) {
    $key = $isMap ? (string) $k : $machine((string) $label);
    $out[$key] = (string) $label;
  }
  return $out;
};

$valueFunctions = [
  'country' => 'ccr_governance_allowed_countries',
  'assembly_bundles' => 'ccr_governance_allowed_assembly_bundles',
  'roles' => 'ccr_governance_allowed_roles',
];

$typeMap = [
  'string' => 'string', 'text' => 'string_long', 'long' => 'string_long', 'markdown' => 'string_long',
  'list' => 'list_string', 'integer' => 'integer', 'decimal' => 'decimal', 'date' => 'datetime',
  'boolean' => 'boolean', 'link' => 'link', 'ref' => 'entity_reference', 'term' => 'entity_reference',
  'user' => 'entity_reference', 'media' => 'entity_reference',
];
$targetType = fn(array $f) => match ($f['type']) {
  'ref' => 'node', 'term' => 'taxonomy_term', 'user' => 'user', 'media' => 'media', default => NULL,
};

/**
 * Collects every instance of every field so shared storages can be checked
 * and sized before any storage is created.
 */
$instances = [];
$addInstance = function (string $entityType, string $bundle, string $name, array $f) use (&$instances) {
  $instances["$entityType.$name"][$bundle] = $f;
};

foreach ($bundles as $bid => $b) {
  foreach ($gov['fields'] as $name => $f) {
    $f['governance'] = TRUE;
    $addInstance('node', $bid, $name, $f);
  }
  foreach ($b['fields'] as $name => $f) {
    if (isset($gov['fields'][$name])) {
      throw new \RuntimeException("$bid redefines governance field $name");
    }
    $addInstance('node', $bid, $name, $f);
  }
  foreach ($b['overrides'] ?? [] as $name => $o) {
    $instances["node.$name"][$bid] = $o + $instances["node.$name"][$bid];
  }
}
foreach ($taxonomy['vocabularies'] as $vid => $v) {
  foreach ($taxonomy['term_fields'] as $name => $f) {
    $addInstance('taxonomy_term', $vid, $name, $f);
  }
}

// ----------------------------------------------------- vocabularies/types
print "Vocabularies\n";
foreach ($taxonomy['vocabularies'] as $vid => $v) {
  $vocab = Vocabulary::load($vid) ?? Vocabulary::create(['vid' => $vid, 'name' => $v['label']]);
  $vocab->set('name', $v['label']);
  $vocab->set('description', 'Used by: ' . $v['used_by'] . '. Only CCR admins and content architects add terms.');
  $vocab->setThirdPartySetting('ccr_governance', 'layer', 'taxonomy');
  $vocab->setThirdPartySetting('ccr_governance', 'used_by', $v['used_by']);
  $vocab->save();
}
$log(count($taxonomy['vocabularies']) . ' vocabularies');

print "Bundles\n";
$clientNaming = $gov['client_naming'];
foreach ($bundles as $bid => $b) {
  $type = NodeType::load($bid) ?? NodeType::create(['type' => $bid, 'name' => $b['label']]);
  $type->set('name', $b['label']);
  $schemaNote = !empty($b['schema_org']) ? " schema.org {$b['schema_org']}." : ' Custom type (no schema.org type fits).';
  $type->set('description', trim(($b['description'] ?? '') . $schemaNote));
  $type->set('new_revision', TRUE);
  $type->setDisplaySubmitted(FALSE);
  $type->set('preview_mode', 0);
  $rules = [];
  foreach ($b['rules'] ?? [] as $rule) {
    $rules[] = array_filter($rule, fn($v) => $v !== NULL);
  }
  if (isset($clientNaming['when_filled'][$bid])) {
    $rules[] = [
      'type' => 'required_if',
      'fields' => ['field_client_naming'],
      'when_field' => $clientNaming['when_filled'][$bid][0],
      'operator' => 'filled',
      'values' => [],
      'stage' => 'approval',
    ];
  }
  $type->setThirdPartySetting('ccr_governance', 'layer', $b['layer']);
  $type->setThirdPartySetting('ccr_governance', 'group', $b['group'] ?? '');
  $type->setThirdPartySetting('ccr_governance', 'schema_org', (string) ($b['schema_org'] ?? ''));
  $type->setThirdPartySetting('ccr_governance', 'rules', $rules);
  $type->save();

  $title = $b['title'] ?? ['label' => 'Title'];
  $override = BaseFieldOverride::loadByName('node', $bid, 'title')
    ?? BaseFieldOverride::createFromBaseFieldDefinition(\Drupal::service('entity_field.manager')->getBaseFieldDefinitions('node')['title'], $bid);
  $override->setLabel($title['label']);
  $override->setDescription($title['help'] ?? ($title['schema'] ?? '' ? "schema.org {$title['schema']}." : ''));
  if ($bid === 'f_team_role') {
    // Generated from person, role and engagement when left empty.
    $override->setRequired(FALSE);
  }
  $override->save();
}
$log(count($bundles) . ' node bundles');

// ----------------------------------------------------------------- fields
print "Fields\n";
$fieldCount = 0;
foreach ($instances as $storageKey => $byBundle) {
  [$entityType, $name] = explode('.', $storageKey, 2);
  $first = reset($byBundle);
  $driverType = $typeMap[$first['type']] ?? throw new \RuntimeException("Unknown type {$first['type']} on $name");
  $unlimited = FALSE;
  foreach ($byBundle as $bundle => $f) {
    if (($typeMap[$f['type']] ?? NULL) !== $driverType || $targetType($f) !== $targetType($first)) {
      throw new \RuntimeException("Field $name has conflicting types across bundles ($bundle).");
    }
    if (isset($f['values']) && isset($first['values']) && $allowedValues($f) !== $allowedValues($first)) {
      throw new \RuntimeException("Field $name has different allowed values across bundles ($bundle).");
    }
    $unlimited = $unlimited || (($f['card'] ?? 1) === 'unlimited');
  }

  $storageSettings = match ($driverType) {
    'string' => ['max_length' => (int) ($first['max'] ?? 255)],
    'list_string' => isset($first['values_function'])
      ? ['allowed_values' => [], 'allowed_values_function' => $valueFunctions[$first['values_function']]]
      : ['allowed_values' => $allowedValues($first)],
    'entity_reference' => ['target_type' => $targetType($first)],
    'decimal' => ['precision' => 14, 'scale' => 4],
    'datetime' => ['datetime_type' => 'date'],
    default => [],
  };

  $storage = FieldStorageConfig::loadByName($entityType, $name) ?? FieldStorageConfig::create([
    'field_name' => $name,
    'entity_type' => $entityType,
    'type' => $driverType,
  ]);
  foreach ($storageSettings as $k => $v) {
    $storage->setSetting($k, $v);
  }
  $storage->setCardinality($unlimited ? -1 : 1);
  if (!empty($first['governance']) && !empty($first['edit'])) {
    $storage->setThirdPartySetting('field_permissions', 'permission_type', 'custom');
  }
  $storage->save();

  foreach ($byBundle as $bundle => $f) {
    $field = FieldConfig::loadByName($entityType, $bundle, $name) ?? FieldConfig::create([
      'field_storage' => $storage,
      'bundle' => $bundle,
    ]);
    $layer = $entityType === 'node' ? $bundles[$bundle]['layer'] : 'taxonomy';
    $required = ($f['req'] ?? FALSE) === TRUE
      || in_array($layer, $f['req_layers'] ?? [], TRUE)
      || in_array($bundle, $f['req_bundles'] ?? [], TRUE);
    if ($name === 'field_ccr_key') {
      // Generated from the title when left empty; format, uniqueness and
      // the lock are enforced by ccr_governance.
      $required = FALSE;
    }
    $requiredForApproval = ($f['req'] ?? NULL) === 'approval'
      || in_array($layer, $f['req_layers_approval'] ?? [], TRUE)
      || in_array($bundle, $f['req_bundles_approval'] ?? [], TRUE)
      || ($name === 'field_client_naming' && in_array($bundle, $clientNaming['always'], TRUE));

    $help = $f['help'] ?? '';
    if (!empty($f['schema'])) {
      $help = trim("$help schema.org {$f['schema']}.");
    }
    $field->setLabel($f['label']);
    $field->setDescription($help ?: $f['label'] . '.');
    $field->setRequired($required);

    $settings = [];
    switch ($f['type']) {
      case 'ref':
        $settings = ['handler' => 'default:node', 'handler_settings' => [
          'target_bundles' => array_combine($f['target'], $f['target']),
          'sort' => ['field' => 'title', 'direction' => 'ASC'],
          'auto_create' => FALSE,
        ]];
        break;

      case 'term':
        $settings = ['handler' => 'ccr:taxonomy_term', 'handler_settings' => [
          'target_bundles' => array_combine($f['target'], $f['target']),
          'sort' => ['field' => 'name', 'direction' => 'ASC'],
          'auto_create' => FALSE,
        ]];
        break;

      case 'user':
        $settings = ['handler' => 'default:user', 'handler_settings' => [
          'target_bundles' => NULL,
          'filter' => ['type' => '_none'],
          'include_anonymous' => FALSE,
          'sort' => ['field' => 'name', 'direction' => 'ASC'],
          'auto_create' => FALSE,
        ]];
        break;

      case 'media':
        $settings = ['handler' => 'default:media', 'handler_settings' => [
          'target_bundles' => [$f['media'] => $f['media']],
          'auto_create' => FALSE,
        ]];
        break;

      case 'link':
        $settings = ['link_type' => 16, 'title' => 0];
        break;

      case 'boolean':
        $settings = ['on_label' => 'Yes', 'off_label' => 'No'];
        break;
    }
    foreach ($settings as $k => $v) {
      $field->setSetting($k, $v);
    }

    if (isset($f['default'])) {
      $field->setDefaultValue(array_map(fn($v) => ['value' => $v], (array) $f['default']));
    }
    if ($name === 'field_owner') {
      $field->setDefaultValueCallback('ccr_governance_default_owner');
    }

    $meta = [];
    if (in_array($f['type'], ['text'], TRUE) && !empty($f['max'])) {
      $meta['max_length'] = (int) $f['max'];
    }
    if ($unlimited && ($f['card'] ?? 1) !== 'unlimited') {
      $meta['max_values'] = 1;
    }
    if ($requiredForApproval) {
      $meta['required_for_approval'] = TRUE;
    }
    if (!empty($f['governance'])) {
      $meta['governance'] = TRUE;
    }
    if (!empty($f['schema'])) {
      $meta['schema_org'] = $f['schema'];
    }
    if (in_array($f['type'], ['ref', 'term', 'user', 'media'], TRUE)) {
      $meta['predicate'] = $f['predicate'] ?? (!empty($f['schema'])
        ? 'schema:' . $f['schema']
        : 'ccr:' . lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', preg_replace('/^field_(ref_)?/', '', $name))))));
    }
    if ($name === 'field_verified_by') {
      $meta['predicate'] = 'prov:wasAttributedTo';
    }
    if ($name === 'field_source') {
      $meta['predicate'] = 'prov:wasDerivedFrom';
    }
    if ($name === 'field_verified_on') {
      $meta['predicate'] = 'prov:generatedAtTime';
    }
    if (!empty($f['ref_filter'])) {
      $meta['ref_filter'] = ['field' => $f['ref_filter']['field'], 'values' => array_map('strval', $f['ref_filter']['values'])];
    }
    foreach (array_keys($field->getThirdPartySettings('ccr_governance')) as $k) {
      $field->unsetThirdPartySetting('ccr_governance', $k);
    }
    foreach ($meta as $k => $v) {
      $field->setThirdPartySetting('ccr_governance', $k, $v);
    }
    $field->save();
    $fieldCount++;
  }
}
$log("$fieldCount field instances on " . count($instances) . ' storages');

// ------------------------------------------------------------ form display
print "Form displays\n";
// Bundles that hold few records by design (tens, not hundreds).
$selectTargets = ['d_organization', 'd_location', 'd_market', 'd_platform', 'd_product_line', 'd_product', 'd_service', 'd_solution'];
$widgetFor = function (array $f, string $bundle, bool $unlimited) use ($bundles, $selectTargets): array {
  return match ($f['type']) {
    'string', 'integer', 'decimal' => ['type' => $f['type'] === 'string' ? 'string_textfield' : 'number', 'settings' => []],
    'text', 'long' => ['type' => 'string_textarea', 'settings' => ['rows' => $f['type'] === 'long' ? 5 : 3, 'placeholder' => '']],
    'markdown' => ['type' => 'string_textarea', 'settings' => ['rows' => 24, 'placeholder' => '']],
    'list' => ['type' => $unlimited ? 'options_buttons' : 'options_select', 'settings' => []],
    'term' => ['type' => $unlimited ? 'options_buttons' : 'options_select', 'settings' => []],
    'boolean' => ['type' => 'boolean_checkbox', 'settings' => ['display_label' => TRUE]],
    'date' => ['type' => 'datetime_default', 'settings' => []],
    'link' => ['type' => 'link_default', 'settings' => ['placeholder_url' => '', 'placeholder_title' => '']],
    'media' => ['type' => 'media_library_widget', 'settings' => ['media_types' => []]],
    'user' => ['type' => 'entity_reference_autocomplete', 'settings' => ['match_operator' => 'CONTAINS', 'match_limit' => 10, 'size' => 60, 'placeholder' => '']],
    // Spec 6 rule 4: assemblies may create fragments inline; each fragment
    // is still saved as its own node with its own workflow state.
    'ref' => (str_starts_with($bundle, 'a_') && str_starts_with($f['target'][0], 'f_'))
      ? ['type' => 'inline_entity_form_complex', 'settings' => [
        'form_mode' => 'default', 'override_labels' => FALSE, 'label_singular' => '', 'label_plural' => '',
        'allow_new' => TRUE, 'allow_existing' => TRUE, 'match_operator' => 'CONTAINS',
        'allow_duplicate' => FALSE, 'collapsible' => FALSE, 'collapsed' => FALSE, 'revision' => TRUE,
        'removed_reference' => 'keep',
      ]]
      // A single reference to a bundle with few records is a select list,
      // so editors see "Radiant Digital", not the autocomplete's
      // "Radiant Digital (12)" (the number is the node ID). Multi-value
      // references stay on autocomplete: it is the only core widget that
      // keeps their order, and assemblies store order.
      : ((!$unlimited && !array_diff($f['target'], $selectTargets))
        ? ['type' => 'options_select', 'settings' => []]
        : ['type' => 'entity_reference_autocomplete', 'settings' => ['match_operator' => 'CONTAINS', 'match_limit' => 10, 'size' => 60, 'placeholder' => '']]),
  };
};

$buildDisplay = function (string $entityType, string $bundle, array $fieldDefs, array $titleComponent) use ($widgetFor, $instances) {
  $display = EntityFormDisplay::load("$entityType.$bundle.default")
    ?? EntityFormDisplay::create(['targetEntityType' => $entityType, 'bundle' => $bundle, 'mode' => 'default', 'status' => TRUE]);
  foreach (array_keys($display->getComponents()) as $c) {
    $display->removeComponent($c);
  }
  $core = $refs = $governance = [];
  $weight = 0;
  $display->setComponent($titleComponent[0], ['type' => $titleComponent[1], 'weight' => $weight++, 'region' => 'content', 'settings' => ['size' => 60, 'placeholder' => '']]);
  $core[] = $titleComponent[0];
  foreach ($fieldDefs as $name => $f) {
    $unlimited = FALSE;
    foreach ($instances["$entityType.$name"] as $inst) {
      $unlimited = $unlimited || (($inst['card'] ?? 1) === 'unlimited');
    }
    $unlimited = $unlimited && (($f['card'] ?? 1) === 'unlimited');
    $w = $widgetFor($f, $bundle, $unlimited);
    $display->setComponent($name, ['type' => $w['type'], 'settings' => $w['settings'], 'weight' => $weight++, 'region' => 'content', 'third_party_settings' => []]);
    if (!empty($f['governance']) || $name === 'field_ccr_key') {
      $governance[] = $name;
    }
    elseif (in_array($f['type'], ['ref', 'term', 'media', 'user'], TRUE)) {
      $refs[] = $name;
    }
    else {
      $core[] = $name;
    }
  }
  if ($entityType === 'node') {
    $display->setComponent('moderation_state', ['type' => 'moderation_state_default', 'weight' => 100, 'region' => 'content', 'settings' => [], 'third_party_settings' => []]);
  }
  $tab = fn(string $label, array $children, int $w) => [
    'children' => $children,
    'label' => $label,
    'region' => 'content',
    'parent_name' => 'group_tabs',
    'weight' => $w,
    'format_type' => 'tab',
    'format_settings' => ['classes' => '', 'show_empty_fields' => FALSE, 'id' => '', 'formatter' => $w === 1 ? 'open' : 'closed', 'description' => '', 'required_fields' => TRUE],
  ];
  $groups = ['group_core' => $tab('Core', $core, 1)];
  if ($refs) {
    $groups['group_references'] = $tab('References', $refs, 2);
  }
  $groups['group_governance'] = $tab('Governance', $governance, 3);
  $display->setThirdPartySetting('field_group', 'group_tabs', [
    'children' => array_keys($groups),
    'label' => 'Tabs',
    'region' => 'content',
    'parent_name' => '',
    'weight' => -10,
    'format_type' => 'tabs',
    'format_settings' => ['classes' => '', 'show_empty_fields' => FALSE, 'id' => '', 'direction' => 'horizontal', 'width_breakpoint' => 640],
  ]);
  foreach ($groups as $gid => $g) {
    $display->setThirdPartySetting('field_group', $gid, $g);
  }
  $display->save();
};

foreach ($bundles as $bid => $b) {
  $defs = [];
  foreach ($b['fields'] as $name => $f) {
    $defs[$name] = ($b['overrides'][$name] ?? []) + $f;
  }
  foreach ($gov['fields'] as $name => $f) {
    $defs[$name] = ($b['overrides'][$name] ?? []) + $f + ['governance' => TRUE];
  }
  $buildDisplay('node', $bid, $defs, ['title', 'string_textfield']);
}
foreach ($taxonomy['vocabularies'] as $vid => $v) {
  $buildDisplay('taxonomy_term', $vid, $taxonomy['term_fields'], ['name', 'string_textfield']);
}
$log('form displays with Core / References / Governance tabs');

// --------------------------------------------------------------- workflow
print "Workflow\n";
$wm = $workflowModel['workflow'];
$workflow = Workflow::load($wm['id']) ?? Workflow::create([
  'id' => $wm['id'],
  'label' => $wm['label'],
  'type' => 'content_moderation',
]);
$type = $workflow->getTypePlugin();
$config = $type->getConfiguration();
$config['states'] = [];
foreach ($wm['states'] as $sid => $s) {
  $config['states'][$sid] = ['label' => $s['label'], 'published' => $s['published'], 'default_revision' => $s['default_revision'], 'weight' => $s['weight']];
}
$config['transitions'] = [];
$tw = 0;
foreach ($wm['transitions'] as $tid => $t) {
  $config['transitions'][$tid] = ['label' => $t['label'], 'from' => $t['from'], 'to' => $t['to'], 'weight' => $tw++];
}
$config['entity_types'] = ['node' => array_keys($bundles)];
$config['default_moderation_state'] = $wm['default_state'];
$type->setConfiguration($config);
$workflow->set('label', $wm['label']);
$workflow->save();
$log(count($wm['states']) . ' states, ' . count($wm['transitions']) . ' transitions on ' . count($bundles) . ' bundles');

// ------------------------------------------------------------ permissions
print "Permissions\n";
$layerOf = fn(string $bid) => $bundles[$bid]['layer'];
$grants = [];
foreach ($workflowModel['roles'] as $rid => $r) {
  if (!empty($r['is_admin'])) {
    continue;
  }
  $p = ['access content', 'view own unpublished content', 'view latest version', 'view any unpublished content', 'access administration pages', 'access toolbar', 'view the administration theme', 'access content overview', 'access media overview', 'access taxonomy overview'];
  if (!empty($r['service'])) {
    $p = array_merge(['access content'], $r['permissions'] ?? []);
  }
  foreach ($bundles as $bid => $b) {
    if (!in_array($b['layer'], $r['edit_layers'] ?? [], TRUE)) {
      continue;
    }
    if (empty($r['no_create'])) {
      $p[] = "create $bid content";
    }
    $p[] = "edit any $bid content";
    $p[] = "view $bid revisions";
    $p[] = "revert $bid revisions";
  }
  if (!empty($r['edit_layers'])) {
    $p[] = 'create media';
    $p[] = 'update any media';
    $p[] = 'view all media revisions';
  }
  if (!empty($r['terms'])) {
    foreach (array_keys($taxonomy['vocabularies']) as $vid) {
      $p[] = "create terms in $vid";
      $p[] = "edit terms in $vid";
    }
  }
  foreach ($wm['transitions'] as $tid => $t) {
    if (in_array($rid, $t['roles'], TRUE)) {
      $p[] = "use {$wm['id']} transition $tid";
    }
  }
  // Field permissions: everyone with access may view governance fields;
  // create/edit follow the "Who edits" column of spec 7.
  foreach ($gov['fields'] as $name => $f) {
    if (empty($f['edit'])) {
      continue;
    }
    $p[] = "view $name";
    if (in_array($rid, $f['edit'], TRUE)) {
      $p[] = "edit $name";
      $p[] = "create $name";
    }
    if (in_array($rid, $f['create'] ?? [], TRUE)) {
      $p[] = "create $name";
    }
  }
  $grants[$rid] = array_values(array_unique($p));
}
$permissionHandler = \Drupal::service('user.permissions');
$known = array_keys($permissionHandler->getPermissions());
foreach ($grants as $rid => $perms) {
  $role = Role::load($rid);
  foreach ($role->getPermissions() as $existing) {
    $role->revokePermission($existing);
  }
  $unknown = array_diff($perms, $known);
  if ($unknown) {
    $log("$rid: unknown permissions skipped: " . implode(', ', $unknown));
  }
  foreach (array_intersect($perms, $known) as $perm) {
    $role->grantPermission($perm);
  }
  $role->save();
}
$log(count($grants) . ' roles granted');

// ---------------------------------------------------------------- JSON:API
print "JSON:API\n";
\Drupal::configFactory()->getEditable('jsonapi.settings')->set('read_only', TRUE)->save();
\Drupal::configFactory()->getEditable('jsonapi_extras.settings')
  ->set('path_prefix', 'jsonapi')
  ->set('default_disabled', TRUE)
  ->set('include_count', TRUE)
  ->save();
$resourceStorage = \Drupal::entityTypeManager()->getStorage('jsonapi_resource_config');
$resources = [];
$publicName = fn(string $name) => preg_replace('/^field_/', '', $name);
foreach ($bundles as $bid => $b) {
  $fields = [];
  foreach (array_merge(array_keys($gov['fields']), array_keys($b['fields'])) as $name) {
    $fields[$name] = ['fieldName' => $name, 'publicName' => $publicName($name), 'enhancer' => ['id' => ''], 'disabled' => $name === 'field_governance_notes'];
  }
  foreach (['revision_log', 'revision_uid', 'uid', 'promote', 'sticky', 'path'] as $hidden) {
    $fields[$hidden] = ['fieldName' => $hidden, 'publicName' => $hidden, 'enhancer' => ['id' => ''], 'disabled' => TRUE];
  }
  $resources["node--$bid"] = ['path' => "ccr/{$b['layer']}/" . substr($bid, 2), 'fields' => $fields];
}
foreach (array_keys($taxonomy['vocabularies']) as $vid) {
  $fields = [];
  foreach (array_keys($taxonomy['term_fields']) as $name) {
    $fields[$name] = ['fieldName' => $name, 'publicName' => $publicName($name), 'enhancer' => ['id' => ''], 'disabled' => FALSE];
  }
  $resources["taxonomy_term--$vid"] = ['path' => 'ccr/taxonomy/' . substr($vid, 2), 'fields' => $fields];
}
foreach (['media--image' => 'ccr/media/image', 'media--document' => 'ccr/media/document', 'file--file' => 'ccr/media/file'] as $id => $path) {
  $resources[$id] = ['path' => $path, 'fields' => []];
}
foreach ($resources as $id => $r) {
  $resource = $resourceStorage->load($id) ?? $resourceStorage->create(['id' => $id]);
  $resource->set('disabled', FALSE);
  $resource->set('path', $r['path']);
  $resource->set('resourceType', $r['path']);
  $resource->set('resourceFields', $r['fields']);
  $resource->save();
}
$log(count($resources) . ' JSON:API resources at /jsonapi/ccr/<layer>/<name>; everything else disabled; read-only');

// ------------------------------------------------------------ Search API
print "Search API\n";
$serverStorage = \Drupal::entityTypeManager()->getStorage('search_api_server');
$server = $serverStorage->load('ccr_db') ?? $serverStorage->create([
  'id' => 'ccr_db',
  'name' => 'CCR database',
  'backend' => 'search_api_db',
  'backend_config' => ['database' => 'default:default', 'min_chars' => 3, 'matching' => 'words', 'phrase' => 'bigram'],
]);
$server->save();

$indexedBundles = array_values(array_filter(array_keys($bundles), fn($b) => in_array($bundles[$b]['layer'], ['domain', 'fragment', 'assembly'], TRUE)));
$fieldSettings = [
  'title' => ['label' => 'Title', 'datasource_id' => 'entity:node', 'property_path' => 'title', 'type' => 'text', 'boost' => 5.0, 'dependencies' => ['module' => ['node']]],
  'type' => ['label' => 'Bundle', 'datasource_id' => 'entity:node', 'property_path' => 'type', 'type' => 'string', 'dependencies' => ['module' => ['node']]],
];
$textFields = [];
foreach ($indexedBundles as $bid) {
  foreach ($bundles[$bid]['fields'] as $name => $f) {
    if (in_array($f['type'], ['text', 'long'], TRUE) || ($f['type'] === 'string' && ($f['card'] ?? 1) === 'unlimited' && in_array($name, ['field_key_points', 'field_goals', 'field_pains', 'field_name_history'], TRUE))) {
      $textFields[$name] = $f['label'];
    }
  }
}
foreach ($textFields as $name => $label) {
  $fieldSettings[$name] = ['label' => $label, 'datasource_id' => 'entity:node', 'property_path' => $name, 'type' => 'text', 'dependencies' => ['config' => ["field.storage.node.$name"]]];
}
// Governance metadata, so queries can filter in the index (spec 15, rule 3).
foreach (['field_ccr_key' => 'string', 'field_usage_rights' => 'string', 'field_allowed_channels' => 'integer', 'field_sensitivity' => 'string', 'field_ai_use' => 'string', 'field_owning_org' => 'integer', 'field_review_by' => 'date', 'field_effective_from' => 'date', 'field_effective_until' => 'date'] as $name => $t) {
  $fieldSettings[$name] = ['label' => $name, 'datasource_id' => 'entity:node', 'property_path' => $name, 'type' => $t, 'dependencies' => ['config' => ["field.storage.node.$name"]]];
}
$indexStorage = \Drupal::entityTypeManager()->getStorage('search_api_index');
$index = $indexStorage->load('ccr_keyword') ?? $indexStorage->create(['id' => 'ccr_keyword']);
$index->set('name', 'CCR keyword');
$index->set('description', 'Keyword index over approved revisions of d_, f_ and a_ bundles (spec 15). Governance notes are never indexed.');
$index->set('server', 'ccr_db');
$index->set('read_only', FALSE);
$index->set('options', ['index_directly' => TRUE, 'cron_limit' => 50, 'track_changes_in_references' => TRUE]);
$index->set('datasource_settings', ['entity:node' => ['bundles' => ['default' => FALSE, 'selected' => $indexedBundles], 'languages' => ['default' => TRUE, 'selected' => []]]]);
$index->set('tracker_settings', ['default' => ['indexing_order' => 'fifo']]);
$index->set('field_settings', $fieldSettings);
$index->set('processor_settings', [
  'ccr_approved_only' => ['weights' => ['alter_items' => 0]],
  'ignorecase' => ['weights' => ['preprocess_index' => -20, 'preprocess_query' => -20], 'all_fields' => TRUE, 'fields' => array_keys($textFields) + ['title']],
  'add_url' => [],
  'aggregated_field' => [],
  'language_with_fallback' => [],
  'rendered_item' => [],
  'entity_type' => [],
]);
$index->save();
$log('index ccr_keyword on server ccr_db: ' . count($indexedBundles) . ' bundles, ' . count($fieldSettings) . ' fields');

// ---------------------------------------------------------- OAuth scopes
print "OAuth scopes\n";
$scopeStorage = \Drupal::entityTypeManager()->getStorage('oauth2_scope');
$grantAll = [
  'authorization_code' => ['status' => TRUE, 'description' => ''],
  'client_credentials' => ['status' => TRUE, 'description' => ''],
  'refresh_token' => ['status' => TRUE, 'description' => ''],
];
$scopes = [
  'ccr_read' => ['ccr:read', 'Read approved CCR content through MCP and JSON:API.', 'role', ['role' => 'ccr_rendering_service']],
  'ccr_generator' => ['ccr:generate', 'Generate deliverables in Claude Desktop: read approved content and skills, write renditions.', 'role', ['role' => 'ccr_generator']],
  'ccr_rendition_write' => ['ccr:rendition:write', 'Write rendition records.', 'permission', ['permission' => 'create ccr_rendition']],
  'ccr_restricted' => ['ccr:restricted', 'Read records with restricted sensitivity. Federal deliverables only.', 'permission', ['permission' => 'access ccr restricted content']],
  'ccr_facts_write' => ['ccr:facts:write', 'Change facts through ccr_propose_fact_update and ccr_apply_fact_update, with a source, and approve the change.', 'role', ['role' => 'ccr_fact_editor']],
  'ccr_read_public' => ['ccr:read:public', 'Read approved content with public usage rights only.', 'role', ['role' => 'ccr_channel_reader']],
];
foreach ($scopes as $id => [$name, $description, $granularity, $granularityConfig]) {
  $scope = $scopeStorage->load($id) ?? $scopeStorage->create(['id' => $id]);
  $scope->set('name', $name);
  $scope->set('description', $description);
  $scope->set('grant_types', $grantAll);
  $scope->set('umbrella', FALSE);
  $scope->set('granularity_id', $granularity);
  $scope->set('granularity_configuration', $granularityConfig);
  $scope->save();
}
$log(count($scopes) . ' scopes');

// -------------------------------------------------------------------- MCP
if (\Drupal::moduleHandler()->moduleExists('ccr_mcp')) {
  print "MCP\n";
  // Spec 15: expose only the ccr_mcp tools; disable generic entity tools.
  $mcp = \Drupal::configFactory()->getEditable('mcp.settings');
  $plugins = [];
  foreach (array_keys(\Drupal::service('plugin.manager.mcp')->getDefinitions()) as $pid) {
    $plugins[$pid] = [
      'enabled' => $pid === 'ccr',
      'roles' => $pid === 'ccr' ? ['ccr_rendering_service', 'ccr_generator', 'ccr_fact_editor'] : [],
      'config' => [],
      'tools' => [],
    ];
  }
  $mcp->set('plugins', $plugins)->save();
  $log('only the ccr plugin is enabled');
}

print "Done.\n";

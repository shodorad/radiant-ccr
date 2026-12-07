<?php

/**
 * @file
 * Builds the website CMS content model.
 *
 * Usage: ddev drush php:script scripts/build-model.php
 *
 * A plain headless CMS for the radiant.digital home page. It holds published
 * page content only. Content is generated from the CCR and written here
 * through JSON:API by the `publisher` user; the front end reads it
 * anonymously. Every type carries the CCR key and revision its content came
 * from. Idempotent: running it twice changes nothing.
 */

declare(strict_types=1);

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;

$S = fn(string $label, int $max = 255, int $card = 1) => ['type' => 'string', 'label' => $label, 'max' => $max, 'card' => $card];
$T = fn(string $label) => ['type' => 'string_long', 'label' => $label, 'card' => 1];
$R = fn(string $label, string $target) => ['type' => 'entity_reference', 'label' => $label, 'target' => $target, 'card' => -1];

// Where the content came from. On every type.
$provenance = [
  'field_ccr_key' => $S('CCR key'),
  'field_ccr_revision' => ['type' => 'integer', 'label' => 'CCR revision', 'card' => 1],
];

$types = [
  'leader' => ['label' => 'Leader', 'fields' => [
    'field_job_title' => $S('Job title'),
    'field_leader_group' => ['type' => 'list_string', 'label' => 'Group', 'card' => 1, 'values' => [
      'executive' => 'Executive Leaders',
      'senior' => 'Senior & Business Leaders',
      'practice' => 'Practice Leaders',
    ]],
  ]],
  'solution' => ['label' => 'Solution', 'fields' => [
    'field_summary' => $S('Summary'),
    'field_link_label' => $S('Link label'),
    'field_link_target' => $S('Link target'),
    'field_placeholder' => ['type' => 'boolean', 'label' => 'Placeholder', 'card' => 1],
  ]],
  'service' => ['label' => 'Service', 'fields' => [
    'field_summary' => $S('Summary'),
  ]],
  'market' => ['label' => 'Market', 'fields' => [
    'field_segments' => $S('Segments', 255, -1),
  ]],
  'use_case' => ['label' => 'Use case', 'fields' => [
    'field_market_name' => $S('Market'),
    'field_summary' => $S('Summary'),
  ]],
  'home_page' => ['label' => 'Home page', 'fields' => [
    'field_meta_title' => $S('Title tag'),
    'field_meta_description' => $S('Meta description'),
    'field_eyebrow' => $S('Eyebrow'),
    'field_headline' => $S('Headline'),
    'field_summary_line' => $S('Summary line'),
    'field_stat_value' => $S('Statistic value'),
    'field_stat_label' => $S('Statistic label'),
    'field_stat_qualifier' => $S('Statistic qualifier'),
    'field_stat_source' => $S('Statistic source link', 2048),
    'field_clients' => $S('Clients', 255, -1),
    'field_solutions_heading' => $S('Solutions heading'),
    'field_solutions_text' => $T('Solutions paragraph'),
    'field_solutions' => $R('Solutions', 'solution'),
    'field_enablers_line' => $S('Enablers line'),
    'field_services' => $R('Services', 'service'),
    'field_markets_heading' => $S('Markets heading'),
    'field_markets_text' => $T('Markets paragraph'),
    'field_markets' => $R('Markets', 'market'),
    'field_use_cases_heading' => $S('Use cases heading'),
    'field_use_cases_text' => $T('Use cases paragraph'),
    'field_use_cases' => $R('Use cases', 'use_case'),
    'field_leadership_heading' => $S('Leadership heading'),
    'field_leadership_text' => $T('Leadership paragraph'),
    'field_leaders' => $R('Leaders', 'leader'),
    'field_careers_heading' => $S('Careers heading'),
    'field_careers_text' => $T('Careers paragraph'),
    'field_closing' => $S('Closing call to action'),
    'field_address' => $S('Address'),
    'field_ccr_sources' => $S('CCR sources', 255, -1),
    'field_omitted' => $S('Sections left out', 1024, -1),
    'field_published_note' => $T('Publish notes'),
    // Added 2 Dec 2026. What the publish server knows for itself: the
    // recipe the page was written to, the order of the body sections, the
    // result of each check it ran, and the MCP client that asked. The model
    // name is as the model reported it.
    'field_recipe' => $S('Render recipe (key | revision | version)'),
    'field_section_order' => $S('Section order', 255, -1),
    'field_checks' => $S('Checks (id | status | detail)', 1024, -1),
    'field_published_by' => $S('Published by (MCP client)'),
    'field_generated_by' => $S('Model, as reported by the model'),
  ]],
];

// ---------------------------------------------------------------- modules
\Drupal::service('module_installer')->install([
  'node', 'field', 'field_ui', 'text', 'options', 'link', 'user', 'menu_ui',
  'serialization', 'jsonapi', 'basic_auth', 'views', 'views_ui', 'toolbar', 'dblog',
]);
\Drupal::service('theme_installer')->install(['claro']);
\Drupal::configFactory()->getEditable('system.theme')->set('default', 'claro')->set('admin', 'claro')->save();
\Drupal::configFactory()->getEditable('node.settings')->set('use_admin_theme', TRUE)->save();
\Drupal::configFactory()->getEditable('system.site')->set('page.front', '/user/login')->save();
// JSON:API accepts writes; only the publisher role may make them.
\Drupal::configFactory()->getEditable('jsonapi.settings')->set('read_only', FALSE)->save();

// ------------------------------------------------------------------ types
$fieldCount = 0;
foreach ($types as $bundle => $def) {
  $type = NodeType::load($bundle) ?? NodeType::create(['type' => $bundle, 'name' => $def['label']]);
  $type->set('name', $def['label']);
  $type->set('new_revision', TRUE);
  $type->setDisplaySubmitted(FALSE);
  $type->save();

  $form = \Drupal::service('entity_display.repository')->getFormDisplay('node', $bundle);
  $view = \Drupal::service('entity_display.repository')->getViewDisplay('node', $bundle);
  $weight = 1;
  foreach ($def['fields'] + $provenance as $name => $f) {
    $storage = FieldStorageConfig::loadByName('node', $name);
    if (!$storage) {
      $settings = match ($f['type']) {
        'string' => ['max_length' => $f['max']],
        'entity_reference' => ['target_type' => 'node'],
        'list_string' => ['allowed_values' => $f['values']],
        default => [],
      };
      $storage = FieldStorageConfig::create([
        'field_name' => $name, 'entity_type' => 'node', 'type' => $f['type'],
        // Shared storages (summary, CCR key) are single-value everywhere.
        'cardinality' => $f['card'], 'settings' => $settings,
      ]);
      $storage->save();
    }
    $field = FieldConfig::loadByName('node', $bundle, $name)
      ?? FieldConfig::create(['field_storage' => $storage, 'bundle' => $bundle]);
    $field->setLabel($f['label']);
    if ($f['type'] === 'entity_reference') {
      $field->setSetting('handler', 'default:node');
      $field->setSetting('handler_settings', ['target_bundles' => [$f['target'] => $f['target']]]);
    }
    $field->save();
    $fieldCount++;

    $widget = match ($f['type']) {
      'string' => 'string_textfield',
      'string_long' => 'string_textarea',
      'integer' => 'number',
      'boolean' => 'boolean_checkbox',
      'list_string' => 'options_select',
      'entity_reference' => 'entity_reference_autocomplete',
    };
    $form->setComponent($name, ['type' => $widget, 'weight' => $weight]);
    $view->setComponent($name, ['label' => 'inline', 'weight' => $weight]);
    $weight++;
  }
  $form->save();
  $view->save();
}
print "  " . count($types) . " content types, $fieldCount fields\n";

// ------------------------------------------------------------ permissions
// Anyone may read published content. Nothing else is open.
$anonymous = Role::load('anonymous');
$anonymous->grantPermission('access content');
$anonymous->save();
$authenticated = Role::load('authenticated');
$authenticated->grantPermission('access content');
$authenticated->save();

$publisher = Role::load('publisher') ?? Role::create(['id' => 'publisher', 'label' => 'Publisher']);
foreach (array_keys($types) as $bundle) {
  $publisher->grantPermission("create $bundle content");
  $publisher->grantPermission("edit any $bundle content");
  $publisher->grantPermission("delete any $bundle content");
}
$publisher->grantPermission('view own unpublished content');
$publisher->save();

// The publisher account. Its password comes from the environment, so no
// secret is stored in the repository.
$pass = getenv('SITE_PUBLISHER_PASS') ?: NULL;
$account = user_load_by_name('publisher');
if (!$account) {
  $account = User::create(['name' => 'publisher', 'mail' => 'publisher@radiant-site.ddev.site', 'status' => 1]);
  $account->addRole('publisher');
  $account->setPassword($pass ?? bin2hex(random_bytes(16)));
  $account->save();
  print "  created user publisher" . ($pass ? '' : ' with a random password; set one with SITE_PUBLISHER_PASS') . "\n";
}
elseif ($pass) {
  $account->setPassword($pass);
  $account->save();
  print "  updated the publisher password\n";
}
print "Done.\n";

<?php

declare(strict_types=1);

namespace Drupal\Tests\ccr_governance\Kernel;

use Drupal\ccr_governance\GovernanceContext;
use Drupal\Core\Config\FileStorage;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;

/**
 * Loads the real CCR model from recipes/ccr_model/config for a set of bundles.
 *
 * Tests run against the exported model, not a hand-built copy, so a change
 * to model/*.yml that breaks governance fails here.
 */
abstract class CcrKernelTestBase extends KernelTestBase {

  use UserCreationTrait;

  protected static $modules = [
    'system', 'user', 'field', 'text', 'options', 'datetime', 'link', 'file', 'image', 'media',
    'node', 'taxonomy', 'filter', 'workflows', 'content_moderation', 'field_permissions',
    'search_api', 'migrate', 'migrate_plus', 'entity_reference_integrity', 'entity_reference_integrity_enforce',
    'ccr_governance', 'ccr_api',
  ];

  /**
   * Bundles to load from the recipe.
   */
  protected const BUNDLES = [
    'd_organization', 'd_location', 'd_client', 'd_market', 'd_product_line', 'd_product', 'd_platform',
    'd_persona', 'd_service', 'd_contract_vehicle', 'd_credential',
    'f_message', 'f_claim', 'f_metric', 'f_engagement',
    'a_company_overview',
    'g_brand_voice', 'g_channel_spec', 'g_guardrail', 'g_render_recipe', 'g_skill',
  ];

  protected int $org;

  protected array $channels = [];

  protected UserInterface $service;

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('media');
    $this->installEntitySchema('file');
    $this->installEntitySchema('content_moderation_state');
    $this->installEntitySchema('ccr_rendition');
    $this->installSchema('ccr_governance', ['ccr_governance_refusal']);
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'node', 'filter', 'ccr_governance', 'ccr_api']);
    $this->installModel(static::BUNDLES);
    $this->config('entity_reference_integrity_enforce.settings')
      ->set('enabled_entity_type_ids', ['node' => 'node', 'taxonomy_term' => 'taxonomy_term'])
      ->save();

    // uid 1 is created first so test users never get the super user bypass.
    User::create(['name' => 'admin', 'status' => 1])->save();
    Role::create(['id' => 'svc', 'label' => 'Service'])
      ->grantPermission('access content')
      ->grantPermission('access ccr content')
      ->grantPermission('create ccr_rendition')
      ->save();
    $this->service = User::create(['name' => 'svc', 'status' => 1, 'roles' => ['svc']]);
    $this->service->save();
    $this->setCurrentUser($this->service);

    foreach (['sales-deck', 'ai-website', 'product-website'] as $slug) {
      $term = Term::create(['vid' => 't_channel', 'name' => $slug, 'field_ccr_key' => "channel.$slug"]);
      $term->save();
      $this->channels[$slug] = (int) $term->id();
    }
    $this->org = $this->record('d_organization', 'Radiant Digital', ['field_org_type' => 'parent'], key: 'organization.radiant-digital');
  }

  /**
   * Creates config entities from the recipe for the given bundles.
   */
  protected function installModel(array $bundles): void {
    $source = new FileStorage(dirname(DRUPAL_ROOT) . '/recipes/ccr_model/config');
    $etm = $this->container->get('entity_type.manager');
    $create = function (string $entityType, string $name) use ($source, $etm): void {
      $data = $source->read($name);
      $this->assertNotFalse($data, "Recipe config $name exists");
      $etm->getStorage($entityType)->createFromStorageRecord($data)->save();
    };
    foreach ($source->listAll('taxonomy.vocabulary.') as $name) {
      $create('taxonomy_vocabulary', $name);
    }
    foreach ($bundles as $bundle) {
      $create('node_type', "node.type.$bundle");
    }
    $storages = [];
    $fields = [];
    foreach ($bundles as $bundle) {
      foreach ($source->listAll("field.field.node.$bundle.") as $name) {
        $fields[] = $name;
        $storages['field.storage.node.' . substr($name, strlen("field.field.node.$bundle."))] = TRUE;
      }
      if ($source->exists("core.base_field_override.node.$bundle.title")) {
        $create('base_field_override', "core.base_field_override.node.$bundle.title");
      }
    }
    foreach ($source->listAll('field.field.taxonomy_term.') as $name) {
      $fields[] = $name;
      $storages['field.storage.taxonomy_term.' . substr($name, strrpos($name, '.') + 1)] = TRUE;
    }
    foreach (array_keys($storages) as $name) {
      $create('field_storage_config', $name);
    }
    foreach ($fields as $name) {
      $create('field_config', $name);
    }
    $workflow = $source->read('workflows.workflow.ccr_editorial');
    $workflow['type_settings']['entity_types']['node'] = array_values(array_intersect($workflow['type_settings']['entity_types']['node'], $bundles));
    $etm->getStorage('workflow')->createFromStorageRecord($workflow)->save();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
  }

  /**
   * Creates a record that passes every test for sales-deck / sales.
   */
  protected function record(string $bundle, string $title, array $values = [], string $state = 'approved', ?string $key = NULL): int {
    $node = $this->container->get('entity_type.manager')->getStorage('node')->create($values + [
      'type' => $bundle,
      'title' => $title,
      'field_ccr_key' => $key,
      'field_owning_org' => $this->org ?? NULL,
      'field_owner' => 1,
      'field_ai_use' => 'allowed',
      'field_sensitivity' => 'internal',
      'field_usage_rights' => ['internal', 'sales'],
      'field_allowed_channels' => [$this->channels['sales-deck']],
      'field_review_by' => date('Y-m-d', strtotime('+3 months')),
      'moderation_state' => $state,
    ]);
    $node->save();
    return (int) $node->id();
  }

  protected function load(int $nid): NodeInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([$nid]);
    return $storage->load($nid);
  }

  protected function context(): GovernanceContext {
    return $this->container->get('ccr_governance.context');
  }

  protected function openContext(string $channel = 'sales-deck', string $use = 'sales'): void {
    $this->context()->open('test', $channel, $use);
  }

  /**
   * IDs a governed entity query returns for a bundle (the query layer).
   */
  protected function queryIds(string $bundle): array {
    return array_map('intval', array_values($this->container->get('entity_type.manager')->getStorage('node')->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', $bundle)
      ->execute()));
  }

  protected function failedTest(int $nid): ?string {
    return $this->container->get('ccr_governance.retrievability')->test($this->load($nid));
  }

}

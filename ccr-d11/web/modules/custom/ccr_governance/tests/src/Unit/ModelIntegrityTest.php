<?php

declare(strict_types=1);

namespace Drupal\Tests\ccr_governance\Unit;

use Drupal\Core\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The exported recipe against the spec 20 content model checklist.
 *
 * Reads recipes/ccr_model directly, so it runs in a second with no database.
 */
#[Group('ccr')]
final class ModelIntegrityTest extends UnitTestCase {

  private const RANK = ['t' => 0, 'd' => 1, 'f' => 2, 'a' => 3, 'g' => 4];

  private string $dir;

  protected function setUp(): void {
    parent::setUp();
    $this->dir = dirname(__DIR__, 7) . '/recipes/ccr_model';
    $this->assertDirectoryExists($this->dir . '/config');
  }

  private function config(string $prefix): array {
    $out = [];
    foreach (glob("{$this->dir}/config/$prefix*.yml") as $file) {
      $out[basename($file, '.yml')] = Yaml::decode(file_get_contents($file));
    }
    return $out;
  }

  public function testBundleCountsPerLayer(): void {
    $counts = ['d' => 0, 'f' => 0, 'a' => 0, 'g' => 0];
    foreach ($this->config('node.type.') as $type) {
      $counts[$type['type'][0]]++;
      $this->assertSame(['d' => 'domain', 'f' => 'fragment', 'a' => 'assembly', 'g' => 'generation'][$type['type'][0]], $type['third_party_settings']['ccr_governance']['layer']);
    }
    // Spec 20 lists 6 assembly bundles. a_home_page is the seventh, added
    // 30 Nov 2026 (docs/build-notes.md, departure 15).
    $this->assertSame(['d' => 19, 'f' => 11, 'a' => 7, 'g' => 5], $counts, 'Spec 20 (18 domain, 11 fragment, 6 assembly, 5 generation bundles) plus d_sub_market and a_home_page');
  }

  public function testEveryBundleCarriesTheFullGovernanceFieldSet(): void {
    $governance = ['field_ccr_key', 'field_owning_org', 'field_owner', 'field_source_type', 'field_source', 'field_source_file', 'field_verified_by', 'field_verified_on', 'field_confidence', 'field_review_by', 'field_effective_from', 'field_effective_until', 'field_usage_rights', 'field_allowed_channels', 'field_client_naming', 'field_sensitivity', 'field_ai_use', 'field_governance_notes'];
    $this->assertCount(18, $governance);
    foreach (array_keys($this->config('node.type.')) as $name) {
      $bundle = substr($name, strlen('node.type.'));
      foreach ($governance as $field) {
        $this->assertFileExists("{$this->dir}/config/field.field.node.$bundle.$field.yml", "$bundle has $field");
      }
    }
  }

  public function testNoReferencePointsUpward(): void {
    $checked = 0;
    foreach ($this->config('field.field.') as $name => $field) {
      if ($field['field_type'] !== 'entity_reference' || !in_array($field['settings']['handler'] ?? '', ['default:node', 'ccr:taxonomy_term'], TRUE)) {
        continue;
      }
      $sourceLayer = $field['entity_type'] === 'taxonomy_term' ? 't' : $field['bundle'][0];
      $targets = $field['settings']['handler_settings']['target_bundles'] ?? [];
      $this->assertNotEmpty($targets, "$name targets specific bundles, never any bundle");
      foreach ($targets as $target) {
        if ($field['entity_type'] === 'taxonomy_term' && $field['field_name'] === 'field_ref_linked_entity') {
          // SKOS link from a term to its matching d_market or d_persona.
          continue;
        }
        $this->assertLessThanOrEqual(self::RANK[$sourceLayer], self::RANK[$target[0]], "$name: $sourceLayer -> $target points upward");
        $checked++;
      }
    }
    $this->assertGreaterThan(200, $checked);
  }

  public function testVocabulariesAndSkosFields(): void {
    $vocabularies = $this->config('taxonomy.vocabulary.');
    $this->assertCount(12, $vocabularies, 'Spec 20: all 12 vocabularies');
    foreach (array_keys($vocabularies) as $name) {
      $vid = substr($name, strlen('taxonomy.vocabulary.'));
      foreach (['field_alt_labels', 'field_definition', 'field_exact_match', 'field_ref_linked_entity', 'field_deprecated', 'field_ccr_key'] as $field) {
        $this->assertFileExists("{$this->dir}/config/field.field.taxonomy_term.$vid.$field.yml");
      }
    }
  }

  public function testWorkflowStatesAndRetrievableState(): void {
    $workflow = Yaml::decode(file_get_contents("{$this->dir}/config/workflows.workflow.ccr_editorial.yml"));
    $states = $workflow['type_settings']['states'];
    $ids = array_keys($states);
    sort($ids);
    $this->assertSame(['approved', 'draft', 'in_review', 'needs_refresh', 'retired'], $ids);
    $this->assertTrue($states['approved']['published']);
    // 19 domain, 11 fragment, 7 assembly and 5 generation bundles.
    $this->assertCount(42, $workflow['type_settings']['entity_types']['node']);
  }

  public function testNoPageLayerModulesAreInstalled(): void {
    $recipe = Yaml::decode(file_get_contents("{$this->dir}/recipe.yml"));
    foreach (['paragraphs', 'layout_builder', 'canvas', 'pathauto', 'metatag', 'olivero'] as $forbidden) {
      $this->assertNotContains($forbidden, $recipe['install'], "Spec 5: $forbidden must not be installed");
    }
    $this->assertTrue($recipe['config']['actions']['jsonapi.settings']['simpleConfigUpdate']['read_only']);
    $this->assertTrue($recipe['config']['actions']['jsonapi_extras.settings']['simpleConfigUpdate']['default_disabled']);
  }

  public function testJsonApiResourcePaths(): void {
    foreach ($this->config('jsonapi_extras.jsonapi_resource_config.node--') as $resource) {
      $this->assertMatchesRegularExpression('#^ccr/(domain|fragment|assembly|generation)/[a-z_]+$#', $resource['path']);
      $this->assertTrue($resource['resourceFields']['field_governance_notes']['disabled']);
    }
  }

}

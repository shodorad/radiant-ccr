<?php

declare(strict_types=1);

namespace Drupal\Tests\ccr_api\Kernel;

use Drupal\Core\Entity\EntityStorageException;
use Drupal\Tests\ccr_governance\Kernel\CcrKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Context bundles, claims and the rendition log (spec 14, 20).
 */
#[Group('ccr')]
#[RunTestsInSeparateProcesses]
final class ContextBundleTest extends CcrKernelTestBase {

  private int $theme;

  private int $persona;

  private array $claims = [];

  protected function setUp(): void {
    parent::setUp();
    $this->theme = $this->record('f_message', 'Autonomous Enterprise', ['field_message_type' => 'positioning_theme', 'field_message_text' => 'Autonomous Enterprise', 'field_ref_scope_org' => $this->org], key: 'message.autonomous-enterprise');
    $this->persona = $this->record('d_persona', 'Agency CIO', ['field_decision_role' => 'economic_buyer', 'field_goals' => ['g'], 'field_pains' => ['p'], 'field_research_basis' => 'assumption']);
    $metric = $this->record('f_metric', 'TTV', ['field_measure' => 'ttv', 'field_value' => 40, 'field_unit' => 'percent', 'field_direction' => 'decrease', 'field_method' => 'm']);
    foreach ([1, 2, 3] as $i) {
      $this->claims[] = $this->record('f_claim', "Claim $i", ['field_claim_statement' => "Statement $i", 'field_claim_type' => 'performance', 'field_ref_subject_org' => $this->org, 'field_ref_metrics' => [$metric], 'field_claim_qualifier' => "qualifier $i"], key: "claim.c$i");
    }
  }

  private function assembly(array $values = []): int {
    $headline = $this->record('f_message', 'Headline', ['field_message_type' => 'headline', 'field_message_text' => 'H', 'field_ref_scope_org' => $this->org]);
    $line = $this->record('d_product_line', 'Cockpit.ai', ['field_name_status' => 'working', 'field_definition' => 'd', 'field_lifecycle_stage' => 'beta'], key: 'product_line.cockpit-ai');
    $service = $this->record('d_service', 'Cloud', ['field_definition' => 'd']);
    $market = $this->record('d_market', 'Federal');
    return $this->record('a_company_overview', 'Overview', $values + [
      'field_intent' => 'i', 'field_ref_org' => $this->org, 'field_ref_theme' => $this->theme,
      'field_ref_personas' => [$this->persona], 'field_ref_messages' => [$headline],
      'field_ref_product_lines' => [$line], 'field_ref_services' => [$service],
      'field_ref_markets_featured' => [$market], 'field_ref_claims' => $this->claims,
    ], key: 'company_overview.radiant-digital');
  }

  public function testContextBundleResolvesGovernedRecordsQuickly(): void {
    $draftLine = $this->record('d_product_line', 'Draft line', ['field_name_status' => 'working', 'field_definition' => 'd', 'field_lifecycle_stage' => 'concept'], state: 'draft', key: 'product_line.draft-line');
    $this->assembly();
    $node = $this->load((int) current($this->container->get('entity_type.manager')->getStorage('node')->getQuery()->accessCheck(FALSE)->condition('field_ccr_key', 'company_overview.radiant-digital')->execute()));
    $lines = array_column($node->get('field_ref_product_lines')->getValue(), 'target_id');
    $node->set('field_ref_product_lines', array_merge($lines, [$draftLine]))->save();

    $this->openContext();
    $started = microtime(TRUE);
    $bundle = $this->container->get('ccr_api.context_bundle')->build('company_overview.radiant-digital');
    $elapsed = microtime(TRUE) - $started;

    $this->assertSame('ok', $bundle['status'], $bundle['message'] ?? '');
    $this->assertArrayHasKey('claim.c1', $bundle['records']);
    $this->assertArrayHasKey('metric.ttv', $bundle['records'], 'Second level is resolved');
    $this->assertArrayNotHasKey('product_line.draft-line', $bundle['records']);
    $this->assertNotContains('product_line.draft-line', $bundle['assembly']['references']['ref_product_lines']);
    $this->assertContains(['key' => 'product_line.draft-line', 'bundle' => 'd_product_line', 'test' => 'state', 'referenced_by' => 'company_overview.radiant-digital'], $bundle['excluded']);
    $this->assertMatchesRegularExpression('/^a_company_overview:company_overview\.radiant-digital:\d+$/', $bundle['meta']['records_used'][0]);
    $this->assertLessThan(3.0, $elapsed, 'Spec 20: a context bundle returns in under 3 seconds');
  }

  public function testAssemblyIsDroppedWhenARequiredReferenceFails(): void {
    // Theme becomes not yet effective: the assembly's required theme fails.
    $theme = $this->load($this->theme);
    $theme->set('field_effective_from', '2999-01-01')->save();
    $this->assembly();
    $this->openContext();
    $bundle = $this->container->get('ccr_api.context_bundle')->build('company_overview.radiant-digital');
    $this->assertSame('required_reference_excluded', $bundle['error']);
    $this->assertSame('field_ref_theme', $bundle['failed_references'][0]['field']);
    $this->assertStringContainsString('message.autonomous-enterprise (effective)', $bundle['failed_references'][0]['keys'][0]);
  }

  public function testRecipeIsTheOldestByDefaultAndCanBeNamed(): void {
    $this->assembly();
    $spec = $this->record('g_channel_spec', 'Deck', ['field_ref_channel' => $this->channels['sales-deck'], 'field_output_format' => 'pptx']);
    $voice = $this->record('g_brand_voice', 'Voice', ['field_ref_scope_org' => $this->org, 'field_archetype' => 'a']);
    $recipe = fn(string $title, string $key, string $state = 'approved') => $this->record('g_render_recipe', $title, [
      'field_assembly_bundle' => 'a_company_overview', 'field_ref_channel_spec' => $spec, 'field_ref_brand_voice' => $voice,
      'field_sections' => ['a | b | c'], 'field_instructions' => 'i', 'field_review_required' => TRUE, 'field_recipe_version' => '0.1.0',
    ], state: $state, key: $key);
    $recipe('Standard', 'render_recipe.standard');
    $recipe('Markets first', 'render_recipe.markets-first');
    $recipe('Unapproved', 'render_recipe.unapproved', 'draft');
    $this->openContext();
    $builder = $this->container->get('ccr_api.context_bundle');

    $default = $builder->build('company_overview.radiant-digital');
    $this->assertSame('render_recipe.standard', $default['generation']['render_recipe']['key'], 'A second recipe does not change the default');

    $named = $builder->build('company_overview.radiant-digital', NULL, 'render_recipe.markets-first');
    $this->assertSame('render_recipe.markets-first', $named['generation']['render_recipe']['key']);
    $this->assertContains('g_render_recipe:render_recipe.markets-first:' . $named['generation']['render_recipe']['revision_id'], $named['meta']['records_used']);

    $this->assertSame('recipe_not_found', $builder->build('company_overview.radiant-digital', NULL, 'render_recipe.nowhere')['error']);
    $excluded = $builder->build('company_overview.radiant-digital', NULL, 'render_recipe.unapproved');
    $this->assertSame('recipe_excluded', $excluded['error']);
    $this->assertSame('state', $excluded['failed_test']);
  }

  public function testMinimumClaimCountIsAppliedAfterFiltering(): void {
    $this->assembly();
    $claim = $this->load($this->claims[0]);
    $claim->set('field_usage_rights', ['internal'])->save();
    $this->openContext('sales-deck', 'sales');
    $bundle = $this->container->get('ccr_api.context_bundle')->build('company_overview.radiant-digital');
    $this->assertSame('required_reference_excluded', $bundle['error'], 'Two of three claims pass; the minimum is three');
    $this->assertSame('field_ref_claims', $bundle['failed_references'][0]['field']);
  }

  public function testClaimsComeWithQualifiersAndOnlyWhenApproved(): void {
    $this->record('f_claim', 'Draft claim', ['field_claim_statement' => 'never', 'field_claim_type' => 'capability', 'field_ref_subject_org' => $this->org], state: 'draft');
    $this->openContext();
    $result = $this->container->get('ccr_api.claims')->forSubject('organization.radiant-digital');
    $this->assertSame('ok', $result['status']);
    $this->assertCount(3, $result['claims']);
    $this->assertSame(1, $result['excluded_count']);
    $this->assertSame('qualifier 1', $result['claims'][0]['qualifier']);
    $this->assertNotEmpty($result['claims'][0]['metrics']);
  }

  public function testRenditionStoresExactRevisionsAndIsWriteOnce(): void {
    $this->assembly();
    $this->openContext();
    $bundle = $this->container->get('ccr_api.context_bundle')->build('company_overview.radiant-digital');
    $result = $this->container->get('ccr_api.rendition_writer')->write([
      'assembly_key' => 'company_overview.radiant-digital',
      'records_used' => $bundle['meta']['records_used'],
      'skill_version' => '0.1.0',
      'output_location' => 'https://example.com/deck.pptx',
      'model' => 'claude-opus-5-5',
      'guardrail_results' => ['guardrail.approved-claims-only' => 'passed'],
    ]);
    $this->assertSame('ok', $result['status'], implode('; ', $result['errors'] ?? []));
    $storage = $this->container->get('entity_type.manager')->getStorage('ccr_rendition');
    $rendition = $storage->load($result['rendition_id']);
    [, , $revision] = explode(':', $bundle['meta']['records_used'][0]);
    $this->assertSame((int) $revision, (int) $rendition->get('assembly_revision')->value);
    $this->assertCount(count($bundle['meta']['records_used']), $rendition->get('records_used'));

    $rendition->set('status', 'approved')->save();
    $this->expectException(EntityStorageException::class);
    $this->expectExceptionMessage('Renditions are write-once; "model" cannot change.');
    $rendition->set('model', 'something else')->save();
  }

  public function testRenditionRejectsUnknownRevisions(): void {
    $this->assembly();
    $result = $this->container->get('ccr_api.rendition_writer')->write([
      'assembly_key' => 'company_overview.radiant-digital',
      'records_used' => ['f_claim:claim.c1:999999', 'not a line'],
      'skill_version' => '0.1.0',
      'output_location' => 'https://example.com/deck.pptx',
    ]);
    $this->assertSame('error', $result['status']);
    $this->assertCount(2, $result['errors']);
  }

}

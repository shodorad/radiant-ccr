<?php

declare(strict_types=1);

namespace Drupal\Tests\ccr_governance\Kernel;

use Drupal\Core\Entity\EntityStorageException;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Stable keys (spec 6), the approval gate (spec 9, 13) and automation (13).
 */
#[Group('ccr')]
#[RunTestsInSeparateProcesses]
final class WorkflowAndKeysTest extends CcrKernelTestBase {

  private function violations(int|object $node): array {
    $node = is_int($node) ? $this->load($node) : $node;
    $out = [];
    foreach ($node->validate() as $v) {
      $out[] = $v->getPropertyPath() . ': ' . strip_tags((string) $v->getMessage());
    }
    return $out;
  }

  public function testKeyIsGeneratedFromTheTitleAndUniquePerBundle(): void {
    $a = $this->record('d_market', 'State and Local', state: 'draft');
    $b = $this->record('d_market', 'State and Local', state: 'draft');
    $this->assertSame('market.state-and-local', $this->load($a)->get('field_ccr_key')->value);
    $this->assertSame('market.state-and-local-2', $this->load($b)->get('field_ccr_key')->value);

    $dupe = $this->load($b)->set('field_ccr_key', 'market.state-and-local');
    $this->assertNotEmpty(array_filter($this->violations($dupe), fn($v) => str_contains($v, 'already used')));
    $wrong = $this->load($b)->set('field_ccr_key', 'product.state-and-local');
    $this->assertNotEmpty(array_filter($this->violations($wrong), fn($v) => str_contains($v, 'must be lowercase')));
  }

  public function testKeyIsLockedAfterFirstApproval(): void {
    $nid = $this->record('d_market', 'Federal', key: 'market.federal');
    $node = $this->load($nid)->set('field_ccr_key', 'market.federal-renamed');
    $this->assertNotEmpty(array_filter($this->violations($node), fn($v) => str_contains($v, 'locked')));

    // A draft that was never approved can still change its key.
    $draft = $this->load($this->record('d_market', 'Draft', state: 'draft', key: 'market.draft'));
    $draft->set('field_ccr_key', 'market.draft-renamed');
    $this->assertEmpty(array_filter($this->violations($draft), fn($v) => str_contains($v, 'locked')));

    // A CCR admin may change a locked key.
    Role::load('svc')->grantPermission('administer ccr keys')->save();
    $this->assertEmpty(array_filter($this->violations($node), fn($v) => str_contains($v, 'locked')));
  }

  public function testFragmentApprovalNeedsVerificationFields(): void {
    $metric = $this->record('f_metric', 'Time to value', [
      'field_measure' => 'time to value', 'field_value' => 40, 'field_unit' => 'percent',
      'field_direction' => 'decrease', 'field_method' => 'Measured across deployments.',
      'field_source_type' => 'internal_analysis', 'field_source' => ['https://example.com/source'],
    ], state: 'draft');
    $node = $this->load($metric)->set('moderation_state', 'approved');
    $messages = implode("\n", $this->violations($node));
    foreach (['field_verified_by', 'field_verified_on', 'field_confidence'] as $field) {
      $this->assertStringContainsString($field, $messages, "$field is required before approval");
    }
    $node->set('field_verified_by', 1)->set('field_verified_on', date('Y-m-d'))->set('field_confidence', 'verified');
    $this->assertSame([], array_values(array_filter($this->violations($node), fn($v) => str_contains($v, 'before approval'))));
  }

  public function testClaimRulesApplyFromReview(): void {
    $claim = $this->load($this->record('f_claim', 'Unanchored claim', [
      'field_claim_statement' => '40% faster', 'field_claim_type' => 'performance',
    ], state: 'draft'));
    // Drafts are lenient.
    $this->assertSame([], array_values(array_filter($this->violations($claim), fn($v) => str_contains($v, 'at least one') || str_contains($v, 'required here'))));
    $claim->set('moderation_state', 'in_review');
    $messages = implode("\n", $this->violations($claim));
    $this->assertStringContainsString('Set at least one of', $messages, 'A subject is required');
    $this->assertStringContainsString('field_ref_metrics', $messages, 'Performance claims need metrics');
  }

  public function testReviewDateDefaultsOnApproval(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $claim = $storage->create(['type' => 'f_claim', 'title' => 'C', 'field_owning_org' => $this->org, 'moderation_state' => 'approved']);
    $claim->save();
    $market = $storage->create(['type' => 'd_market', 'title' => 'M', 'field_owning_org' => $this->org, 'moderation_state' => 'approved']);
    $market->save();
    $today = new \DateTimeImmutable($this->container->get('ccr_governance.retrievability')->today());
    $this->assertSame($today->modify('+6 months')->format('Y-m-d'), $claim->get('field_review_by')->value);
    $this->assertSame($today->modify('+12 months')->format('Y-m-d'), $market->get('field_review_by')->value);
  }

  public function testApprovalDoesNotAskForAReviewDate(): void {
    // An approver leaves Review by empty: validation passes, and the save
    // fills in the default.
    $nid = $this->record('d_market', 'Education', ['field_review_by' => NULL], state: 'in_review', key: 'market.education');
    $node = $this->load($nid);
    $node->set('moderation_state', 'approved');
    $this->assertSame([], array_values(array_filter($this->violations($node), fn($v) => str_contains($v, 'field_review_by'))));
    $node->save();
    $this->assertSame(date('Y-m-d', strtotime('+12 months')), $this->load($nid)->get('field_review_by')->value);
  }

  public function testPastReviewDateMovesToNeedsRefresh(): void {
    $nid = $this->record('d_market', 'Stale', key: 'market.stale');
    $node = $this->load($nid);
    $node->set('field_review_by', '2020-01-01');
    $node->save();
    $flagged = $this->container->get('ccr_governance.automation')->flagPastReview();
    $this->assertContains('market.stale', $flagged);
    $this->assertSame('needs_refresh', $this->load($nid)->get('moderation_state')->value);
    $this->openContext();
    $this->assertSame('state', $this->failedTest($nid));
  }

  public function testExpiredVehiclesAndCredentialsRetire(): void {
    $vehicle = $this->record('d_contract_vehicle', 'Old GWAC', [
      'field_vehicle_type' => 'gwac', 'field_contract_number' => 'X-1', 'field_issuing_agency' => 'GSA',
      'field_ref_holder_org' => $this->org, 'field_valid_from' => '2015-01-01', 'field_valid_until' => '2020-01-01',
    ]);
    $current = $this->record('d_credential', 'Current cert', [
      'field_credential_type' => 'certification', 'field_issuer' => 'ISO', 'field_ref_holder_org' => $this->org,
      'field_valid_until' => '2999-01-01',
    ]);
    $this->container->get('ccr_governance.automation')->retireExpired();
    $this->assertSame('retired', $this->load($vehicle)->get('moderation_state')->value);
    $this->assertSame('approved', $this->load($current)->get('moderation_state')->value);
  }

  public function testApprovingANewClaimRetiresTheOneItSupersedes(): void {
    $new = $this->record('f_claim', 'New figure', ['field_claim_statement' => '45% faster', 'field_claim_type' => 'capability', 'field_ref_subject_org' => $this->org], state: 'in_review');
    $old = $this->record('f_claim', 'Old figure', ['field_claim_statement' => '40% faster', 'field_claim_type' => 'capability', 'field_ref_subject_org' => $this->org, 'field_ref_superseded_by' => $new]);
    $node = $this->load($new);
    $node->set('moderation_state', 'approved');
    $node->save();
    $this->assertSame('retired', $this->load($old)->get('moderation_state')->value);
  }

  public function testPositioningThemeReferenceMustBeATheme(): void {
    $headline = $this->record('f_message', 'Headline', ['field_message_type' => 'headline', 'field_message_text' => 'x', 'field_ref_scope_org' => $this->org]);
    $assembly = $this->container->get('entity_type.manager')->getStorage('node')->create([
      'type' => 'a_company_overview', 'title' => 'Overview', 'field_ref_theme' => $headline,
      'field_owning_org' => $this->org, 'moderation_state' => 'draft',
    ]);
    $this->assertNotEmpty(array_filter($this->violations($assembly), fn($v) => str_starts_with($v, 'field_ref_theme') && str_contains($v, 'cannot be used here')));
  }

  public function testSkillBodyMustFollowTheSkillRules(): void {
    $skill = $this->container->get('entity_type.manager')->getStorage('node')->create([
      'type' => 'g_skill', 'title' => 'Company Overview Deck', 'field_owning_org' => $this->org,
      'field_skill_body' => 'Write a nice deck from what you know.', 'moderation_state' => 'in_review',
    ]);
    $messages = implode("\n", $this->violations($skill));
    $this->assertStringContainsString('kebab-case', $messages);
    $this->assertStringContainsString('ccr_log_rendition', $messages);
  }


  public function testReferencedRecordCannotBeDeleted(): void {
    $location = $this->record('d_location', 'HQ', ['field_location_type' => 'headquarters', 'field_city' => 'Vienna', 'field_country' => 'US']);
    $this->record('d_organization', 'Subsidiary', ['field_org_type' => 'subsidiary', 'field_ref_hq' => $location]);
    $this->expectException(EntityStorageException::class);
    $this->expectExceptionMessageMatches('/other content is referencing it/');
    $this->load($location)->delete();
  }

}

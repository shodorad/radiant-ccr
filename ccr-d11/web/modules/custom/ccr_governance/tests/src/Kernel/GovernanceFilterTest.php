<?php

declare(strict_types=1);

namespace Drupal\Tests\ccr_governance\Kernel;

use Drupal\ccr_governance\GovernanceRefusal;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The section 7 retrievability rule, through both the entity and query layers.
 *
 * Every case asserts three things: the PHP test names the failed rule, the
 * governed entity query leaves the record out, and entity access forbids it.
 * Spec 20 asks for at least 10 automated governance tests.
 *
 */
#[Group('ccr')]
#[RunTestsInSeparateProcesses]
final class GovernanceFilterTest extends CcrKernelTestBase {

  /**
   * Asserts a record is excluded for the expected reason on every layer.
   */
  private function assertExcluded(int $nid, string $test): void {
    $node = $this->load($nid);
    $this->assertSame($test, $this->failedTest($nid), "Retrievability test for {$node->label()}");
    $this->assertNotContains($nid, $this->queryIds($node->bundle()), 'Query layer excludes it');
    $this->assertFalse($node->access('view', $this->service), 'Entity layer forbids it');
  }

  private function assertRetrievable(int $nid): void {
    $node = $this->load($nid);
    $this->assertNull($this->failedTest($nid));
    $this->assertContains($nid, $this->queryIds($node->bundle()));
    $this->assertTrue($node->access('view', $this->service));
  }

  public function testApprovedRecordIsRetrievable(): void {
    $nid = $this->record('d_market', 'Federal');
    $this->openContext();
    $this->assertRetrievable($nid);
  }

  public function testDraftRecordIsExcluded(): void {
    $nid = $this->record('d_market', 'Draft market', state: 'draft');
    $this->openContext();
    $this->assertExcluded($nid, 'state');
  }

  public function testNeedsRefreshAndRetiredAreExcluded(): void {
    $refresh = $this->record('d_market', 'Stale market', state: 'needs_refresh');
    $retired = $this->record('d_market', 'Old market', state: 'retired');
    $this->openContext();
    $this->assertExcluded($refresh, 'state');
    $this->assertExcluded($retired, 'state');
  }

  public function testExpiredReviewDateIsExcluded(): void {
    $nid = $this->record('d_market', 'Expired market');
    // Approval with a past date is corrected on save; set it afterwards.
    $node = $this->load($nid);
    $node->set('field_review_by', '2020-01-01');
    $node->setSyncing(TRUE);
    $node->save();
    $this->openContext();
    $this->assertExcluded($nid, 'review_by');
  }

  public function testAiUseProhibitedIsExcluded(): void {
    $nid = $this->record('d_market', 'No AI', ['field_ai_use' => 'prohibited']);
    $this->openContext();
    $this->assertExcluded($nid, 'ai_use');
  }

  public function testEffectiveWindowIsEnforced(): void {
    $future = $this->record('f_message', 'Autonomous Enterprise', [
      'field_message_type' => 'positioning_theme',
      'field_message_text' => 'Autonomous Enterprise',
      'field_ref_scope_org' => $this->org,
      'field_effective_from' => '2999-01-01',
    ]);
    $ended = $this->record('f_message', 'Old headline', [
      'field_message_type' => 'headline',
      'field_message_text' => 'Old',
      'field_ref_scope_org' => $this->org,
      'field_effective_from' => '2020-01-01',
      'field_effective_until' => '2021-01-01',
    ]);
    $this->openContext();
    $this->assertExcluded($future, 'effective');
    $this->assertExcluded($ended, 'effective');
  }

  public function testRecordWithoutTheRequestedChannelIsExcluded(): void {
    $nid = $this->record('d_market', 'Web only', ['field_allowed_channels' => [$this->channels['product-website']]]);
    $this->openContext('sales-deck', 'sales');
    $this->assertExcluded($nid, 'channel');
    $this->context()->close();
    $this->openContext('product-website', 'sales');
    $this->assertRetrievable($nid);
  }

  public function testRecordWithoutTheRequestedUseIsExcluded(): void {
    $nid = $this->record('d_market', 'Internal only', ['field_usage_rights' => ['internal']]);
    $this->openContext('sales-deck', 'public');
    $this->assertExcluded($nid, 'use');
  }

  public function testRestrictedRecordNeedsTheRestrictedScope(): void {
    $nid = $this->record('d_market', 'Restricted', ['field_sensitivity' => 'restricted']);
    $this->openContext();
    $this->assertExcluded($nid, 'sensitivity');

    Role::load('svc')->grantPermission('access ccr restricted content')->save();
    $this->context()->close();
    $this->openContext();
    $this->assertRetrievable($nid);
    // Restricted reads are audited (spec 18).
    $tests = array_column($this->container->get('ccr_governance.refusal_log')->forKey((string) $this->load($nid)->get('field_ccr_key')->value), 'test');
    $this->assertContains('restricted_access', $tests);
  }

  public function testRefusalsAreLoggedWithKeyAndTest(): void {
    $nid = $this->record('d_market', 'Logged draft', state: 'draft', key: 'market.logged-draft');
    $this->openContext();
    $this->assertFalse($this->load($nid)->access('view', $this->service));
    $rows = $this->container->get('ccr_governance.refusal_log')->forKey('market.logged-draft');
    $this->assertSame('state', $rows[0]['test']);
    $this->assertSame('sales-deck', $rows[0]['channel']);
  }

  public function testRequestsWithoutChannelOrUseAreRefused(): void {
    foreach ([[NULL, 'sales'], ['sales-deck', NULL], ['sales-deck', 'gossip']] as [$channel, $use]) {
      try {
        $this->context()->open('test', $channel, $use);
        $this->fail('Expected a refusal');
      }
      catch (GovernanceRefusal $e) {
        $this->assertContains($e->reason, ['missing_context', 'unknown_use']);
      }
    }
  }

  public function testPublicOnlyClientMayOnlyRequestPublicUse(): void {
    Role::load('svc')->revokePermission('access ccr content')->grantPermission('access ccr public content')->save();
    $this->expectException(GovernanceRefusal::class);
    $this->context()->open('test', 'sales-deck', 'sales');
  }

  public function testAnonymizedClientIsNormalizedWithoutItsName(): void {
    $market = $this->record('d_market', 'Commercial');
    $client = $this->record('d_client', 'Acme Telecom', [
      'field_anonymized_label' => 'Fortune 500 telecom provider',
      'field_client_type' => 'commercial_enterprise',
      'field_ref_market' => $market,
      'field_logo_rights' => 'approved',
      'field_crm_id' => 'PD-123',
      'field_client_naming' => 'anonymized',
    ]);
    $this->openContext();
    $this->assertNull($this->failedTest($client));
    $record = $this->container->get('ccr_api.normalizer')->normalize($this->load($client));
    $encoded = json_encode($record);
    $this->assertSame('Fortune 500 telecom provider', $record['title']);
    $this->assertStringStartsWith('client.anonymized-', $record['key']);
    $this->assertStringNotContainsStringIgnoringCase('acme', $encoded);
    $this->assertStringNotContainsString('PD-123', $encoded);
    // JSON:API consumers lose the name through field access.
    $this->assertFalse($this->load($client)->get('title')->access('view', $this->service));
  }

  public function testProhibitedClientIsExcluded(): void {
    $market = $this->record('d_market', 'Commercial');
    $client = $this->record('d_client', 'Never Named Corp', [
      'field_anonymized_label' => 'A client',
      'field_client_type' => 'commercial_enterprise',
      'field_ref_market' => $market,
      'field_logo_rights' => 'unknown',
      'field_client_naming' => 'prohibited',
    ]);
    $this->openContext();
    $this->assertExcluded($client, 'client_naming');
  }

  public function testGovernanceNotesNeverLeave(): void {
    $nid = $this->record('d_market', 'Noted', ['field_governance_notes' => 'Confidential approval context']);
    $this->openContext();
    $this->assertFalse($this->load($nid)->get('field_governance_notes')->access('view', $this->service));
    $this->assertStringNotContainsString('Confidential', json_encode($this->container->get('ccr_api.normalizer')->normalize($this->load($nid))));
  }

  public function testFilterIsOffOutsideGovernedInterfaces(): void {
    $draft = $this->record('d_market', 'Editor draft', state: 'draft');
    // No context opened: the admin UI and editors see drafts.
    $this->assertNull($this->failedTest($draft));
    $this->assertContains($draft, $this->queryIds('d_market'));
  }

}

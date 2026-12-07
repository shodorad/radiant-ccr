<?php

declare(strict_types=1);

namespace Drupal\Tests\ccr_api\Kernel;

use Drupal\ccr_api\FactWriter;
use Drupal\taxonomy\Entity\Term;
use Drupal\Tests\ccr_governance\Kernel\CcrKernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * ccr_propose_fact_update and ccr_apply_fact_update (FactWriter).
 */
#[Group('ccr')]
#[RunTestsInSeparateProcesses]
final class FactWriterTest extends CcrKernelTestBase {

  private int $federal;

  protected function setUp(): void {
    parent::setUp();
    $segment = Term::create(['vid' => 't_market_segment', 'name' => 'Federal', 'field_ccr_key' => 'market_segment.federal']);
    $segment->save();
    $this->federal = $this->record('d_market', 'Federal', ['field_definition' => 'Federal agencies spanning defense, civilian and regulatory missions.', 'field_ref_segment_term' => $segment->id()], key: 'market.federal');
    $this->record('d_market', 'Defense', ['field_ref_parent_market' => $this->federal], key: 'market.defense');
    $this->record('d_market', 'Treasury', ['field_ref_parent_market' => $this->federal], key: 'market.treasury');
    $this->record('d_service', 'Cloud Transformation', ['field_definition' => 'Covers cloud migration, hybrid cloud and infrastructure transformation work.'], key: 'service.cloud');
  }

  private function editor(): void {
    $role = Role::create(['id' => 'fact_editor', 'label' => 'Fact editor']);
    foreach ([FactWriter::PERMISSION, 'access content', 'access ccr content', 'view any unpublished content', 'view latest version'] as $permission) {
      $role->grantPermission($permission);
    }
    foreach (['d_market', 'd_service', 'f_message'] as $bundle) {
      $role->grantPermission("create $bundle content")->grantPermission("edit any $bundle content");
    }
    foreach (['save_draft', 'submit', 'approve', 'revise', 'update_review'] as $transition) {
      $role->grantPermission("use ccr_editorial transition $transition");
    }
    $role->save();
    $user = User::create(['name' => 'svc-fact-editor', 'status' => 1, 'roles' => ['fact_editor']]);
    $user->save();
    $this->setCurrentUser($user);
  }

  private function change(array $changes, string $key = 'market.federal', array $extra = []): array {
    return $extra + ['key' => $key, 'changes' => $changes, 'source' => ['url' => 'https://example.com/source'], 'reason' => 'test', 'requested_by' => 'A Person'];
  }

  public function testAReadOnlyAccountCannotProposeOrApply(): void {
    $writer = $this->container->get('ccr_api.fact_writer');
    $this->assertSame('forbidden', $writer->propose($this->change(['definition' => 'x']))['error']);
    $this->assertSame('forbidden', $writer->apply($this->change(['definition' => 'x']))['error']);
  }

  public function testApplyWritesAnApprovedRevisionWithItsSourceAndAuditLog(): void {
    $this->editor();
    $writer = $this->container->get('ccr_api.fact_writer');
    $before = (int) $this->load($this->federal)->getRevisionId();

    $proposal = $writer->propose($this->change(['definition' => 'Federal agencies across civilian and regulatory missions.']));
    $this->assertSame('ok', $proposal['status']);
    $this->assertFalse($proposal['applied']);
    $this->assertSame('Federal agencies spanning defense, civilian and regulatory missions.', $proposal['changes'][0]['from']);
    $this->assertContains('market.defense', array_column($proposal['referenced_by'], 'key'));
    $this->assertSame($before, (int) $this->load($this->federal)->getRevisionId(), 'Propose writes nothing');

    $result = $writer->apply($this->change(['definition' => 'Federal agencies across civilian and regulatory missions.']));
    $this->assertSame('ok', $result['status'], json_encode($result));
    $node = $this->load($this->federal);
    $this->assertSame('approved', $node->get('moderation_state')->value);
    $this->assertSame('Federal agencies across civilian and regulatory missions.', $node->get('field_definition')->value);
    $this->assertGreaterThan($before, (int) $node->getRevisionId());
    $this->assertStringStartsWith(FactWriter::LOG_PREFIX, $node->getRevisionLogMessage());
    $log = json_decode(substr($node->getRevisionLogMessage(), strlen(FactWriter::LOG_PREFIX)), TRUE);
    $this->assertSame('A Person', $log['requested_by']);
    $this->assertSame('svc-fact-editor', $log['applied_by']);
    $this->assertContains('https://example.com/source', array_column($node->get('field_source')->getValue(), 'uri'));
    $this->assertStringContainsString('definition set through the CCR MCP', (string) $node->get('field_governance_notes')->value);
  }

  public function testOneFactOnePlace(): void {
    $this->editor();
    $writer = $this->container->get('ccr_api.fact_writer');
    // Text another record holds.
    $same = $writer->apply($this->change(['definition' => 'Covers cloud migration, hybrid cloud and infrastructure transformation work.']));
    $this->assertSame('duplicate', $same['error']);
    $this->assertSame('service.cloud', $same['duplicates'][0]['key']);
    // A list of linked records, and a count.
    $list = $writer->propose($this->change(['definition' => 'Federal comprises Defense and Treasury, across six service areas.']));
    $this->assertSame('duplicate', $list['error']);
    $this->assertSame(['restated_list', 'restated_count'], array_column($list['duplicates'], 'match'));
    // A second record with the same title in the same bundle.
    $twin = $writer->propose($this->change(['title' => 'Defense', 'definition' => 'Second.'], 'market.defense-two', ['bundle' => 'd_market', 'create' => TRUE]));
    $this->assertSame('duplicate', $twin['error']);
  }

  public function testRefusalsNameTheProblem(): void {
    $this->editor();
    $writer = $this->container->get('ccr_api.fact_writer');
    $this->assertSame('missing_source', $writer->apply(['key' => 'market.federal', 'changes' => ['definition' => 'x'], 'reason' => 'r'])['error']);
    $this->assertSame('not_found', $writer->apply($this->change(['definition' => 'x'], 'market.nowhere'))['error']);
    $bad = $writer->apply($this->change(['ccr_key' => 'market.other', 'nonsense' => 'x']));
    $this->assertSame('invalid_change', $bad['error']);
    $this->assertCount(2, $bad['problems']);
    // A new record that would fail approval is not saved at all.
    $incomplete = $writer->apply($this->change(['title' => 'Half', 'message_type' => 'headline', 'message_text' => 'Half done.', 'ref_scope_org' => 'organization.radiant-digital', 'owning_org' => 'organization.radiant-digital'], 'message.half', ['bundle' => 'f_message', 'create' => TRUE]));
    $this->assertSame('invalid', $incomplete['error']);
    $this->assertNull($this->container->get('ccr_api.lookup')->load('message.half'));
  }

  public function testCreateMakesAnApprovedRecord(): void {
    $this->editor();
    $result = $this->container->get('ccr_api.fact_writer')->apply($this->change([
      'title' => 'Headline',
      'message_type' => 'headline',
      'message_text' => 'Where we take our customers.',
      'source_type' => 'internal_analysis',
      'effective_from' => '2026-12-03',
      'ref_scope_org' => 'organization.radiant-digital',
      'owning_org' => 'organization.radiant-digital',
      'ai_use' => 'allowed',
      'sensitivity' => 'internal',
      'usage_rights' => ['internal', 'sales'],
      'allowed_channels' => ['channel.sales-deck'],
    ], 'message.headline', ['bundle' => 'f_message', 'create' => TRUE]));
    $this->assertSame('ok', $result['status'], json_encode($result));
    $this->assertSame('approved', $result['state']);
    $node = $this->container->get('ccr_api.lookup')->load('message.headline');
    $this->assertSame('Where we take our customers.', $node->get('field_message_text')->value);
    $this->assertNotEmpty($node->get('field_verified_on')->value, 'A fragment is verified when it is applied');
  }

}

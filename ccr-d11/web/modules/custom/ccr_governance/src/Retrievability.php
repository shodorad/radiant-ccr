<?php

declare(strict_types=1);

namespace Drupal\ccr_governance;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The section 7 retrievability rule, in PHP and in SQL.
 *
 * A record is retrievable by a governed request only when all of these hold:
 *  1. moderation state is approved                       (test: state)
 *  2. field_ai_use is not prohibited                      (test: ai_use)
 *  3. today is on or before field_review_by               (test: review_by)
 *  4. today is inside field_effective_from/until when set (test: effective)
 *  5. the requested channel is in field_allowed_channels  (test: channel)
 *  6. the requested use is in field_usage_rights          (test: use)
 *  7. field_sensitivity is not restricted, unless the
 *     caller holds the restricted scope                   (test: sensitivity)
 * plus, for clients, client naming is not prohibited      (test: client_naming)
 *
 * test() and applyToQuery() implement the same rule; the kernel tests run
 * both against the same fixtures so they cannot drift apart.
 */
final class Retrievability {

  public const TESTS = ['state', 'ai_use', 'review_by', 'effective', 'channel', 'use', 'sensitivity', 'client_naming'];

  /**
   * Channel term IDs per requested channel, per request.
   *
   * @var array<string, int[]>
   */
  private array $channelTids = [];

  public function __construct(
    private readonly GovernanceContext $context,
    private readonly CcrModel $model,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly TimeInterface $time,
    #[Autowire(service: 'date.formatter')]
    private readonly DateFormatterInterface $dateFormatter,
    private readonly RefusalLog $refusalLog,
  ) {}

  public function today(): string {
    return $this->dateFormatter->format($this->time->getRequestTime(), 'custom', 'Y-m-d');
  }

  /**
   * Runs the rule against one record in the current context.
   *
   * @return string|null
   *   The first failed test, or NULL when the record is retrievable.
   */
  public function test(NodeInterface $node): ?string {
    if (!$this->context->isGoverned() || !$this->model->isCcrBundle($node->bundle())) {
      return NULL;
    }
    $today = $this->today();

    if ($node->hasField('moderation_state') && $node->get('moderation_state')->value !== 'approved') {
      return 'state';
    }
    if ($this->value($node, 'field_ai_use') === 'prohibited') {
      return 'ai_use';
    }
    $reviewBy = $this->value($node, 'field_review_by');
    if ($reviewBy === NULL || $reviewBy < $today) {
      return 'review_by';
    }
    $from = $this->value($node, 'field_effective_from');
    $until = $this->value($node, 'field_effective_until');
    if (($from !== NULL && $from > $today) || ($until !== NULL && $until < $today)) {
      return 'effective';
    }
    $allowed = array_map('intval', array_column($node->get('field_allowed_channels')->getValue(), 'target_id'));
    if (!array_intersect($allowed, $this->channelTermIds((string) $this->context->channel()))) {
      return 'channel';
    }
    $uses = array_column($node->get('field_usage_rights')->getValue(), 'value');
    if (!in_array($this->context->use(), $uses, TRUE)) {
      return 'use';
    }
    if ($this->value($node, 'field_sensitivity') === 'restricted' && !$this->context->allowsRestricted()) {
      return 'sensitivity';
    }
    if ($node->bundle() === 'd_client' && $this->value($node, 'field_client_naming') === 'prohibited') {
      return 'client_naming';
    }
    return NULL;
  }

  /**
   * Like test(), and logs the refusal with the record key.
   */
  public function check(NodeInterface $node): ?string {
    $failed = $this->test($node);
    if ($failed !== NULL) {
      $this->refusalLog->log($node, $failed, $this->context);
    }
    return $failed;
  }

  /**
   * Required references of an assembly that fail the filter.
   *
   * A single-value required reference fails when its target fails. A
   * multi-value required reference fails when fewer passing targets remain
   * than its minimum (1, or the bundle's min_count rule). Failing targets of
   * optional references are simply left out by the caller.
   *
   * @return array<int, array{field: string, reason: string, keys: string[]}>
   */
  public function assemblyFailures(NodeInterface $node, int $depth = 0): array {
    if (!$this->context->isGoverned() || $this->model->layer($node->bundle()) !== 'assembly' || $depth > 2) {
      return [];
    }
    $minimums = [];
    foreach ($this->model->rules($node->bundle()) as $rule) {
      if (($rule['type'] ?? '') === 'min_count') {
        foreach ($rule['fields'] ?? [] as $field) {
          $minimums[$field] = (int) $rule['count'];
        }
      }
    }
    $failures = [];
    foreach ($this->model->nodeReferenceFields($node->bundle()) as $name => $definition) {
      if (!$definition->isRequired() || $name === 'field_owning_org') {
        continue;
      }
      $passing = 0;
      $failedKeys = [];
      foreach ($node->get($name)->referencedEntities() as $target) {
        $reason = $this->check($target);
        if ($reason === NULL && $this->model->layer($target->bundle()) === 'assembly' && $this->assemblyFailures($target, $depth + 1)) {
          $reason = 'required_reference';
        }
        if ($reason === NULL) {
          $passing++;
        }
        else {
          $failedKeys[] = $this->key($target) . ' (' . $reason . ')';
        }
      }
      $minimum = $minimums[$name] ?? 1;
      if ($passing < $minimum) {
        $failures[] = [
          'field' => $name,
          'reason' => $passing === 0 && !$failedKeys ? 'empty' : sprintf('%d of %d required pass the filter', $passing, $minimum),
          'keys' => $failedKeys,
        ];
      }
    }
    return $failures;
  }

  /**
   * Adds the rule to a node query (the query access layer).
   */
  public function applyToQuery(SelectInterface $query, string $nodeAlias, string $nidField = 'nid'): void {
    if (!$this->context->isGoverned()) {
      return;
    }
    $today = $this->today();
    $db = $this->database;

    $approved = $db->select('content_moderation_state_field_data', 'cms')
      ->fields('cms', ['content_entity_id'])
      ->condition('cms.content_entity_type_id', 'node')
      ->condition('cms.moderation_state', 'approved')
      ->where("cms.content_entity_revision_id = {$nodeAlias}.vid");
    // node_field_data and node both carry vid; the correlated subquery binds
    // the state to the default revision being read.
    $query->condition("$nodeAlias.$nidField", $approved, 'IN');

    $aiProhibited = $db->select('node__field_ai_use', 'g_ai')->fields('g_ai', ['entity_id'])
      ->condition('g_ai.field_ai_use_value', 'prohibited');
    $query->condition("$nodeAlias.$nidField", $aiProhibited, 'NOT IN');

    $reviewOk = $db->select('node__field_review_by', 'g_rb')->fields('g_rb', ['entity_id'])
      ->condition('g_rb.field_review_by_value', $today, '>=');
    $query->condition("$nodeAlias.$nidField", $reviewOk, 'IN');

    $notYet = $db->select('node__field_effective_from', 'g_ef')->fields('g_ef', ['entity_id'])
      ->condition('g_ef.field_effective_from_value', $today, '>');
    $query->condition("$nodeAlias.$nidField", $notYet, 'NOT IN');

    $expired = $db->select('node__field_effective_until', 'g_eu')->fields('g_eu', ['entity_id'])
      ->condition('g_eu.field_effective_until_value', $today, '<');
    $query->condition("$nodeAlias.$nidField", $expired, 'NOT IN');

    $tids = $this->channelTermIds((string) $this->context->channel()) ?: [-1];
    $channelOk = $db->select('node__field_allowed_channels', 'g_ch')->fields('g_ch', ['entity_id'])
      ->condition('g_ch.field_allowed_channels_target_id', $tids, 'IN');
    $query->condition("$nodeAlias.$nidField", $channelOk, 'IN');

    $useOk = $db->select('node__field_usage_rights', 'g_ur')->fields('g_ur', ['entity_id'])
      ->condition('g_ur.field_usage_rights_value', (string) $this->context->use());
    $query->condition("$nodeAlias.$nidField", $useOk, 'IN');

    if (!$this->context->allowsRestricted()) {
      $restricted = $db->select('node__field_sensitivity', 'g_se')->fields('g_se', ['entity_id'])
        ->condition('g_se.field_sensitivity_value', 'restricted');
      $query->condition("$nodeAlias.$nidField", $restricted, 'NOT IN');
    }

    $prohibitedClients = $db->select('node__field_client_naming', 'g_cn')->fields('g_cn', ['entity_id'])
      ->condition('g_cn.bundle', 'd_client')
      ->condition('g_cn.field_client_naming_value', 'prohibited');
    $query->condition("$nodeAlias.$nidField", $prohibitedClients, 'NOT IN');
  }

  /**
   * Resolves a channel argument to t_channel term IDs.
   *
   * Accepts the term's stable key ("channel.sales-deck") or its slug
   * ("sales-deck").
   *
   * @return int[]
   */
  public function channelTermIds(string $channel): array {
    if ($channel === '') {
      return [];
    }
    if (!isset($this->channelTids[$channel])) {
      $keys = str_contains($channel, '.') ? [$channel] : [$channel, 'channel.' . $channel];
      $ids = $this->entityTypeManager->getStorage('taxonomy_term')->getQuery()
        ->accessCheck(FALSE)
        ->condition('vid', 't_channel')
        ->condition('field_ccr_key', $keys, 'IN')
        ->execute();
      $this->channelTids[$channel] = array_map('intval', array_values($ids));
    }
    return $this->channelTids[$channel];
  }

  public function key(NodeInterface $node): string {
    return (string) ($node->hasField('field_ccr_key') ? $node->get('field_ccr_key')->value : '') ?: $node->bundle() . ':' . $node->id();
  }

  private function value(NodeInterface $node, string $field): ?string {
    if (!$node->hasField($field) || $node->get($field)->isEmpty()) {
      return NULL;
    }
    return (string) $node->get($field)->value;
  }

}

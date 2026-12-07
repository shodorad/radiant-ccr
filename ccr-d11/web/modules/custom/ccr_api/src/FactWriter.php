<?php

declare(strict_types=1);

namespace Drupal\ccr_api;

use Drupal\ccr_governance\CcrModel;
use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\node\NodeInterface;

/**
 * Proposes and applies fact changes for agents (ccr_propose_fact_update,
 * ccr_apply_fact_update).
 *
 * The same call shape does both: propose reports what would change and
 * writes nothing; apply writes it. Apply refuses anything propose would flag
 * as a problem, so "propose, read it, apply" never surprises.
 *
 * What apply does, so the record stays governed:
 *  - Only the record's own fact fields, references and a short list of
 *    governance fields can be set. The stable key is set on create only.
 *  - A value that already lives in another record is refused: one fact, one
 *    place. Reference that record instead.
 *  - The source goes into the record (source link, or a document and
 *    location in the governance notes) and into the revision log.
 *  - The change goes through the editorial workflow as the signed-in
 *    account (draft, in review, approved), so Drupal validation runs and an
 *    approved record stays live until the new revision is approved.
 *  - Every applied change is one revision whose log starts with
 *    "[fact-change]" and a JSON payload: the audit trail. The change files
 *    an agent applied (demo-bridge/fact-changes/*.json) re-apply with
 *    `node facts.mjs apply` after a content reload.
 */
final class FactWriter {

  public const PERMISSION = 'apply ccr fact updates';

  public const LOG_PREFIX = '[fact-change] ';

  /** Governance fields an agent may set. Owner, key and verification are not among them. */
  private const GOVERNANCE_WRITABLE = [
    'field_usage_rights', 'field_allowed_channels', 'field_effective_from', 'field_effective_until',
    'field_sensitivity', 'field_ai_use', 'field_source', 'field_source_type', 'field_confidence',
    'field_client_naming',
  ];

  /** Values this short are names, codes or numbers: compared exactly, never as text inside text. */
  private const SHORT = 40;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly RecordLookup $lookup,
    private readonly CcrModel $model,
    private readonly AccountProxyInterface $currentUser,
    private readonly FactIndex $index,
  ) {}

  /**
   * @param array $args
   *   key, bundle (create only), create, changes {field: value}, source
   *   {url, document, location, quote}, reason, requested_by.
   */
  public function propose(array $args): array {
    if (!$this->currentUser->hasPermission(self::PERMISSION)) {
      return ['status' => 'error', 'error' => 'forbidden', 'message' => 'Proposing fact changes needs the ccr:facts:write scope: it reads records in every state.'];
    }
    return $this->plan($args)['report'];
  }

  public function apply(array $args): array {
    if (!$this->currentUser->hasPermission(self::PERMISSION)) {
      return ['status' => 'error', 'error' => 'forbidden', 'message' => 'This account may read the CCR but not change it. Fact changes need the ccr:facts:write scope.'];
    }
    $plan = $this->plan($args);
    if ($plan['report']['status'] !== 'ok') {
      return $plan['report'];
    }
    $node = $plan['node'];
    $storage = $this->entityTypeManager->getStorage('node');
    $before = $node->isNew() ? NULL : (int) $node->getRevisionId();
    $state = $node->isNew() ? 'draft' : (string) $node->get('moderation_state')->value;

    foreach ($plan['set'] as $name => $value) {
      $node->set($name, $value);
    }
    $this->recordSource($node, $args, array_keys($plan['set']));
    if ($this->model->layer($node->bundle()) === 'fragment') {
      // A changed fragment is verified again, by whoever applied it, today.
      $node->set('field_verified_by', $this->currentUser->id());
      $node->set('field_verified_on', (new DrupalDateTime('now'))->format('Y-m-d'));
      if ($node->hasField('field_confidence') && $node->get('field_confidence')->isEmpty()) {
        $node->set('field_confidence', 'verified');
      }
    }
    $payload = [
      'key' => (string) $node->get('field_ccr_key')->value,
      'bundle' => $node->bundle(),
      'created' => $node->isNew(),
      'changes' => $plan['report']['changes'],
      'source' => $args['source'] ?? NULL,
      'reason' => (string) ($args['reason'] ?? ''),
      'requested_by' => (string) ($args['requested_by'] ?? ''),
      'applied_by' => $this->currentUser->getAccountName(),
      'applied_at' => date('c'),
      'from_revision' => $before,
    ];
    $log = self::LOG_PREFIX . json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    // Approved and needs-refresh records are revised to a draft first, so the
    // approved revision stays live until the new one is approved.
    $steps = match ($state) {
      'approved', 'needs_refresh' => ['draft', 'in_review', 'approved'],
      'in_review' => ['approved'],
      'retired' => [],
      default => ['draft', 'in_review', 'approved'],
    };
    if (!$steps) {
      return ['status' => 'error', 'error' => 'retired', 'message' => "{$payload['key']} is retired. Retired records are history and are not changed."];
    }
    // Check the approval rules before saving anything, so a refused change
    // leaves no half-done draft behind. The transition itself is checked at
    // each step below.
    $trial = clone $node;
    $trial->set('moderation_state', 'approved');
    $blocking = [];
    foreach ($trial->validate() as $v) {
      if (!str_starts_with($v->getPropertyPath(), 'moderation_state')) {
        $blocking[] = $v->getPropertyPath() . ': ' . strip_tags((string) $v->getMessage());
      }
    }
    if ($blocking) {
      return ['status' => 'error', 'error' => 'invalid', 'message' => 'The change would not pass approval, so nothing was saved. Supply what is missing in the same call.', 'errors' => $blocking];
    }
    foreach ($steps as $to) {
      $node->set('moderation_state', $to);
      $node->setNewRevision(TRUE);
      $node->setRevisionUserId($this->currentUser->id());
      $node->setRevisionCreationTime(time());
      $node->setRevisionLogMessage($to === 'approved' ? $log : "[fact-change step] $to");
      $violations = $node->validate();
      if ($violations->count()) {
        $errors = [];
        foreach ($violations as $v) {
          $errors[] = $v->getPropertyPath() . ': ' . strip_tags((string) $v->getMessage());
        }
        return ['status' => 'error', 'error' => 'invalid', 'message' => "Drupal refused the change at the $to step. Nothing past the last good step was saved.", 'errors' => $errors];
      }
      $node->save();
    }
    $node = $storage->load($node->id());
    return [
      'status' => 'ok',
      'applied' => TRUE,
      'key' => $payload['key'],
      'bundle' => $node->bundle(),
      'state' => (string) $node->get('moderation_state')->value,
      'from_revision' => $before,
      'revision' => (int) $node->getRevisionId(),
      'changes' => $plan['report']['changes'],
      'referenced_by' => $plan['report']['referenced_by'],
      'next' => 'Pages that draw on this record pick the change up when they are generated again. The records listed in referenced_by use it.',
    ];
  }

  /**
   * Works out what a call would do. Shared by propose and apply.
   *
   * @return array{report: array, node?: NodeInterface, set?: array}
   */
  private function plan(array $args): array {
    $fail = fn(string $error, string $message, array $extra = []) => ['report' => ['status' => 'error', 'error' => $error, 'message' => $message] + $extra];
    $key = trim((string) ($args['key'] ?? ''));
    $changes = (array) ($args['changes'] ?? []);
    $create = !empty($args['create']);
    if ($key === '' || !$changes) {
      return $fail('missing_argument', 'key and changes are required.');
    }
    if (trim((string) ($args['reason'] ?? '')) === '') {
      return $fail('missing_argument', 'reason is required: say why the fact changes. It goes into the audit trail.');
    }
    $source = (array) ($args['source'] ?? []);
    if (empty($source['url']) && empty($source['document'])) {
      return $fail('missing_source', 'source is required: a url, or a document with a location (page, slide, section or line). A fact without a source is not written.');
    }

    $node = $this->lookup->load($key, $args['bundle'] ?? NULL);
    if ($create) {
      if ($node) {
        return $fail('exists', "$key already exists ({$node->bundle()}). Update it instead of creating a second record.");
      }
      $bundle = (string) ($args['bundle'] ?? '');
      if (!$this->model->isCcrBundle($bundle) || !in_array($bundle, $this->lookup->bundlesForKey($key), TRUE)) {
        return $fail('bad_bundle', "bundle must be the CCR bundle the key names (for $key: " . implode(', ', $this->lookup->bundlesForKey($key) ?: ['none']) . ').');
      }
      if (empty($changes['title'])) {
        return $fail('missing_argument', 'A new record needs a title in changes.');
      }
      $node = $this->entityTypeManager->getStorage('node')->create([
        'type' => $bundle,
        'field_ccr_key' => $key,
        'uid' => $this->currentUser->id(),
        'field_owner' => $this->currentUser->id(),
      ]);
    }
    elseif (!$node) {
      return $fail('not_found', "No record with key $key. To add one, call again with create: true and its bundle.");
    }
    if (!in_array($this->model->layer($node->bundle()), ['domain', 'fragment', 'assembly', 'generation'], TRUE)) {
      return $fail('bad_bundle', "{$node->bundle()} records are not changed through this tool.");
    }

    $configs = $this->model->fieldConfigs('node', $node->bundle());
    $set = [];
    $rows = [];
    $problems = [];
    foreach ($changes as $name => $value) {
      $field = $name === 'title' ? 'title' : 'field_' . preg_replace('/^field_/', '', (string) $name);
      if ($field === 'field_ccr_key' || $field === 'field_owner' || $field === 'field_verified_by' || $field === 'field_verified_on' || $field === 'field_governance_notes') {
        $problems[] = "$name is set by the CCR, not by this tool.";
        continue;
      }
      if ($field !== 'title' && !isset($configs[$field])) {
        $problems[] = "{$node->bundle()} has no field $name. Fields: " . implode(', ', array_map(fn($n) => preg_replace('/^field_/', '', $n), array_keys($configs))) . '.';
        continue;
      }
      $createOnly = $create && $field === 'field_owning_org';
      if ($field !== 'title' && !$createOnly && !empty($configs[$field]->getThirdPartySetting('ccr_governance', 'governance')) && !in_array($field, self::GOVERNANCE_WRITABLE, TRUE)) {
        $problems[] = "$name is a governance field this tool does not set.";
        continue;
      }
      [$stored, $error] = $this->toStored($field, $field === 'title' ? NULL : $configs[$field], $value);
      if ($error) {
        $problems[] = "$name: $error";
        continue;
      }
      $old = $node->isNew() ? NULL : $this->display($node, $field);
      $set[$field] = $stored;
      $rows[] = ['field' => preg_replace('/^field_/', '', $field), 'from' => $old, 'to' => $value];
    }
    if ($problems) {
      return $fail('invalid_change', 'Nothing was written.', ['problems' => $problems]);
    }

    // One fact, one place: a value that another record already holds is not
    // stored twice.
    $duplicates = [];
    foreach ($rows as $row) {
      $field = $row['field'] === 'title' ? 'title' : 'field_' . $row['field'];
      if ($field !== 'title' && $configs[$field]->getType() === 'entity_reference') {
        continue;
      }
      foreach ((array) $row['to'] as $value) {
        if (!is_string($value) || mb_strlen(trim($value)) < 3 || ($field !== 'title' && !empty($configs[$field]->getThirdPartySetting('ccr_governance', 'governance')))) {
          continue;
        }
        foreach ($this->index->find($value, $key, $field === 'title' ? $node->bundle() : NULL) as $hit) {
          $duplicates[] = ['field' => $row['field'], 'value' => $value] + $hit;
        }
        if ($field !== 'title' && in_array($this->model->layer($node->bundle()), ['domain', 'fragment'], TRUE)) {
          foreach ($this->index->restatements($key, $value) as $hit) {
            $duplicates[] = ['field' => $row['field'], 'value' => $value, 'match' => $hit['rule'], 'detail' => $hit['detail']] + (isset($hit['others']) ? ['records' => $hit['others']] : []);
          }
        }
      }
    }
    $report = [
      'status' => 'ok',
      'applied' => FALSE,
      'key' => $key,
      'bundle' => $node->bundle(),
      'create' => $create,
      'state_now' => $node->isNew() ? NULL : (string) $node->get('moderation_state')->value,
      'state_after' => 'approved',
      'changes' => $rows,
      'source' => $source,
      'referenced_by' => $node->isNew() ? [] : $this->referencedBy($node),
      'duplicates' => $duplicates,
    ];
    if ($duplicates) {
      $report['status'] = 'error';
      $report['error'] = 'duplicate';
      $report['message'] = 'This would store a fact that already has a home: another record holds the value, or the text lists or counts records that hold it. Reference those records instead, or change them.';
    }
    return ['report' => $report, 'node' => $node, 'set' => $set];
  }

  /** @return array{0: mixed, 1: ?string} */
  private function toStored(string $field, $config, mixed $value): array {
    if ($field === 'title') {
      return is_string($value) && trim($value) !== '' ? [trim($value), NULL] : [NULL, 'a title is a non-empty string'];
    }
    // Owning organization is a governance reference, set on create only.
    $type = $config->getType();
    $multiple = $config->getFieldStorageDefinition()->getCardinality() !== 1;
    $values = is_array($value) ? $value : [$value];
    if (!$multiple && count($values) > 1) {
      return [NULL, 'takes one value'];
    }
    $out = [];
    foreach ($values as $v) {
      switch ($type) {
        case 'entity_reference':
          if (!is_string($v)) {
            return [NULL, 'references are given as stable keys'];
          }
          if ($config->getSetting('target_type') === 'taxonomy_term') {
            $tid = $this->lookup->termByKey($v);
            if (!$tid) {
              return [NULL, "no term with key $v"];
            }
            $out[] = ['target_id' => $tid];
          }
          else {
            $target = $this->lookup->load($v);
            if (!$target) {
              return [NULL, "no record with key $v"];
            }
            $out[] = ['target_id' => $target->id()];
          }
          break;

        case 'link':
          $out[] = ['uri' => (string) $v];
          break;

        case 'integer':
          if (!is_numeric($v)) {
            return [NULL, 'takes a whole number'];
          }
          $out[] = (int) $v;
          break;

        case 'boolean':
          $out[] = $v ? 1 : 0;
          break;

        case 'list_string':
          $allowed = array_keys($config->getFieldStorageDefinition()->getSetting('allowed_values') ?: []);
          if ($allowed && !in_array($v, $allowed, TRUE)) {
            return [NULL, "\"$v\" is not one of " . implode(', ', $allowed)];
          }
          $out[] = (string) $v;
          break;

        default:
          if (!is_scalar($v)) {
            return [NULL, 'takes text'];
          }
          $out[] = (string) $v;
      }
    }
    return [$multiple ? $out : ($out[0] ?? NULL), NULL];
  }

  /** A field's current value, the way an agent gave it: keys for references. */
  private function display(NodeInterface $node, string $field): mixed {
    if ($field === 'title') {
      return $node->label();
    }
    $items = $node->get($field);
    $out = [];
    foreach ($items as $item) {
      if ($item->getFieldDefinition()->getType() === 'entity_reference') {
        $target = $item->entity;
        $out[] = $target && $target->hasField('field_ccr_key') ? $target->get('field_ccr_key')->value : $item->target_id;
      }
      elseif (isset($item->uri)) {
        $out[] = $item->uri;
      }
      else {
        $out[] = $item->value;
      }
    }
    return $items->getFieldDefinition()->getFieldStorageDefinition()->getCardinality() === 1 ? ($out[0] ?? NULL) : $out;
  }

  /** Puts the source in the record itself, not only in the log. */
  private function recordSource(NodeInterface $node, array $args, array $fields): void {
    $source = (array) ($args['source'] ?? []);
    if (!empty($source['url']) && $node->hasField('field_source')) {
      $links = array_column($node->get('field_source')->getValue(), 'uri');
      if (!in_array($source['url'], $links, TRUE)) {
        $node->get('field_source')->appendItem(['uri' => $source['url']]);
      }
    }
    $where = trim(implode(', ', array_filter([$source['document'] ?? '', $source['location'] ?? '', $source['url'] ?? ''])));
    $names = implode(', ', array_map(fn($f) => preg_replace('/^field_/', '', $f), $fields));
    $line = sprintf('%s: %s set through the CCR MCP by %s%s. Source: %s%s. Reason: %s',
      date('Y-m-d'), $names, $this->currentUser->getAccountName(),
      !empty($args['requested_by']) ? ' for ' . $args['requested_by'] : '',
      $where,
      !empty($source['quote']) ? ' ("' . mb_substr((string) $source['quote'], 0, 300) . '")' : '',
      (string) $args['reason']);
    $notes = trim((string) $node->get('field_governance_notes')->value);
    $node->set('field_governance_notes', $notes === '' ? $line : "$notes\n$line");
  }

  /** Records that reference this one: who is affected by a change. */
  public function referencedBy(NodeInterface $node): array {
    $out = [];
    $storage = $this->entityTypeManager->getStorage('node');
    $fields = [];
    foreach ($this->model->bundles() as $bundle) {
      foreach ($this->model->nodeReferenceFields($bundle) as $name => $config) {
        // Owning organization is governance: every record has one.
        if (empty($config->getThirdPartySetting('ccr_governance', 'governance'))) {
          $fields[$name] = TRUE;
        }
      }
    }
    foreach (array_keys($fields) as $name) {
      $ids = $storage->getQuery()->accessCheck(FALSE)->condition($name, $node->id())->execute();
      foreach ($storage->loadMultiple($ids) as $other) {
        if ($other->id() === $node->id()) {
          continue;
        }
        $state = $other->hasField('moderation_state') ? (string) $other->get('moderation_state')->value : '';
        if ($state === 'retired') {
          continue;
        }
        $out[(string) $other->get('field_ccr_key')->value] = ['key' => (string) $other->get('field_ccr_key')->value, 'bundle' => $other->bundle(), 'via' => preg_replace('/^field_/', '', $name), 'state' => $state];
      }
    }
    ksort($out);
    return array_values($out);
  }

}

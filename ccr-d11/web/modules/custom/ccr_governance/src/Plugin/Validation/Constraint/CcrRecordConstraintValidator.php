<?php

declare(strict_types=1);

namespace Drupal\ccr_governance\Plugin\Validation\Constraint;

use Drupal\ccr_governance\CcrModel;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates CCR records.
 *
 * Always: stable key format, uniqueness per bundle, and the lock after first
 * approval (spec 6).
 *
 * From in_review onwards: the bundle's conditional rules (one_of,
 * required_if, scoped_messages, metrics_from_engagement, skill rules).
 *
 * On approved: fields required for approval (approver-owned governance
 * fields; verification fields on fragments, spec 9 and 13), min_count rules
 * and client naming where a client is referenced (spec 7).
 *
 * Drafts are deliberately lenient: a draft is "being written".
 */
final class CcrRecordConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  private const KEY_PATTERN = '/^[a-z0-9_]+\.[a-z0-9]+(?:-[a-z0-9]+)*$/';

  private const SKILL_BODY_TOOLS = ['ccr_list_claims', 'ccr_log_rendition'];

  public function __construct(
    private readonly CcrModel $model,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountProxyInterface $currentUser,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('ccr_governance.model'),
      $container->get('entity_type.manager'),
      $container->get('current_user'),
    );
  }

  public function validate(mixed $entity, Constraint $constraint): void {
    if ($entity instanceof NodeInterface && $this->model->isCcrBundle($entity->bundle())) {
      $this->validateKey($entity, 'node', 'type', 'nid');
      $this->validateNode($entity);
    }
    elseif ($entity instanceof TermInterface && str_starts_with($entity->bundle(), 't_') && $entity->hasField('field_ccr_key')) {
      $this->validateKey($entity, 'taxonomy_term', 'vid', 'tid');
    }
  }

  private function validateKey(FieldableEntityInterface $entity, string $entityTypeId, string $bundleKey, string $idKey): void {
    $key = (string) $entity->get('field_ccr_key')->value;
    if ($key === '') {
      // Generated from the title on save.
      return;
    }
    $base = $this->model->shortName($entity->bundle());
    if (!preg_match(self::KEY_PATTERN, $key) || !str_starts_with($key, "$base.")) {
      $this->context->buildViolation('The stable key %key must be lowercase and look like %example.', [
        '%key' => $key,
        '%example' => "$base.example-slug",
      ])->atPath('field_ccr_key')->addViolation();
      return;
    }
    $storage = $this->entityTypeManager->getStorage($entityTypeId);
    $query = $storage->getQuery()->accessCheck(FALSE)
      ->condition($bundleKey, $entity->bundle())
      ->condition('field_ccr_key', $key);
    if (!$entity->isNew()) {
      $query->condition($idKey, $entity->id(), '<>');
    }
    if ($query->count()->execute()) {
      $this->context->buildViolation('The stable key %key is already used in this bundle.', ['%key' => $key])
        ->atPath('field_ccr_key')->addViolation();
    }
    if ($entity->isNew() || $this->currentUser->hasPermission('administer ccr keys')) {
      return;
    }
    $original = $storage->loadUnchanged($entity->id());
    $previous = $original ? (string) $original->get('field_ccr_key')->value : '';
    if ($previous !== '' && $previous !== $key && ($entityTypeId === 'taxonomy_term' || $this->wasEverApproved((int) $entity->id()))) {
      $this->context->buildViolation('The stable key %key is locked. Only a CCR admin can change it.', ['%key' => $previous])
        ->atPath('field_ccr_key')->addViolation();
    }
  }

  private function validateNode(NodeInterface $node): void {
    $state = $node->hasField('moderation_state') ? (string) $node->get('moderation_state')->value : 'draft';
    if (in_array($state, ['draft', 'retired', ''], TRUE)) {
      return;
    }
    $approving = $state === 'approved';

    foreach ($this->model->rules($node->bundle()) as $rule) {
      $stage = $rule['stage'] ?? ($rule['type'] === 'min_count' ? 'approval' : 'submit');
      if ($stage === 'approval' && !$approving) {
        continue;
      }
      $this->applyRule($node, $rule);
    }

    if (!$approving) {
      return;
    }
    foreach ($this->model->fieldConfigs('node', $node->bundle()) as $name => $field) {
      // Review by defaults on approval (EntityHooks::ensureReviewDate, spec 7:
      // "defaults to the approval date plus 6 or 12 months"). The default is
      // set on save, after validation, so an empty value is not a violation
      // here; without this an approver had to type a date the form says is
      // filled in for them.
      if ($name === 'field_review_by') {
        continue;
      }
      if (!empty($field->getThirdPartySetting('ccr_governance', 'required_for_approval')) && $node->get($name)->isEmpty()) {
        $this->context->buildViolation('%field is required before approval.', ['%field' => $field->getLabel()])
          ->atPath($name)->addViolation();
      }
    }
  }

  private function applyRule(NodeInterface $node, array $rule): void {
    $fields = array_values(array_filter($rule['fields'] ?? [], fn(string $f) => $f === 'title' || $node->hasField($f)));
    switch ($rule['type'] ?? '') {
      case 'one_of':
        foreach ($fields as $f) {
          if (!$node->get($f)->isEmpty()) {
            return;
          }
        }
        $this->context->buildViolation('Set at least one of: %fields.', ['%fields' => $this->labels($node, $fields)])
          ->atPath($fields[0] ?? '')->addViolation();
        return;

      case 'required_if':
        if (!$this->conditionHolds($node, $rule)) {
          return;
        }
        foreach ($fields as $f) {
          if ($node->get($f)->isEmpty()) {
            $this->context->buildViolation('%field is required here (%when).', [
              '%field' => $this->labels($node, [$f]),
              '%when' => $this->describeCondition($node, $rule),
            ])->atPath($f)->addViolation();
          }
        }
        return;

      case 'min_count':
        foreach ($fields as $f) {
          $count = $node->get($f)->count();
          if ($count < (int) $rule['count']) {
            $this->context->buildViolation('%field needs at least @min values before approval (has @n).', [
              '%field' => $this->labels($node, [$f]),
              '@min' => (int) $rule['count'],
              '@n' => $count,
            ])->atPath($f)->addViolation();
          }
        }
        return;

      case 'scoped_messages':
        $scope = $node->get($rule['scope_field'])->target_id;
        foreach ($fields as $f) {
          foreach ($node->get($f)->referencedEntities() as $message) {
            if ((string) $message->get($rule['message_scope_field'])->target_id !== (string) $scope) {
              $this->context->buildViolation('Message %label is not scoped to this record\'s %scope.', [
                '%label' => $message->label(),
                '%scope' => $this->labels($node, [$rule['scope_field']]),
              ])->atPath($f)->addViolation();
            }
          }
        }
        return;

      case 'metrics_from_engagement':
        $engagement = $node->get($rule['scope_field'])->target_id;
        foreach ($fields as $f) {
          foreach ($node->get($f)->referencedEntities() as $metric) {
            if ((string) $metric->get('field_ref_engagement')->target_id !== (string) $engagement) {
              $this->context->buildViolation('Metric %label does not come from this case study\'s engagement.', ['%label' => $metric->label()])
                ->atPath($f)->addViolation();
            }
          }
        }
        return;

      case 'kebab_title':
        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', (string) $node->getTitle())) {
          $this->context->buildViolation('Skill names are kebab-case, for example company-overview-deck.')
            ->atPath('title')->addViolation();
        }
        return;

      case 'skill_body_rules':
        // Spec 11 "Skill body rules": fetch only through the CCR, use
        // claims verbatim, log every rendition.
        $body = (string) $node->get('field_skill_body')->value;
        $missing = [];
        if (!str_contains($body, 'ccr_get_context_bundle') && !str_contains($body, 'ccr_search')) {
          $missing[] = 'ccr_get_context_bundle or ccr_search';
        }
        foreach (self::SKILL_BODY_TOOLS as $tool) {
          if (!str_contains($body, $tool)) {
            $missing[] = $tool;
          }
        }
        if ($missing) {
          $this->context->buildViolation('The skill body must instruct Claude to call %tools.', ['%tools' => implode(', ', $missing)])
            ->atPath('field_skill_body')->addViolation();
        }
        return;
    }
  }

  private function conditionHolds(NodeInterface $node, array $rule): bool {
    $field = $rule['when_field'] ?? '';
    if (!$node->hasField($field)) {
      return FALSE;
    }
    $operator = $rule['operator'] ?? 'in';
    if ($operator === 'filled') {
      return !$node->get($field)->isEmpty();
    }
    $values = array_map('strval', array_column($node->get($field)->getValue(), 'value'));
    $hit = (bool) array_intersect($values, $rule['values'] ?? []);
    return $operator === 'in' ? $hit : ($values !== [] && !$hit);
  }

  private function describeCondition(NodeInterface $node, array $rule): string {
    $label = $this->labels($node, [$rule['when_field']]);
    return match ($rule['operator'] ?? 'in') {
      'filled' => "$label is set",
      'not_in' => "$label is not " . implode(' or ', $rule['values'] ?? []),
      default => "$label is " . implode(' or ', $rule['values'] ?? []),
    };
  }

  private function labels(NodeInterface $node, array $fields): string {
    return implode(', ', array_map(
      fn(string $f) => $f === 'title' ? 'Title' : (string) $node->getFieldDefinition($f)->getLabel(),
      $fields,
    ));
  }

  private function wasEverApproved(int $nid): bool {
    return (bool) $this->entityTypeManager->getStorage('content_moderation_state')->getQuery()
      ->accessCheck(FALSE)
      ->allRevisions()
      ->condition('content_entity_type_id', 'node')
      ->condition('content_entity_id', $nid)
      ->condition('moderation_state', ['approved', 'needs_refresh'], 'IN')
      ->count()
      ->execute();
  }

}

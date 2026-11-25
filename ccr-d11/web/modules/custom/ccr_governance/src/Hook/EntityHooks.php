<?php

declare(strict_types=1);

namespace Drupal\ccr_governance\Hook;

use Drupal\ccr_governance\Automation;
use Drupal\ccr_governance\CcrModel;
use Drupal\ccr_governance\Retrievability;
use Drupal\Component\Transliteration\TransliterationInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\field\FieldConfigInterface;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Stable keys, review dates, constraints and workflow side effects.
 */
final class EntityHooks {

  public function __construct(
    private readonly CcrModel $model,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'transliteration')]
    private readonly TransliterationInterface $transliteration,
    private readonly Retrievability $retrievability,
    private readonly Automation $automation,
  ) {}

  /**
   * Adds the record-level CCR constraint to nodes and terms.
   */
  #[Hook('entity_type_alter')]
  public function entityTypeAlter(array &$entity_types): void {
    foreach (['node', 'taxonomy_term'] as $id) {
      if (isset($entity_types[$id])) {
        /** @var \Drupal\Core\Entity\EntityTypeInterface $type */
        $type = $entity_types[$id];
        $type->addConstraint('CcrRecord');
      }
    }
  }

  /**
   * Turns field metadata into constraints: plain-text limits, per-bundle
   * cardinality caps on shared storages, and reference filters.
   */
  #[Hook('entity_bundle_field_info_alter')]
  public function bundleFieldInfoAlter(array &$fields, EntityTypeInterface $entity_type, string $bundle): void {
    if (!in_array($entity_type->id(), ['node', 'taxonomy_term'], TRUE)) {
      return;
    }
    foreach ($fields as $name => $field) {
      if (!$field instanceof FieldConfigInterface) {
        continue;
      }
      $meta = $field->getThirdPartySettings('ccr_governance');
      if (!empty($meta['max_length'])) {
        $field->addPropertyConstraints('value', ['Length' => ['max' => (int) $meta['max_length']]]);
      }
      if (!empty($meta['max_values'])) {
        $field->addConstraint('Count', ['max' => (int) $meta['max_values']]);
      }
      if (!empty($meta['ref_filter']['field'])) {
        $field->addConstraint('CcrRefFilter', [
          'field' => $meta['ref_filter']['field'],
          'values' => $meta['ref_filter']['values'] ?? [],
        ]);
      }
    }
  }

  #[Hook('entity_presave')]
  public function presave(EntityInterface $entity): void {
    if ($entity instanceof NodeInterface && $this->model->isCcrBundle($entity->bundle())) {
      $this->ensureTitle($entity);
      $this->ensureKey($entity, $this->model->shortName($entity->bundle()), 'node', 'type');
      $this->ensureReviewDate($entity);
    }
    elseif ($entity instanceof TermInterface && str_starts_with($entity->bundle(), 't_') && $entity->hasField('field_ccr_key')) {
      $this->ensureKey($entity, $this->model->shortName($entity->bundle()), 'taxonomy_term', 'vid');
    }
  }

  #[Hook('node_update')]
  public function nodeUpdate(NodeInterface $node): void {
    if (!$this->model->isCcrBundle($node->bundle()) || !$node->isDefaultRevision()) {
      return;
    }
    $state = $node->get('moderation_state')->value;
    $before = $this->originalState($node);
    if ($state === $before) {
      return;
    }
    if ($state === 'approved' && $node->bundle() === 'f_claim') {
      $this->automation->retireSupersededClaims($node);
    }
    if ($state === 'retired' && $this->model->layer($node->bundle()) === 'domain') {
      $this->automation->reportUsageOnRetire($node);
    }
  }

  #[Hook('cron')]
  public function cron(): void {
    $this->automation->run();
  }

  #[Hook('mail')]
  public function mail(string $key, array &$message, array $params): void {
    $message['subject'] = $params['subject'] ?? 'CCR notice';
    $message['body'][] = $params['body'] ?? '';
  }

  /**
   * f_team_role labels are generated: person, role, engagement (spec 9).
   */
  private function ensureTitle(NodeInterface $node): void {
    if ($node->bundle() !== 'f_team_role' || trim((string) $node->getTitle()) !== '') {
      return;
    }
    $person = $node->get('field_ref_person')->entity?->label() ?? 'Unknown person';
    $role = (string) $node->get('field_role')->value;
    $node->setTitle(trim("$person, $role", ', '));
  }

  /**
   * Generates a stable key from the title when none was given.
   */
  private function ensureKey(FieldableEntityInterface $entity, string $base, string $entityTypeId, string $bundleKey): void {
    if (!$entity->get('field_ccr_key')->isEmpty()) {
      return;
    }
    $slug = $this->slug((string) $entity->label()) ?: 'record';
    $candidate = "$base.$slug";
    $storage = $this->entityTypeManager->getStorage($entityTypeId);
    for ($i = 2; $i < 1000; $i++) {
      $query = $storage->getQuery()->accessCheck(FALSE)
        ->condition($bundleKey, $entity->bundle())
        ->condition('field_ccr_key', $candidate);
      if (!$entity->isNew()) {
        $query->condition($entityTypeId === 'node' ? 'nid' : 'tid', $entity->id(), '<>');
      }
      if (!$query->count()->execute()) {
        break;
      }
      $candidate = "$base.$slug-$i";
    }
    $entity->set('field_ccr_key', $candidate);
  }

  /**
   * Sets Review by when a record enters approved without a future date.
   */
  private function ensureReviewDate(NodeInterface $node): void {
    if (!$node->hasField('field_review_by') || $node->get('moderation_state')->value !== 'approved') {
      return;
    }
    $current = $node->get('field_review_by')->value;
    // Only when entering approved (approve, re-approve). An approved record
    // whose date passes must not be renewed by an unrelated save; the daily
    // automation moves it to needs_refresh instead.
    $entering = $node->isNew() || $this->originalState($node) !== 'approved';
    if ($current !== NULL && ($current >= $this->retrievability->today() || !$entering)) {
      return;
    }
    $months = $this->model->reviewMonths($node->bundle());
    $date = (new \DateTimeImmutable($this->retrievability->today()))->modify("+$months months");
    $node->set('field_review_by', $date->format('Y-m-d'));
  }

  public function slug(string $text): string {
    $text = $this->transliteration->transliterate($text, 'en', '');
    $text = strtolower($text);
    $text = preg_replace('/[^a-z0-9]+/', '-', $text);
    return substr(trim((string) $text, '-'), 0, 100);
  }

  private function originalState(NodeInterface $node): ?string {
    $original = method_exists($node, 'getOriginal') ? $node->getOriginal() : ($node->original ?? NULL);
    if (!$original instanceof NodeInterface) {
      return NULL;
    }
    // The original of a new default revision may be an older pending draft;
    // what matters is the state of the previous default revision.
    return $original->get('moderation_state')->value;
  }

  /**
   * Whether a field definition is one of the shared governance fields.
   */
  public static function isGovernanceField(FieldDefinitionInterface $field): bool {
    return $field instanceof FieldConfigInterface && !empty($field->getThirdPartySetting('ccr_governance', 'governance'));
  }

}

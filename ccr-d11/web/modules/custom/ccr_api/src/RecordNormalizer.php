<?php

declare(strict_types=1);

namespace Drupal\ccr_api;

use Drupal\ccr_governance\CcrModel;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\field\FieldConfigInterface;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Turns a node into the neutral CCR record every channel reads.
 *
 * The repository owns its export: MCP tools, the context bundle and the
 * JSON-LD export read records from here and never Drupal field names.
 * References are returned as stable keys, and every record carries its
 * stable URI (spec 22).
 *
 * Client naming (spec 14 step 4): a client that is anonymized in the
 * current response is emitted with its anonymized label as title, no logo,
 * no CRM ID, and an opaque key, so neither the record nor a reference to it
 * reveals the name.
 */
final class RecordNormalizer {

  /**
   * Client node IDs to anonymize in the current response.
   *
   * @var array<int, true>
   */
  private array $anonymize = [];

  public function __construct(
    private readonly CcrModel $model,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'file_url_generator')]
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
  ) {}

  /**
   * Sets the clients to anonymize for the response being built.
   *
   * @param int[] $nids
   */
  public function setAnonymizedClients(array $nids): void {
    $this->anonymize = array_fill_keys(array_map('intval', $nids), TRUE);
  }

  public function isAnonymized(NodeInterface $node): bool {
    if ($node->bundle() !== 'd_client') {
      return FALSE;
    }
    return isset($this->anonymize[(int) $node->id()]) || $node->get('field_client_naming')->value !== 'named';
  }

  /**
   * The key a record is published under in this response.
   */
  public function publicKey(NodeInterface $node): string {
    if ($this->isAnonymized($node)) {
      return 'client.anonymized-' . substr(hash('sha256', 'ccr-client-' . $node->uuid()), 0, 10);
    }
    return (string) $node->get('field_ccr_key')->value;
  }

  /**
   * Normalizes a record.
   *
   * @param \Drupal\node\NodeInterface $node
   *   A CCR node.
   * @param callable|null $includeReference
   *   Called with each referenced node; return FALSE to leave it out (for
   *   example because it failed the governance filter).
   */
  public function normalize(NodeInterface $node, ?callable $includeReference = NULL): array {
    $bundle = $node->bundle();
    $anonymized = $this->isAnonymized($node);
    $key = $this->publicKey($node);
    $meta = $this->model->bundleMeta($bundle);

    $record = [
      'id' => $this->model->uri($bundle, $key),
      'key' => $key,
      'bundle' => $bundle,
      'layer' => $this->model->layer($bundle),
      'schema_type' => $meta['schema_org'] ?? '',
      'revision_id' => (int) $node->getRevisionId(),
      'title' => $anonymized ? (string) $node->get('field_anonymized_label')->value : (string) $node->label(),
      'fields' => [],
      'references' => [],
      'governance' => [],
    ];
    if ($anonymized) {
      $record['anonymized'] = TRUE;
    }

    foreach ($this->model->fieldConfigs('node', $bundle) as $name => $field) {
      if ($name === 'field_ccr_key' || $name === 'field_governance_notes' || $name === 'field_owner') {
        continue;
      }
      if ($anonymized && in_array($name, ['field_logo', 'field_crm_id'], TRUE)) {
        continue;
      }
      $value = $this->fieldValue($node, $field, $includeReference);
      if ($value === NULL || $value === []) {
        continue;
      }
      $public = preg_replace('/^field_/', '', $name);
      if (!empty($field->getThirdPartySetting('ccr_governance', 'governance'))) {
        $record['governance'][$public] = $value;
      }
      elseif ($field->getType() === 'entity_reference' && in_array($field->getSetting('target_type'), ['node', 'taxonomy_term'], TRUE)) {
        $record['references'][$public] = $value;
      }
      else {
        $record['fields'][$public] = $value;
      }
    }
    return $record;
  }

  /**
   * A short summary used in search results and listings.
   */
  public function summary(NodeInterface $node): array {
    $text = '';
    foreach (['field_definition', 'field_claim_statement', 'field_message_text', 'field_benefit', 'field_answer', 'field_thesis', 'field_problem_statement', 'field_intent', 'field_result_summary', 'field_skill_description', 'field_rule_text'] as $f) {
      if ($node->hasField($f) && !$node->get($f)->isEmpty()) {
        $text = (string) $node->get($f)->value;
        break;
      }
    }
    $key = $this->publicKey($node);
    return [
      'id' => $this->model->uri($node->bundle(), $key),
      'key' => $key,
      'bundle' => $node->bundle(),
      'title' => $this->isAnonymized($node) ? (string) $node->get('field_anonymized_label')->value : (string) $node->label(),
      'summary' => mb_substr($text, 0, 300),
      'revision_id' => (int) $node->getRevisionId(),
    ];
  }

  public function termKey(TermInterface $term): string {
    return (string) ($term->hasField('field_ccr_key') ? $term->get('field_ccr_key')->value : '') ?: 'term.' . $term->id();
  }

  private function fieldValue(NodeInterface $node, FieldConfigInterface $field, ?callable $includeReference): mixed {
    $items = $node->get($field->getName());
    if ($items->isEmpty()) {
      return NULL;
    }
    $multiple = $field->getFieldStorageDefinition()->getCardinality() !== 1;
    $values = [];
    switch ($field->getType()) {
      case 'entity_reference':
        $targetType = $field->getSetting('target_type');
        foreach ($items->referencedEntities() as $target) {
          if ($targetType === 'node') {
            if ($includeReference && $includeReference($target) === FALSE) {
              continue;
            }
            $values[] = $this->publicKey($target);
          }
          elseif ($targetType === 'taxonomy_term') {
            $values[] = $this->termKey($target);
          }
          elseif ($targetType === 'media') {
            $values[] = $this->media($target);
          }
          elseif ($targetType === 'user') {
            $values[] = $target->getDisplayName();
          }
        }
        break;

      case 'link':
        foreach ($items as $item) {
          $values[] = $item->uri;
        }
        break;

      case 'boolean':
        foreach ($items as $item) {
          $values[] = (bool) $item->value;
        }
        break;

      case 'integer':
        foreach ($items as $item) {
          $values[] = (int) $item->value;
        }
        break;

      case 'decimal':
        foreach ($items as $item) {
          $values[] = (float) $item->value;
        }
        break;

      default:
        foreach ($items as $item) {
          $values[] = $item->value;
        }
    }
    $values = array_values(array_filter($values, fn($v) => $v !== NULL && $v !== ''));
    if (!$values) {
      return NULL;
    }
    return $multiple ? $values : $values[0];
  }

  private function media($media): array {
    $source = $media->getSource();
    $fieldName = $source->getConfiguration()['source_field'] ?? NULL;
    $out = ['name' => $media->label()];
    if ($fieldName && $media->hasField($fieldName) && ($file = $media->get($fieldName)->entity)) {
      $out['url'] = $this->fileUrlGenerator->generateAbsoluteString($file->getFileUri());
      $out['mime'] = $file->getMimeType();
      if ($alt = $media->get($fieldName)->alt ?? NULL) {
        $out['alt'] = $alt;
      }
    }
    return $out;
  }

}

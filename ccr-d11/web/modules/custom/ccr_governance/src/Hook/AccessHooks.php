<?php

declare(strict_types=1);

namespace Drupal\ccr_governance\Hook;

use Drupal\ccr_governance\CcrModel;
use Drupal\ccr_governance\GovernanceContext;
use Drupal\ccr_governance\RefusalLog;
use Drupal\ccr_governance\Retrievability;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Database\Query\AlterableInterface;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;

/**
 * The governance filter as a query and entity access layer (spec 14).
 *
 * Nothing here applies on admin HTML routes: the filter switches on only
 * while a governed interface has opened a GovernanceContext.
 */
final class AccessHooks {

  public function __construct(
    private readonly GovernanceContext $context,
    private readonly Retrievability $retrievability,
    private readonly CcrModel $model,
    private readonly RefusalLog $refusalLog,
  ) {}

  /**
   * Entity-level filter: individual reads, JSON:API includes, MCP loads.
   */
  #[Hook('node_access')]
  public function nodeAccess(NodeInterface $node, string $operation, AccountInterface $account): AccessResultInterface {
    if (!$this->context->isGoverned() || !$this->model->isCcrBundle($node->bundle())) {
      return AccessResult::neutral();
    }
    if ($operation !== 'view') {
      // Governed interfaces are read-only (JSON:API is in read-only mode and
      // MCP tools never write nodes).
      return AccessResult::forbidden('Governed interfaces are read-only.')->setCacheMaxAge(0);
    }
    $failed = $this->retrievability->check($node);
    if ($failed === NULL && ($failures = $this->retrievability->assemblyFailures($node))) {
      $failed = 'required_reference:' . $failures[0]['field'];
      $this->refusalLog->log($node, $failed, $this->context);
    }
    if ($failed !== NULL) {
      return AccessResult::forbidden("Governance filter: $failed")->setCacheMaxAge(0);
    }
    if ($node->hasField('field_sensitivity') && $node->get('field_sensitivity')->value === 'restricted') {
      // Spec 18: audit every access to restricted content.
      $this->refusalLog->log($node, 'restricted_access', $this->context);
    }
    return AccessResult::neutral()->setCacheMaxAge(0);
  }

  /**
   * Query-level filter: JSON:API collections, entity queries, Views.
   */
  #[Hook('query_node_access_alter')]
  public function queryNodeAccessAlter(AlterableInterface $query): void {
    if (!$query instanceof SelectInterface || !$this->context->isGoverned()) {
      return;
    }
    foreach ($query->getTables() as $alias => $table) {
      if (in_array($table['table'] ?? NULL, ['node_field_data', 'node'], TRUE) && empty($table['join type'])) {
        $this->retrievability->applyToQuery($query, $alias);
        return;
      }
    }
  }

  /**
   * Field-level filter.
   *
   * Governance notes never leave the CCR. Anonymized clients lose their
   * name, logo and CRM ID (consumers use field_anonymized_label instead).
   * The MCP and the context bundle go further and substitute the label.
   */
  #[Hook('entity_field_access')]
  public function fieldAccess(string $operation, FieldDefinitionInterface $field, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    if ($operation !== 'view' || !$this->context->isGoverned() || $field->getTargetEntityTypeId() !== 'node') {
      return AccessResult::neutral();
    }
    $name = $field->getName();
    if ($name === 'field_governance_notes') {
      return AccessResult::forbidden()->setCacheMaxAge(0);
    }
    $entity = $items?->getEntity();
    if ($entity instanceof NodeInterface && $entity->bundle() === 'd_client'
      && in_array($name, ['title', 'field_logo', 'field_crm_id'], TRUE)
      && $entity->get('field_client_naming')->value !== 'named') {
      return AccessResult::forbidden()->setCacheMaxAge(0);
    }
    return AccessResult::neutral();
  }

}

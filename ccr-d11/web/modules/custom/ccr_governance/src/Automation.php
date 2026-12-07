<?php

declare(strict_types=1);

namespace Drupal\ccr_governance;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\node\NodeInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The five workflow automations of spec 13.
 *
 * The spec names ECA for these. They are implemented in code instead, so
 * they are versioned, reviewed and covered by kernel tests rather than held
 * in ECA model configuration; see docs/build-notes.md.
 *
 *  1. Daily: approved records past field_review_by -> needs_refresh, owner
 *     notified.
 *  2. 30 days before field_review_by: owner notified.
 *  3. On retire of a domain record: referencing records reported.
 *  4. Contract vehicles and credentials past field_valid_until -> retired.
 *  5. On approval of an f_claim: claims it supersedes -> retired.
 */
final class Automation {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly Retrievability $retrievability,
    private readonly CcrModel $model,
    #[Autowire(service: 'plugin.manager.mail')]
    private readonly MailManagerInterface $mailManager,
    private readonly StateInterface $state,
    private readonly MessengerInterface $messenger,
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly TimeInterface $time,
    private readonly RefusalLog $refusalLog,
    private readonly LoggerInterface $logger,
  ) {}

  public function run(): void {
    $this->flagPastReview();
    $this->noticeUpcomingReview();
    $this->retireExpired();
    $days = (int) ($this->configFactory->get('ccr_governance.settings')->get('refusal_log_retention_days') ?? 365);
    $this->refusalLog->purgeOlderThan($days);
  }

  /**
   * Automation 1.
   *
   * @return string[]
   *   Keys of the records flagged.
   */
  public function flagPastReview(): array {
    $flagged = [];
    foreach ($this->approvedWhere('field_review_by', $this->retrievability->today(), '<') as $node) {
      $this->transition($node, 'needs_refresh', 'Review date passed (automation).');
      $flagged[] = $this->retrievability->key($node);
      $this->notifyOwner($node, 'needs_refresh',
        sprintf('CCR record needs refresh: %s', $node->label()),
        sprintf("The review date of \"%s\" (%s) has passed. It is excluded from generation until an approver re-approves it.", $node->label(), $this->retrievability->key($node)));
    }
    return $flagged;
  }

  /**
   * Automation 2. Notifies each owner once per review date.
   *
   * @return string[]
   */
  public function noticeUpcomingReview(): array {
    $days = (int) ($this->configFactory->get('ccr_governance.settings')->get('review_notice_days') ?? 30);
    $limit = (new \DateTimeImmutable($this->retrievability->today()))->modify("+$days days")->format('Y-m-d');
    $noticed = [];
    foreach ($this->approvedWhere('field_review_by', $limit, '<=') as $node) {
      $marker = 'ccr_governance.review_notice.' . $node->id() . '.' . $node->get('field_review_by')->value;
      if ($this->state->get($marker)) {
        continue;
      }
      $this->state->set($marker, TRUE);
      $noticed[] = $this->retrievability->key($node);
      $this->notifyOwner($node, 'review_due',
        sprintf('CCR record due for review: %s', $node->label()),
        sprintf('"%s" (%s) is due for review by %s.', $node->label(), $this->retrievability->key($node), $node->get('field_review_by')->value));
    }
    return $noticed;
  }

  /**
   * Automation 4.
   *
   * @return string[]
   */
  public function retireExpired(): array {
    $bundles = $this->configFactory->get('ccr_governance.settings')->get('auto_retire_bundles') ?? [];
    if (!$bundles) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('type', $bundles, 'IN')
      ->condition('field_valid_until', $this->retrievability->today(), '<')
      ->execute();
    $retired = [];
    foreach ($storage->loadMultiple($ids) as $node) {
      if ($node->get('moderation_state')->value === 'retired') {
        continue;
      }
      $this->transition($node, 'retired', 'Validity period ended (automation).');
      $retired[] = $this->retrievability->key($node);
    }
    return $retired;
  }

  /**
   * Automation 5. Retires every claim whose "Superseded by" is this claim.
   */
  public function retireSupersededClaims(NodeInterface $claim): void {
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('type', 'f_claim')
      ->condition('field_ref_superseded_by', $claim->id())
      ->execute();
    foreach ($storage->loadMultiple($ids) as $old) {
      if ($old->id() !== $claim->id() && $old->get('moderation_state')->value !== 'retired') {
        $this->transition($old, 'retired', sprintf('Superseded by %s (automation).', $this->retrievability->key($claim)));
      }
    }
  }

  /**
   * Automation 3. Lists every record that references a retired domain record.
   *
   * @return string[]
   */
  public function reportUsageOnRetire(NodeInterface $node): array {
    $sources = [];
    if ($this->moduleHandler->moduleExists('entity_usage')) {
      /** @var \Drupal\entity_usage\EntityUsageInterface $usage */
      $usage = \Drupal::service('entity_usage.usage');
      foreach ($usage->listSources($node) as $type => $byId) {
        if ($type !== 'node') {
          continue;
        }
        foreach ($this->entityTypeManager->getStorage('node')->loadMultiple(array_keys($byId)) as $source) {
          $sources[] = sprintf('%s (%s)', $source->label(), $this->retrievability->key($source));
        }
      }
    }
    if ($sources) {
      $this->messenger->addWarning(sprintf('"%s" is retired but still referenced by: %s. Those records will fail any required-reference check until updated.', $node->label(), implode('; ', $sources)));
    }
    $this->logger->notice('Retired @key; referenced by @n records: @list', [
      '@key' => $this->retrievability->key($node),
      '@n' => count($sources),
      '@list' => implode('; ', $sources) ?: 'none',
    ]);
    return $sources;
  }

  /**
   * Moves the default revision to a new state as a new revision.
   */
  public function transition(NodeInterface $node, string $state, string $log): void {
    $storage = $this->entityTypeManager->getStorage('node');
    /** @var \Drupal\node\NodeInterface $default */
    $default = $storage->load($node->id());
    $revision = $storage->createRevision($default, TRUE);
    $revision->set('moderation_state', $state);
    $revision->setRevisionLogMessage($log);
    $revision->setRevisionCreationTime($this->time->getRequestTime());
    $revision->setSyncing(FALSE);
    $revision->save();
  }

  /**
   * Approved default revisions whose date field compares to $date.
   *
   * @return \Drupal\node\NodeInterface[]
   */
  private function approvedWhere(string $field, string $date, string $operator): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('type', $this->model->bundles(), 'IN')
      ->condition($field, $date, $operator)
      ->execute();
    return array_filter(
      $storage->loadMultiple($ids),
      fn(NodeInterface $n) => $n->get('moderation_state')->value === 'approved',
    );
  }

  private function notifyOwner(NodeInterface $node, string $key, string $subject, string $body): void {
    $owner = $node->hasField('field_owner') ? $node->get('field_owner')->entity : NULL;
    $this->logger->notice($body);
    if ($owner && $owner->getEmail()) {
      $this->mailManager->mail('ccr_governance', $key, $owner->getEmail(), $owner->getPreferredLangcode(), [
        'subject' => $subject,
        'body' => $body,
      ]);
    }
  }

}

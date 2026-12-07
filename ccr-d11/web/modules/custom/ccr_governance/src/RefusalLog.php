<?php

declare(strict_types=1);

namespace Drupal\ccr_governance;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\node\NodeInterface;
use Psr\Log\LoggerInterface;

/**
 * Records every governance refusal with the record key and failed test.
 *
 * Spec 14 step 6. Rows live in {ccr_governance_refusal}; restricted-record
 * reads that succeed are logged here too (spec 18, "audit every access").
 */
final class RefusalLog {

  /**
   * Refusals already written in this request, to avoid duplicate rows when
   * the same record is access-checked several times.
   *
   * @var array<string, true>
   */
  private array $seen = [];

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly LoggerInterface $logger,
  ) {}

  public function log(NodeInterface $node, string $test, GovernanceContext $context): void {
    $key = (string) ($node->hasField('field_ccr_key') ? $node->get('field_ccr_key')->value : '');
    $this->write($node->bundle(), $key, (int) $node->id(), (int) $node->getRevisionId(), $test, $context);
  }

  public function write(string $bundle, string $key, int $nid, int $vid, string $test, GovernanceContext $context): void {
    $dedupe = implode('|', [$nid, $vid, $test, $context->channel(), $context->use()]);
    if (isset($this->seen[$dedupe])) {
      return;
    }
    $this->seen[$dedupe] = TRUE;
    $this->database->insert('ccr_governance_refusal')->fields([
      'created' => $this->time->getRequestTime(),
      'uid' => $context->userId(),
      'interface' => (string) $context->interface(),
      'channel' => (string) $context->channel(),
      'usage' => (string) $context->use(),
      'bundle' => $bundle,
      'record_key' => $key,
      'nid' => $nid,
      'vid' => $vid,
      'test' => $test,
    ])->execute();
    if ($test !== 'restricted_access') {
      $this->logger->info('Refused @key (@bundle) on @test for channel @channel, use @use.', [
        '@key' => $key ?: $nid,
        '@bundle' => $bundle,
        '@test' => $test,
        '@channel' => (string) $context->channel(),
        '@use' => (string) $context->use(),
      ]);
    }
  }

  /**
   * Rows for one record key, newest first (tests and admin).
   */
  public function forKey(string $key): array {
    return $this->database->select('ccr_governance_refusal', 'r')
      ->fields('r')
      ->condition('record_key', $key)
      ->orderBy('id', 'DESC')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
  }

  public function purgeOlderThan(int $days): void {
    $this->database->delete('ccr_governance_refusal')
      ->condition('created', $this->time->getRequestTime() - $days * 86400, '<')
      ->execute();
  }

}

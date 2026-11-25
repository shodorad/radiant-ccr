<?php

declare(strict_types=1);

namespace Drupal\ccr_api;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\node\NodeInterface;

/**
 * Generation target readiness: records approved versus required (spec 17).
 *
 * Counts are a floor for a credible first render. They are computed against
 * approved records regardless of channel; the context bundle applies the
 * per-channel filter at generation time.
 */
final class Readiness {

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly RecordLookup $lookup,
  ) {}

  public function report(): array {
    $targets = [];
    foreach ($this->configFactory->get('ccr_api.readiness')->get('targets') ?? [] as $target) {
      $rows = [];
      $ready = TRUE;
      foreach ($target['requirements'] as $req) {
        $all = $this->lookup->loadBundle($req['bundle']);
        $matching = array_filter($all, fn(NodeInterface $n) => $this->matches($n, $req));
        $approved = count(array_filter($matching, fn(NodeInterface $n) => $n->get('moderation_state')->value === 'approved'));
        $ok = $approved >= (int) $req['min'];
        $ready = $ready && $ok;
        $rows[] = [
          'label' => $req['label'],
          'bundle' => $req['bundle'],
          'required' => (int) $req['min'],
          'approved' => $approved,
          'in_ccr' => count($matching),
          'ok' => $ok,
        ];
      }
      $targets[] = [
        'id' => $target['id'],
        'label' => $target['label'],
        'assembly' => $target['assembly'] ?? NULL,
        'ready' => $ready,
        'met' => count(array_filter($rows, fn($r) => $r['ok'])),
        'total' => count($rows),
        'requirements' => $rows,
      ];
    }
    return $targets;
  }

  private function matches(NodeInterface $node, array $req): bool {
    if (isset($req['value'])) {
      $values = array_column($node->get($req['value']['field'])->getValue(), 'value');
      if (!in_array($req['value']['value'], $values, TRUE)) {
        return FALSE;
      }
    }
    foreach ($req['filled'] ?? [] as $field) {
      if ($node->get($field)->isEmpty()) {
        return FALSE;
      }
    }
    if (isset($req['ref_key'])) {
      $field = $req['ref_key']['field'];
      if ($field === 'field_ccr_key') {
        return $node->get('field_ccr_key')->value === $req['ref_key']['key'];
      }
      $target = $this->lookup->load($req['ref_key']['key']);
      if (!$target || !in_array((string) $target->id(), array_map('strval', array_column($node->get($field)->getValue(), 'target_id')), TRUE)) {
        return FALSE;
      }
    }
    if (isset($req['term_key'])) {
      $tid = $this->lookup->termByKey($req['term_key']['key']);
      if (!$tid || !in_array((string) $tid, array_map('strval', array_column($node->get($req['term_key']['field'])->getValue(), 'target_id')), TRUE)) {
        return FALSE;
      }
    }
    return TRUE;
  }

}

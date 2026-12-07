<?php

declare(strict_types=1);

namespace Drupal\ccr_api;

use Drupal\ccr_governance\CcrModel;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;

/**
 * Every fact value in the CCR, for "is this already stored somewhere?".
 *
 * Used before a write (FactWriter) and by the duplicate check
 * (scripts/check-duplicates.php). Reads the default revision of every CCR
 * record that is not retired, in any state, because a draft that holds a
 * fact is still a second home for it. Governance fields, keys and owners are
 * not facts and are left out.
 *
 * Scale note: this loads every record. Fine for hundreds; at thousands it
 * should become a search index query.
 */
final class FactIndex {

  /** A value this long is text: compared whole and as text inside text. Shorter values are names. */
  public const TEXT = 40;

  private ?array $entries = NULL;

  /** @var array<string, string[]> key => keys it references or is referenced by. */
  private array $links = [];

  /** @var array<string, string> key => title. */
  private array $titles = [];

  /** @var array<string, string> key => bundle. */
  private array $bundles = [];

  /** @var array<string, array<string, string[]>> key => reference field => keys. */
  private array $refs = [];

  /** Words for the counts a text may restate. */
  private const NUMBERS = ['two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12];

  /** Nouns a count may name, and the bundles the count would be of. */
  private const COUNTED = [
    'service area' => ['d_service'], 'service' => ['d_service'], 'enabler' => ['d_service'],
    'market' => ['d_market'], 'sub-market' => ['d_sub_market'], 'sub market' => ['d_sub_market'],
    'office' => ['d_location'], 'location' => ['d_location'], 'solution' => ['d_solution', 'd_product_line', 'd_product'],
    'leader' => ['d_person'], 'use case' => ['d_use_case'],
  ];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly CcrModel $model,
  ) {}

  public static function normal(string $value): string {
    $value = mb_strtolower(str_replace(['’', '‘'], "'", $value));
    $value = preg_replace('/[^a-z0-9\'%]+/u', ' ', $value);
    return trim(preg_replace('/\s+/', ' ', $value));
  }

  /**
   * @return array<int, array{key: string, bundle: string, state: string, field: string, value: string, mock: bool}>
   */
  public function entries(bool $refresh = FALSE): array {
    if ($this->entries !== NULL && !$refresh) {
      return $this->entries;
    }
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('type', $this->model->bundles(), 'IN')->execute();
    $out = [];
    $this->links = $this->titles = $this->refs = $this->bundles = [];
    $nids = [];
    foreach (array_chunk(array_values($ids), 100) as $chunk) {
      foreach ($storage->loadMultiple($chunk) as $node) {
        $nids[$node->id()] = (string) $node->get('field_ccr_key')->value;
      }
      $storage->resetCache($chunk);
    }
    foreach (array_chunk(array_keys($nids), 100) as $chunk) {
      foreach ($storage->loadMultiple($chunk) as $node) {
        if ($node->hasField('moderation_state') && $node->get('moderation_state')->value === 'retired') {
          continue;
        }
        // Every live record's links count (an assembly reaches the facts it
        // uses); only domain and fragment records contribute values.
        $key = $nids[$node->id()];
        $out = array_merge($out, $this->fromNode($node));
        $this->titles[$key] = (string) $node->label();
        $this->bundles[$key] = $node->bundle();
        foreach ($this->model->nodeReferenceFields($node->bundle()) as $name => $config) {
          // Owning organization and the like are governance, not a fact link.
          if (!empty($config->getThirdPartySetting('ccr_governance', 'governance'))) {
            continue;
          }
          foreach ($node->get($name) as $item) {
            $target = $nids[$item->target_id] ?? NULL;
            if ($target) {
              $this->refs[$key][$name][] = $target;
              $this->links[$key][] = $target;
              $this->links[$target][] = $key;
            }
          }
        }
      }
      $storage->resetCache($chunk);
    }
    return $this->entries = $out;
  }

  /** @return array<string, string> */
  public function titles(): array {
    $this->entries();
    return $this->titles;
  }

  /** @return array<string, array<string, string[]>> */
  public function references(): array {
    $this->entries();
    return $this->refs;
  }

  /**
   * Facts that a text restates although they live in other records.
   *
   *  - restated_list: the text names two or more records it is linked to
   *    (a market naming its sub-markets), or three or more records of one
   *    bundle it is not linked to (an organization listing the markets). A
   *    list of records is held by the records and their references.
   *  - restated_count: the text states how many of something there are ("six
   *    service areas"). A count is derived from the records.
   *
   * Naming one linked record (a use case naming its sub-market) is context,
   * and naming an organization is identity: neither is reported.
   *
   * @return array<int, array{rule: string, detail: string, others?: string[]}>
   */
  public function restatements(string $key, string $text): array {
    $this->entries();
    $haystack = ' ' . self::normal($text) . ' ';
    $linked = array_flip(array_unique($this->links[$key] ?? []));
    $named = [];
    foreach ($this->titles as $other => $title) {
      $bundle = $this->bundles[$other] ?? '';
      if ($other === $key || $bundle === 'd_organization') {
        continue;
      }
      $title = self::normal($title);
      if (mb_strlen($title) >= 4 && str_contains($haystack, " $title ")) {
        $named[isset($linked[$other]) ? 'linked' : $bundle][] = $other;
      }
    }
    $out = [];
    foreach ($named as $group => $others) {
      $others = array_values(array_unique($others));
      if (($group === 'linked' && count($others) >= 2) || ($group !== 'linked' && count($others) >= 3)) {
        $names = implode(', ', array_map(fn($k) => '"' . $this->titles[$k] . '"', $others));
        $out[] = ['rule' => 'restated_list', 'others' => $others, 'detail' => ($group === 'linked' ? 'lists linked records ' : "lists $group records ") . $names];
      }
    }
    $words = implode('|', array_merge(array_keys(self::NUMBERS), ['\\d+']));
    $nouns = implode('|', array_map(fn($n) => preg_quote($n, '/'), array_keys(self::COUNTED)));
    if (preg_match_all("/\\b($words)\\s+(?:[a-z]+\\s+)?($nouns)s\\b/", $haystack, $m, PREG_SET_ORDER)) {
      foreach ($m as $match) {
        $out[] = ['rule' => 'restated_count', 'detail' => "states the count \"{$match[0]}\", which the records themselves give"];
      }
    }
    return $out;
  }

  /** @return array<int, array> */
  public function fromNode(NodeInterface $node): array {
    $state = $node->hasField('moderation_state') ? (string) $node->get('moderation_state')->value : '';
    // Facts live in domain and fragment records. Assemblies hold intent and
    // references; generation records hold rules. Neither is a fact.
    if ($state === 'retired' || !in_array($this->model->layer($node->bundle()), ['domain', 'fragment'], TRUE)) {
      return [];
    }
    $key = (string) $node->get('field_ccr_key')->value;
    $notes = $node->hasField('field_governance_notes') ? (string) $node->get('field_governance_notes')->value : '';
    $mock = str_contains($notes, 'MOCK') || str_contains((string) $node->label(), '(mock)') || str_starts_with((string) $node->label(), '[MOCK]');
    $base = ['key' => $key, 'bundle' => $node->bundle(), 'state' => $state, 'mock' => $mock];
    $out = [['field' => 'title', 'value' => (string) $node->label()] + $base];
    foreach ($this->model->fieldConfigs('node', $node->bundle()) as $name => $config) {
      if (!empty($config->getThirdPartySetting('ccr_governance', 'governance')) || $name === 'field_ccr_key') {
        continue;
      }
      if (!in_array($config->getType(), ['string', 'string_long', 'text', 'text_long', 'text_with_summary', 'integer', 'decimal'], TRUE)) {
        continue;
      }
      foreach ($node->get($name) as $item) {
        $value = trim((string) $item->value);
        if ($value !== '' && !preg_match('/^\s*(PLACEHOLDER|\[MOCK\]|\[ASSUMED\])/i', $value)) {
          $out[] = ['field' => preg_replace('/^field_/', '', $name), 'value' => $value] + $base;
        }
      }
    }
    return $out;
  }

  /**
   * Records other than $excludeKey that already hold $value.
   *
   * A title is compared only with titles of the same bundle (two sub-markets
   * may both be called "Commerce"). Other short values are names and codes
   * that many records share, so they are not compared here. Text is a
   * duplicate when it equals, contains or is contained in another record's
   * text.
   *
   * @return array<int, array{key: string, bundle: string, field: string, match: string, held: string}>
   */
  public function find(string $value, string $excludeKey, ?string $titleBundle = NULL): array {
    $needle = self::normal($value);
    $hits = [];
    foreach ($this->entries() as $e) {
      if ($e['key'] === $excludeKey) {
        continue;
      }
      $held = self::normal($e['value']);
      if ($titleBundle !== NULL) {
        if ($e['field'] === 'title' && $e['bundle'] === $titleBundle && $held === $needle) {
          $hits[] = ['key' => $e['key'], 'bundle' => $e['bundle'], 'field' => 'title', 'match' => 'same title', 'held' => $e['value']];
        }
        continue;
      }
      if (mb_strlen($needle) < self::TEXT) {
        continue;
      }
      $match = match (TRUE) {
        $held === $needle => 'same text',
        mb_strlen($held) >= self::TEXT && str_contains($held, $needle) => 'held inside longer text',
        mb_strlen($held) >= self::TEXT && str_contains($needle, $held) => 'contains text held elsewhere',
        default => NULL,
      };
      if ($match) {
        $hits[] = ['key' => $e['key'], 'bundle' => $e['bundle'], 'field' => $e['field'], 'match' => $match, 'held' => mb_substr($e['value'], 0, 200)];
      }
    }
    return $hits;
  }

}

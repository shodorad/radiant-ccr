<?php

/**
 * @file
 * Duplicate check across the whole CCR: is any fact stored in more than one
 * record? Reports and changes nothing.
 *
 *   ddev drush php:script scripts/check-duplicates.php                 # summary
 *   ddev drush php:script scripts/check-duplicates.php -- --json=-     # JSON only, on stdout
 *   ddev drush php:script scripts/check-duplicates.php -- --scope=home_page.radiant-digital
 *
 * Exit code 1 when a finding touches the scope (default: the home page
 * assembly and every record it reaches in two references). Findings outside
 * the scope are listed and do not fail the run.
 *
 * Rules (FactIndex holds the logic, so ccr_propose_fact_update refuses the
 * same things before they are written):
 *  - same_record: two records of one bundle with the same title and the
 *    same references (two "Commerce" sub-markets under different markets
 *    are two things).
 *  - same_text: one text (40+ characters) held by two records, whole or
 *    inside a longer text.
 *  - restated_list: a text lists records (a market naming its sub-markets,
 *    an organization naming the markets). The records hold that list.
 *  - restated_count: a text states how many of something there are ("six
 *    service areas"). The count is derived from the records.
 *
 * Only domain and fragment records hold facts; assemblies and generation
 * records (recipes, skills, brand voice) hold rules and are not checked.
 *
 * Every record that is not retired is read, in any state: a draft that holds
 * a fact is a second home for it. Mock records (mock/, marked MOCK) are
 * reported in their own section.
 *
 * Hook for the periodic checker (next phase, not built): run this on a
 * schedule with --json, compare with the previous file, and open a review
 * task for each new finding. It never fixes anything itself.
 */

use Drupal\ccr_api\FactIndex;

$json = NULL;
$scopeKey = 'home_page.radiant-digital';
foreach ($extra ?? [] as $arg) {
  if (str_starts_with($arg, '--json=')) {
    $json = substr($arg, 7);
  }
  if (str_starts_with($arg, '--scope=')) {
    $scopeKey = substr($arg, 8);
  }
}

/** @var \Drupal\ccr_api\FactIndex $index */
$index = \Drupal::service('ccr_api.fact_index');
$entries = $index->entries();
$titles = $index->titles();
$refs = $index->references();

// The scope: the assembly and everything it reaches in two references.
$scope = [$scopeKey => TRUE];
$frontier = [$scopeKey];
for ($depth = 0; $depth < 2; $depth++) {
  $next = [];
  foreach ($frontier as $key) {
    foreach ($refs[$key] ?? [] as $targets) {
      foreach ($targets as $target) {
        if (!isset($scope[$target])) {
          $scope[$target] = TRUE;
          $next[] = $target;
        }
      }
    }
  }
  $frontier = $next;
}

$meta = [];
foreach ($entries as $e) {
  $meta[$e['key']] = ['bundle' => $e['bundle'], 'state' => $e['state'], 'mock' => $e['mock']];
}

$findings = [];
$add = function (string $rule, array $keys, string $field, string $detail) use (&$findings, $meta, $scope) {
  $keys = array_values(array_unique($keys));
  sort($keys);
  $id = $rule . ':' . implode('|', $keys) . ':' . $field . ':' . md5($detail);
  $findings[$id] = [
    'rule' => $rule,
    'records' => $keys,
    'field' => $field,
    'detail' => $detail,
    'in_scope' => (bool) array_filter($keys, fn($k) => isset($scope[$k]) && empty($meta[$k]['mock'])),
    'mock' => (bool) array_filter($keys, fn($k) => !empty($meta[$k]['mock'])),
    'states' => array_map(fn($k) => $meta[$k]['state'] ?? '', $keys),
  ];
};

// same_record and same_text.
$byTitle = [];
$texts = [];
foreach ($entries as $e) {
  if ($e['field'] === 'title') {
    $signature = json_encode($refs[$e['key']] ?? []);
    $byTitle[$e['bundle'] . '|' . FactIndex::normal($e['value']) . '|' . md5($signature)][] = $e['key'];
  }
  elseif (mb_strlen(FactIndex::normal($e['value'])) >= FactIndex::TEXT) {
    $texts[] = $e;
  }
}
foreach ($byTitle as $bundleTitle => $keys) {
  if (count(array_unique($keys)) > 1) {
    [$bundle] = explode('|', $bundleTitle);
    $add('same_record', $keys, 'title', sprintf('%d %s records share the title "%s"', count($keys), $bundle, $titles[$keys[0]] ?? ''));
  }
}
foreach ($texts as $i => $a) {
  $na = FactIndex::normal($a['value']);
  for ($j = $i + 1; $j < count($texts); $j++) {
    $b = $texts[$j];
    if ($a['key'] === $b['key']) {
      continue;
    }
    $nb = FactIndex::normal($b['value']);
    if ($na === $nb || str_contains($na, $nb) || str_contains($nb, $na)) {
      $add('same_text', [$a['key'], $b['key']], "{$a['field']} / {$b['field']}", sprintf('"%s"', mb_substr(mb_strlen($na) <= mb_strlen($nb) ? $a['value'] : $b['value'], 0, 160)));
    }
  }
}

// restated_reference and restated_count, on every text.
foreach ($texts as $e) {
  foreach ($index->restatements($e['key'], $e['value']) as $r) {
    $keys = [$e['key']];
    $add($r['rule'], $keys, $e['field'], "{$e['key']} {$e['field']} {$r['detail']}");
  }
}

$findings = array_values($findings);
$inScope = array_values(array_filter($findings, fn($f) => $f['in_scope']));
$mock = array_values(array_filter($findings, fn($f) => !$f['in_scope'] && $f['mock']));
$other = array_values(array_filter($findings, fn($f) => !$f['in_scope'] && !$f['mock']));
$records = count(array_unique(array_column($entries, 'key')));

$report = [
  'checked_at' => date('c'),
  'records_checked' => $records,
  'values_checked' => count($entries),
  'scope' => $scopeKey,
  'records_in_scope' => count($scope),
  'result' => $inScope ? 'fail' : 'pass',
  'counts' => ['in_scope' => count($inScope), 'outside_scope' => count($other), 'mock' => count($mock)],
  'in_scope' => $inScope,
  'outside_scope' => $other,
  'mock' => $mock,
];
if ($json === '-') {
  print json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
  if ($inScope) {
    exit(1);
  }
  // Ends the script without exit(), which Drush reports as abnormal.
  return;
}
if ($json) {
  file_put_contents($json, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
}

$print = function (string $heading, array $list) {
  print "\n## $heading (" . count($list) . ")\n";
  $byRule = [];
  foreach ($list as $f) {
    $byRule[$f['rule']][] = $f;
  }
  foreach ($byRule as $rule => $items) {
    print "\n$rule: " . count($items) . "\n";
    foreach ($items as $f) {
      print "  - {$f['detail']}" . (str_starts_with($f['rule'], 'restated_') ? '' : ' [' . implode(', ', $f['records']) . ']') . "\n";
    }
  }
};
printf("Duplicate check: %d records, %d fact values, in every state except retired.\nScope: %s and the %d records it reaches. Result: %s.\n", $records, count($entries), $scopeKey, count($scope) - 1, strtoupper($report['result']));
$print('In scope (fails the check)', $inScope);
$print('Outside scope (reported)', $other);
$print('Mock records (reported)', $mock);
if ($inScope) {
  exit(1);
}

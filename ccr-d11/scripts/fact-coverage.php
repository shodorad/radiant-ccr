<?php

/**
 * @file
 * How many facts the CCR holds for the home page, and which are missing.
 *
 *   ddev drush php:script scripts/fact-coverage.php            # the report
 *   ddev drush php:script scripts/fact-coverage.php > gaps.md  # keep it
 *
 * For every record in homepage/ (not homepage/retired/) it counts the fact
 * fields the model defines for the record's type and how many hold a value.
 * Governance fields are not counted. An empty field is a gap to report, not
 * a blank to fill: nothing in homepage/ is invented to raise these numbers.
 *
 * Environment: CCR_COVERAGE_PATH, default <root>/homepage.
 */

use Drupal\node\NodeInterface;

$root = dirname(DRUPAL_ROOT);
$path = getenv('CCR_COVERAGE_PATH') ?: "$root/homepage";
$model = \Drupal::service('ccr_governance.model');
$storage = \Drupal::entityTypeManager()->getStorage('node');
$skip = ['field_ccr_key'];

$bundles = [];
$drafts = [];
$assemblyKeys = [];
foreach (glob("$path/*/*.json") as $file) {
  if (basename(dirname($file)) === 'retired') {
    continue;
  }
  $bundle = basename($file, '.json');
  foreach (json_decode(file_get_contents($file), TRUE) as $record) {
    $bundles[$bundle][] = $record['field_ccr_key'];
    if (($record['_approve'] ?? TRUE) === FALSE) {
      $drafts[$record['field_ccr_key']] = $record['_reason'] ?? '';
    }
  }
}

$layers = ['d_' => 'Domain (facts)', 'f_' => 'Fragments (proof)', 'a_' => 'Assembly', 'g_' => 'Generation (rules)'];
$rows = [];
$gaps = [];
$totals = ['records' => 0, 'filled' => 0, 'possible' => 0];
ksort($bundles);
foreach ($bundles as $bundle => $keys) {
  $fields = [];
  foreach ($model->fieldConfigs('node', $bundle) as $name => $field) {
    if (in_array($name, $skip, TRUE) || !empty($field->getThirdPartySetting('ccr_governance', 'governance'))) {
      continue;
    }
    $fields[$name] = $field->getLabel();
  }
  $filled = 0;
  $states = [];
  foreach ($keys as $key) {
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('type', $bundle)->condition('field_ccr_key', $key)->execute();
    $node = $ids ? $storage->loadRevision($storage->getLatestRevisionId(reset($ids))) : NULL;
    if (!$node instanceof NodeInterface) {
      $gaps[$bundle][$key] = ['(record is not loaded: run ./scripts/load-homepage.sh)'];
      continue;
    }
    $state = $node->get('moderation_state')->value;
    $states[$state] = ($states[$state] ?? 0) + 1;
    $empty = [];
    foreach ($fields as $name => $label) {
      if ($node->get($name)->isEmpty()) {
        $empty[] = $label;
      }
      else {
        $value = (string) ($node->get($name)->value ?? '');
        if (preg_match('/^\s*(PLACEHOLDER|\[MOCK\]|\[ASSUMED\])/i', $value)) {
          $empty[] = "$label (placeholder)";
        }
        else {
          $filled++;
        }
      }
    }
    if ($empty) {
      $gaps[$bundle][$key] = $empty;
    }
  }
  $possible = count($fields) * count($keys);
  $rows[] = [$bundle, count($keys), count($fields), $filled, $possible, $possible ? round(100 * $filled / $possible) . '%' : '', implode(', ', array_map(fn($s, $n) => "$n $s", array_keys($states), $states))];
  if (!str_starts_with($bundle, 'g_')) {
    $totals['records'] += count($keys);
    $totals['filled'] += $filled;
    $totals['possible'] += $possible;
  }
}

echo "# Fact coverage for the radiant.digital home page\n\n";
echo 'Generated ' . date('D j M Y, H:i') . ' from the records in `homepage/` as they stand in the CCR. A fact field is any field of the record type that is not a governance field.' . "\n\n";
echo sprintf("**%d domain, proof and assembly records hold %d filled fact fields of %d the model defines (%d%%).** An empty field is a fact nobody has supplied, not an error.\n\n", $totals['records'], $totals['filled'], $totals['possible'], $totals['possible'] ? round(100 * $totals['filled'] / $totals['possible']) : 0);
echo "| Record type | Records | Fact fields per record | Filled | Possible | Filled % | State |\n|---|---|---|---|---|---|---|\n";
foreach ($rows as $r) {
  echo '| `' . $r[0] . '` | ' . implode(' | ', array_slice($r, 1)) . " |\n";
}

echo "\n## Left in draft, and why\n\nThese records are in the CCR and are withheld from every channel until someone approves them.\n\n";
$byReason = [];
foreach ($drafts as $key => $reason) {
  $byReason[$reason ?: 'no reason recorded'][] = "`$key`";
}
foreach ($byReason as $reason => $keys) {
  echo '- ' . implode(', ', $keys) . ": $reason\n";
}

echo "\n## Empty fact fields, by record\n\nEach line is a question for whoever owns the record.\n";
foreach ($gaps as $bundle => $records) {
  if (str_starts_with($bundle, 'g_')) {
    continue;
  }
  echo "\n### `$bundle`\n\n";
  // Records that miss the same fields are listed together.
  $grouped = [];
  foreach ($records as $key => $empty) {
    $grouped[implode('; ', $empty)][] = $key;
  }
  foreach ($grouped as $empty => $keys) {
    $names = count($keys) > 6 ? count($keys) . ' records (' . implode(', ', array_slice($keys, 0, 3)) . ', ...)' : implode(', ', array_map(fn($k) => "`$k`", $keys));
    echo "- $names: $empty\n";
  }
}

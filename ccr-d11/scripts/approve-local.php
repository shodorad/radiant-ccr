<?php

/**
 * @file
 * Approves the records in one local content folder (mock/ or homepage/) for
 * a local demo. Never run on stage or production.
 *
 *   ddev drush php:script scripts/approve-local.php                # mock/
 *   ./scripts/load-homepage.sh                                     # homepage/
 *
 * Environment (set inside the container, as load-*.sh do):
 *   CCR_APPROVE_PATH        folder to approve, default <root>/mock
 *   CCR_APPROVE_LOG         revision log message for every approval
 *   CCR_APPROVE_CONFIDENCE  confidence set on fragments that have none
 *   CCR_APPROVE_LOGO_LABEL  text on the generated placeholder logo
 *
 * Every record goes through the real workflow (draft -> in_review ->
 * approved) and Drupal validation, as an approver would. What a person
 * would normally supply is filled in here:
 *  - fragments: verified by admin, today, with the confidence above
 *  - organizations: a generated placeholder logo when no logo is set
 *
 * A record with "_approve": false in its file is left in draft; its
 * "_reason" is printed. A record seeded with "moderation_state": "retired"
 * is left retired. The seed loader ignores keys that start with "_".
 */

use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;
use Drupal\node\NodeInterface;
use Drupal\user\Entity\User;

$root = dirname(DRUPAL_ROOT);
$switcher = \Drupal::service('account_switcher');
$switcher->switchTo(User::load(1));
$storage = \Drupal::entityTypeManager()->getStorage('node');
$today = date('Y-m-d');
$path = getenv('CCR_APPROVE_PATH') ?: "$root/mock";
$log = getenv('CCR_APPROVE_LOG') ?: 'MOCK: approved by scripts/approve-local.php for the local demo (mock/README.md).';
$confidence = getenv('CCR_APPROVE_CONFIDENCE') ?: 'estimate';
$logoLabel = getenv('CCR_APPROVE_LOGO_LABEL') ?: 'MOCK LOGO';
$tag = strtolower(strtok($logoLabel, ' '));

/**
 * A generated placeholder logo, saved as an image media item.
 */
$mockLogo = function (string $name) use ($logoLabel, $tag): Media {
  $img = imagecreatetruecolor(600, 200);
  imagefill($img, 0, 0, imagecolorallocate($img, 240, 240, 240));
  $ink = imagecolorallocate($img, 90, 90, 90);
  imagestring($img, 5, 30, 70, $logoLabel, $ink);
  imagestring($img, 5, 30, 100, $name, $ink);
  $dir = "public://$tag";
  \Drupal::service('file_system')->prepareDirectory($dir, \Drupal\Core\File\FileSystemInterface::CREATE_DIRECTORY);
  $uri = $dir . '/' . preg_replace('/[^a-z0-9]+/', '-', strtolower($name)) . '-logo.png';
  imagepng($img, \Drupal::service('file_system')->realpath($dir) . '/' . basename($uri));
  $file = File::create(['uri' => $uri, 'status' => 1, 'uid' => 1]);
  $file->save();
  $media = Media::create([
    'bundle' => 'image',
    'name' => "$name primary logo ($tag)",
    'field_media_image' => ['target_id' => $file->id(), 'alt' => "$name logo ($tag placeholder)"],
    'uid' => 1,
  ]);
  $media->save();
  return $media;
};

$keys = [];
$held = [];
$retired = [];
foreach (glob("$path/*/*.json") as $file) {
  foreach (json_decode(file_get_contents($file), TRUE) as $record) {
    if (($record['moderation_state'] ?? NULL) === 'retired') {
      $retired[] = $record['field_ccr_key'];
      continue;
    }
    if (($record['_approve'] ?? TRUE) === FALSE) {
      $held[$record['field_ccr_key']] = $record['_reason'] ?? 'marked "_approve": false';
      continue;
    }
    $keys[] = $record['field_ccr_key'];
  }
}

$approved = 0;
$failed = [];
foreach ($keys as $key) {
  $ids = $storage->getQuery()->accessCheck(FALSE)->condition('field_ccr_key', $key)->execute();
  if (!$ids) {
    $failed[$key] = ['not found (load the folder with ccr:seed first)'];
    continue;
  }
  $node = $storage->loadRevision($storage->getLatestRevisionId(reset($ids)));
  if (!$node instanceof NodeInterface) {
    continue;
  }
  if ($node->get('moderation_state')->value === 'approved') {
    $approved++;
    continue;
  }

  if (str_starts_with($node->bundle(), 'f_')) {
    $node->set('field_verified_by', 1);
    $node->set('field_verified_on', $today);
    if ($node->get('field_confidence')->isEmpty()) {
      $node->set('field_confidence', $confidence);
    }
  }
  if ($node->bundle() === 'd_organization' && $node->get('field_logo')->isEmpty()) {
    $node->set('field_logo', $mockLogo($node->label()));
  }

  foreach (['in_review', 'approved'] as $state) {
    $node->set('moderation_state', $state);
    // Validation runs before presave fills Review by, so set it here with
    // the same rule (EntityHooks::ensureReviewDate): today plus the bundle's
    // review months.
    if ($state === 'approved' && $node->get('field_review_by')->isEmpty()) {
      $months = \Drupal::service('ccr_governance.model')->reviewMonths($node->bundle());
      $node->set('field_review_by', (new DateTimeImmutable($today))->modify("+$months months")->format('Y-m-d'));
    }
    $node->setNewRevision(TRUE);
    $node->setRevisionLogMessage($log);
    $node->setRevisionUserId(1);
    $violations = $node->validate();
    if ($violations->count()) {
      foreach ($violations as $v) {
        $failed[$key][] = "$state: " . $v->getPropertyPath() . ': ' . strip_tags((string) $v->getMessage());
      }
      continue 2;
    }
    $node->save();
  }
  $approved++;
}

$switcher->switchBack();
echo sprintf("Approved %d of %d records in %s.\n", $approved, count($keys), $path);
if ($held) {
  echo sprintf("Left in draft on purpose: %d.\n", count($held));
  foreach ($held as $key => $reason) {
    echo "  DRAFT $key\n";
  }
}
if ($retired) {
  echo sprintf("Seeded as retired, not approved: %d.\n", count($retired));
}
foreach ($failed as $key => $messages) {
  echo "  NOT APPROVED $key\n";
  foreach ($messages as $m) {
    echo "    - $m\n";
  }
}

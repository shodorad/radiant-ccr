<?php

/**
 * @file
 * Approves the mock records in mock/ for the local demo. Never run on stage
 * or production.
 *
 *   ddev drush php:script scripts/approve-mock.php
 *
 * Every record goes through the real workflow (draft -> in_review ->
 * approved) and Drupal validation, as an approver would. What a person
 * would normally supply is filled in here and marked as mock:
 *  - fragments: verified by admin, today, confidence "estimate"
 *  - organizations: a generated "MOCK LOGO" image when no logo is set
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
$log = 'MOCK: approved by scripts/approve-mock.php for the local demo (mock/README.md).';

/**
 * A generated placeholder logo, saved as an image media item.
 */
$mockLogo = function (string $name) use ($root): Media {
  $img = imagecreatetruecolor(600, 200);
  imagefill($img, 0, 0, imagecolorallocate($img, 240, 240, 240));
  $ink = imagecolorallocate($img, 90, 90, 90);
  imagestring($img, 5, 30, 70, 'MOCK LOGO', $ink);
  imagestring($img, 5, 30, 100, $name, $ink);
  $dir = 'public://mock';
  \Drupal::service('file_system')->prepareDirectory($dir, \Drupal\Core\File\FileSystemInterface::CREATE_DIRECTORY);
  $uri = $dir . '/' . preg_replace('/[^a-z0-9]+/', '-', strtolower($name)) . '-logo.png';
  imagepng($img, \Drupal::service('file_system')->realpath($dir) . '/' . basename($uri));
  $file = File::create(['uri' => $uri, 'status' => 1, 'uid' => 1]);
  $file->save();
  $media = Media::create([
    'bundle' => 'image',
    'name' => "$name primary logo (mock)",
    'field_media_image' => ['target_id' => $file->id(), 'alt' => "$name logo (mock placeholder)"],
    'uid' => 1,
  ]);
  $media->save();
  return $media;
};

$keys = [];
foreach (glob("$root/mock/*/*.json") as $file) {
  foreach (json_decode(file_get_contents($file), TRUE) as $record) {
    $keys[] = $record['field_ccr_key'];
  }
}

$approved = 0;
$failed = [];
foreach ($keys as $key) {
  $ids = $storage->getQuery()->accessCheck(FALSE)->condition('field_ccr_key', $key)->execute();
  if (!$ids) {
    $failed[$key] = ['not found (run the mock seed first)'];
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
      $node->set('field_confidence', 'estimate');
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
echo sprintf("Approved %d of %d mock records.\n", $approved, count($keys));
foreach ($failed as $key => $messages) {
  echo "  NOT APPROVED $key\n";
  foreach ($messages as $m) {
    echo "    - $m\n";
  }
}

<?php

declare(strict_types=1);

namespace Drupal\ccr_api\Plugin\migrate\process;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * Resolves a user name to a user ID; falls back to user 1.
 */
#[MigrateProcess(id: 'ccr_user_lookup')]
final class CcrUserLookup extends ProcessPluginBase {

  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    if ($value === NULL || $value === '') {
      return NULL;
    }
    $users = \Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['name' => (string) $value]);
    return $users ? (int) array_key_first($users) : 1;
  }

}

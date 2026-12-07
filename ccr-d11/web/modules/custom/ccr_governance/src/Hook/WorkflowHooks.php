<?php

declare(strict_types=1);

namespace Drupal\ccr_governance\Hook;

use Drupal\ccr_governance\Plugin\WorkflowType\CcrContentModeration;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Lets the ccr_editorial workflow name its live state "approved".
 */
final class WorkflowHooks {

  #[Hook('workflow_type_info_alter')]
  public function workflowTypeInfoAlter(array &$definitions): void {
    if (isset($definitions['content_moderation'])) {
      $definitions['content_moderation']['class'] = CcrContentModeration::class;
    }
  }

}

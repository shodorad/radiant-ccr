<?php

declare(strict_types=1);

namespace Drupal\ccr_governance\Plugin\WorkflowType;

use Drupal\content_moderation\Plugin\WorkflowType\ContentModeration;
use Drupal\Core\Entity\ContentEntityInterface;

/**
 * Content Moderation with "approved" as the live state.
 *
 * Core's plugin requires a state with the machine name "published". The
 * spec (13) names the live state "approved", and the governance filter,
 * seed files and tests all use that name. This subclass replaces the class
 * of the core "content_moderation" plugin (see WorkflowHooks), keeping its
 * plugin ID so every core check for it still applies.
 */
class CcrContentModeration extends ContentModeration {

  /**
   * {@inheritdoc}
   */
  public function getRequiredStates() {
    $states = parent::getRequiredStates();
    if (!$this->hasState('published') && $this->hasState('approved')) {
      $states = array_values(array_diff($states, ['published']));
      $states[] = 'approved';
    }
    return $states;
  }

  /**
   * {@inheritdoc}
   */
  public function getInitialState($entity = NULL) {
    if ($entity instanceof ContentEntityInterface && !$this->hasState('published') && $this->hasState('approved')
      && !$entity->isNew() && $entity->getEntityType()->hasKey('published') && $entity->isPublished()) {
      return $this->getState('approved');
    }
    return parent::getInitialState($entity);
  }

}

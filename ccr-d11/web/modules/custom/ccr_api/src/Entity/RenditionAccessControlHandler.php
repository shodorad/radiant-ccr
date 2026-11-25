<?php

declare(strict_types=1);

namespace Drupal\ccr_api\Entity;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Renditions are never deleted; only reviewers may update them.
 */
final class RenditionAccessControlHandler extends EntityAccessControlHandler {

  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account) {
    return match ($operation) {
      'view' => AccessResult::allowedIfHasPermission($account, 'view ccr_rendition'),
      'update' => AccessResult::allowedIfHasPermission($account, 'review ccr_rendition'),
      default => AccessResult::forbidden('Renditions are kept for lineage and cannot be deleted.'),
    };
  }

  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL) {
    return AccessResult::allowedIfHasPermission($account, 'create ccr_rendition');
  }

}

<?php

declare(strict_types=1);

namespace Drupal\ccr_api\Entity;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;

/**
 * Admin list of renditions.
 */
final class RenditionListBuilder extends EntityListBuilder {

  public function buildHeader(): array {
    return [
      'id' => $this->t('ID'),
      'created' => $this->t('Created'),
      'assembly' => $this->t('Assembly'),
      'skill' => $this->t('Skill and version'),
      'channel' => $this->t('Channel / use'),
      'status' => $this->t('Status'),
    ] + parent::buildHeader();
  }

  public function buildRow(EntityInterface $entity): array {
    /** @var \Drupal\ccr_api\Entity\Rendition $entity */
    return [
      'id' => $entity->id(),
      'created' => \Drupal::service('date.formatter')->format((int) $entity->get('created')->value, 'short'),
      'assembly' => ($entity->get('assembly')->entity?->label() ?? '-') . ' @' . $entity->get('assembly_revision')->value,
      'skill' => ($entity->get('skill')->entity?->label() ?? '-') . ' ' . $entity->get('skill_version')->value,
      'channel' => ($entity->get('channel')->entity?->label() ?? '-') . ' / ' . $entity->get('usage')->value,
      'status' => Rendition::STATUSES[$entity->get('status')->value] ?? $entity->get('status')->value,
    ] + parent::buildRow($entity);
  }

}

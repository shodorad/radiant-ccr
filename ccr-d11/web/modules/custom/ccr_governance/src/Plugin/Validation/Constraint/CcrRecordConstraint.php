<?php

declare(strict_types=1);

namespace Drupal\ccr_governance\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Record-level CCR rules: stable keys, bundle rules and the approval gate.
 */
#[Constraint(
  id: 'CcrRecord',
  label: new TranslatableMarkup('CCR record rules', [], ['context' => 'Validation']),
  type: ['entity'],
)]
final class CcrRecordConstraint extends SymfonyConstraint {
}

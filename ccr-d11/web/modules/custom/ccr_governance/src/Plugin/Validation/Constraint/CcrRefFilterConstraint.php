<?php

declare(strict_types=1);

namespace Drupal\ccr_governance\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Referenced records must carry one of the given values in a field.
 *
 * For example field_ref_theme must point at an f_message of type
 * positioning_theme.
 */
#[Constraint(
  id: 'CcrRefFilter',
  label: new TranslatableMarkup('CCR reference filter', [], ['context' => 'Validation']),
)]
final class CcrRefFilterConstraint extends SymfonyConstraint {

  public string $field = '';

  /**
   * @var string[]
   */
  public array $values = [];

  public function getRequiredOptions(): array {
    return ['field'];
  }

}

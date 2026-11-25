<?php

declare(strict_types=1);

namespace Drupal\ccr_governance\Plugin\Validation\Constraint;

use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates CcrRefFilter.
 */
final class CcrRefFilterConstraintValidator extends ConstraintValidator {

  public function validate(mixed $items, Constraint $constraint): void {
    assert($constraint instanceof CcrRefFilterConstraint);
    if (!$items instanceof EntityReferenceFieldItemListInterface) {
      return;
    }
    foreach ($items->referencedEntities() as $delta => $target) {
      if (!$target->hasField($constraint->field)) {
        continue;
      }
      $values = array_map('strval', array_column($target->get($constraint->field)->getValue(), 'value'));
      if (!array_intersect($values, $constraint->values)) {
        $this->context->buildViolation('%label cannot be used here: its %field must be %values.', [
          '%label' => $target->label(),
          '%field' => (string) $target->getFieldDefinition($constraint->field)->getLabel(),
          '%values' => implode(' or ', $constraint->values),
        ])->atPath((string) $delta)->addViolation();
      }
    }
  }

}

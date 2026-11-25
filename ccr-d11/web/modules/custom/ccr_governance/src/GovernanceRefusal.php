<?php

declare(strict_types=1);

namespace Drupal\ccr_governance;

/**
 * A governed request that cannot be served at all.
 */
final class GovernanceRefusal extends \RuntimeException {

  public function __construct(
    public readonly string $reason,
    string $message,
  ) {
    parent::__construct($message);
  }

}

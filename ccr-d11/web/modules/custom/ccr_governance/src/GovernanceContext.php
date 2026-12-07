<?php

declare(strict_types=1);

namespace Drupal\ccr_governance;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;

/**
 * The channel and use of the current governed request.
 *
 * Every governed interface (JSON:API, MCP tools, the context bundle route)
 * opens a context before it reads content. While a context is open, the
 * governance filter applies to every node query and every node access check
 * in the request (spec 14: "Implement as a query access layer ... so
 * JSON:API, Search API results and MCP tools all inherit it").
 *
 * Admin HTML routes never open a context, so editors see everything there.
 */
final class GovernanceContext {

  public const USES = ['public', 'proposals', 'sales', 'partner', 'internal'];

  private ?string $interface = NULL;

  private ?string $channel = NULL;

  private ?string $use = NULL;

  public function __construct(
    private readonly AccountProxyInterface $currentUser,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Opens a governed context.
   *
   * @throws \Drupal\ccr_governance\GovernanceRefusal
   *   When channel or use is missing or not allowed for the caller.
   */
  public function open(string $interface, ?string $channel, ?string $use): void {
    $this->resetAccessCache();
    $this->interface = $interface;
    $this->channel = $channel !== NULL && $channel !== '' ? $channel : NULL;
    $this->use = $use !== NULL && $use !== '' ? $use : NULL;
    if ($this->bypasses()) {
      return;
    }
    if ($this->channel === NULL || $this->use === NULL) {
      throw new GovernanceRefusal('missing_context', $interface === 'jsonapi'
        ? 'Governed requests need both ccr_channel and ccr_use query parameters.'
        : 'Governed requests need both a channel and a use.');
    }
    if (!in_array($this->use, self::USES, TRUE)) {
      throw new GovernanceRefusal('unknown_use', sprintf('Unknown use "%s". Expected one of: %s.', $this->use, implode(', ', self::USES)));
    }
    if (!$this->currentUser->hasPermission('access ccr content')) {
      if (!$this->currentUser->hasPermission('access ccr public content')) {
        throw new GovernanceRefusal('no_access', 'This account cannot read CCR content.');
      }
      if ($this->use !== 'public') {
        throw new GovernanceRefusal('public_only', 'This client may only request the public use.');
      }
    }
  }

  /**
   * Closes the context (tests and long-running processes).
   */
  public function close(): void {
    $this->interface = $this->channel = $this->use = NULL;
    $this->resetAccessCache();
  }

  /**
   * Access results depend on the context, and Drupal caches them per
   * request; a second context in one request (batched MCP calls) must not
   * reuse the first one's answers.
   */
  private function resetAccessCache(): void {
    $this->entityTypeManager->getAccessControlHandler('node')->resetCache();
  }

  /**
   * TRUE while the governance filter applies.
   */
  public function isGoverned(): bool {
    return $this->interface !== NULL && !$this->bypasses();
  }

  public function bypasses(): bool {
    return $this->currentUser->hasPermission('bypass ccr governance');
  }

  public function interface(): ?string {
    return $this->interface;
  }

  public function channel(): ?string {
    return $this->channel;
  }

  public function use(): ?string {
    return $this->use;
  }

  public function allowsRestricted(): bool {
    return $this->currentUser->hasPermission('access ccr restricted content');
  }

  public function userId(): int {
    return (int) $this->currentUser->id();
  }

}

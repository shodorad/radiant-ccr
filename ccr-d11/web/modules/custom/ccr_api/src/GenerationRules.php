<?php

declare(strict_types=1);

namespace Drupal\ccr_api;

use Drupal\ccr_governance\Retrievability;
use Drupal\node\NodeInterface;

/**
 * Resolves the brand voice, channel specs and guardrails that apply.
 *
 * Brand voice: the voice scoped to the product line when one is approved,
 * otherwise the voice of the owning organization (spec 17: "Cockpit.ai
 * renders in Radiant voice unless a separate g_brand_voice is approved").
 *
 * Guardrails: every approved guardrail whose scope is empty (global) or
 * names the organization, and whose channel scope is empty or names the
 * requested channel.
 */
final class GenerationRules {

  public function __construct(
    private readonly RecordLookup $lookup,
    private readonly Retrievability $retrievability,
    private readonly RecordNormalizer $normalizer,
  ) {}

  /**
   * @return array{scope: ?string, brand_voice: ?array, channel_specs: array, guardrails: array, excluded: array, warnings: string[]}
   */
  public function forScope(string $scopeKey, string $channel): array {
    $out = ['scope' => $scopeKey, 'brand_voice' => NULL, 'channel_specs' => [], 'guardrails' => [], 'excluded' => [], 'warnings' => []];
    $scope = $this->lookup->load($scopeKey);
    if (!$scope) {
      $out['warnings'][] = "Scope $scopeKey not found.";
      return $out;
    }
    [$org, $productLine] = $this->resolveScope($scope);

    $voice = NULL;
    if ($productLine) {
      $voice = $this->firstPassing($this->lookup->loadBundle('g_brand_voice', ['field_ref_scope_product_line' => $productLine->id()]), $out['excluded']);
    }
    if (!$voice && $org) {
      $voice = $this->firstPassing($this->lookup->loadBundle('g_brand_voice', ['field_ref_scope_org' => $org->id()]), $out['excluded']);
      if ($voice && $productLine) {
        $out['warnings'][] = sprintf('No approved brand voice for %s; using %s.', $productLine->label(), $voice->label());
      }
    }
    $out['brand_voice'] = $voice ? $this->normalizer->normalize($voice) : NULL;
    if (!$voice) {
      $out['warnings'][] = 'No approved brand voice applies to this scope and channel.';
    }

    $channelTids = $this->retrievability->channelTermIds($channel);
    if ($channelTids) {
      foreach ($this->lookup->loadBundle('g_channel_spec', ['field_ref_channel' => $channelTids]) as $spec) {
        if ($this->passes($spec, $out['excluded'])) {
          $out['channel_specs'][] = $this->normalizer->normalize($spec);
        }
      }
    }
    if (!$out['channel_specs']) {
      $out['warnings'][] = "No approved channel spec for channel $channel.";
    }

    foreach ($this->guardrails($org, $channelTids) as $guardrail) {
      if ($this->passes($guardrail, $out['excluded'])) {
        $out['guardrails'][] = $this->normalizer->normalize($guardrail);
      }
    }
    return $out;
  }

  /**
   * @return \Drupal\node\NodeInterface[]
   */
  public function guardrails(?NodeInterface $org, array $channelTids): array {
    $out = [];
    foreach ($this->lookup->loadBundle('g_guardrail') as $g) {
      $orgs = array_column($g->get('field_ref_scope_org')->getValue(), 'target_id');
      $channels = array_column($g->get('field_ref_scope_channel')->getValue(), 'target_id');
      if ($orgs && (!$org || !in_array($org->id(), $orgs))) {
        continue;
      }
      if ($channels && !array_intersect($channels, $channelTids)) {
        continue;
      }
      $out[] = $g;
    }
    return $out;
  }

  /**
   * @return array{0: ?NodeInterface, 1: ?NodeInterface}
   *   The organization and product line behind a scope record.
   */
  public function resolveScope(NodeInterface $scope): array {
    $productLine = match ($scope->bundle()) {
      'd_product_line' => $scope,
      'd_product' => $scope->get('field_ref_product_line')->entity,
      default => NULL,
    };
    $org = $scope->bundle() === 'd_organization' ? $scope : ($scope->get('field_owning_org')->entity ?? NULL);
    return [$org, $productLine];
  }

  public function passes(NodeInterface $node, array &$excluded): bool {
    $failed = $this->retrievability->check($node);
    if ($failed !== NULL) {
      $excluded[] = ['key' => $this->normalizer->publicKey($node), 'bundle' => $node->bundle(), 'test' => $failed];
      return FALSE;
    }
    return TRUE;
  }

  private function firstPassing(array $nodes, array &$excluded): ?NodeInterface {
    foreach ($nodes as $node) {
      if ($this->passes($node, $excluded)) {
        return $node;
      }
    }
    return NULL;
  }

}

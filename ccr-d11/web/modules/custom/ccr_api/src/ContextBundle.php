<?php

declare(strict_types=1);

namespace Drupal\ccr_api;

use Drupal\ccr_governance\CcrModel;
use Drupal\ccr_governance\GovernanceContext;
use Drupal\ccr_governance\Retrievability;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\node\NodeInterface;

/**
 * Builds the context bundle for one assembly (spec 14).
 *
 * The assembly, every referenced record resolved two levels deep, the render
 * recipe, channel spec, brand voice and guardrails, all filtered by
 * governance. The caller opens the GovernanceContext first; the rendering
 * service never receives an excluded record, so it never has to decide.
 */
final class ContextBundle {

  private const DEPTH = 2;

  public function __construct(
    private readonly RecordLookup $lookup,
    private readonly RecordNormalizer $normalizer,
    private readonly Retrievability $retrievability,
    private readonly GenerationRules $rules,
    private readonly GovernanceContext $context,
    private readonly CcrModel $model,
    private readonly TimeInterface $time,
  ) {}

  /**
   * @param string|null $recipeKey
   *   Optional g_render_recipe key, for an assembly with more than one
   *   recipe on the channel. Without it the oldest approved recipe whose
   *   channel spec names the requested channel is used.
   */
  public function build(string $assemblyKey, ?string $personaKey = NULL, ?string $recipeKey = NULL): array {
    $started = microtime(TRUE);
    $assembly = $this->lookup->load($assemblyKey);
    if (!$assembly || $this->model->layer($assembly->bundle()) !== 'assembly') {
      return $this->error('not_found', "No assembly with key $assemblyKey.");
    }
    $failed = $this->retrievability->check($assembly);
    if ($failed !== NULL) {
      return $this->error('excluded', "Assembly $assemblyKey is excluded by governance ($failed).", ['failed_test' => $failed]);
    }
    if ($failures = $this->retrievability->assemblyFailures($assembly)) {
      return $this->error('required_reference_excluded', "Assembly $assemblyKey is excluded: a required reference failed the governance filter.", ['failed_references' => $failures]);
    }
    $chosenRecipe = NULL;
    if ($recipeKey !== NULL && $recipeKey !== '') {
      $chosenRecipe = $this->lookup->load($recipeKey, 'g_render_recipe');
      if (!$chosenRecipe || $chosenRecipe->get('field_assembly_bundle')->value !== $assembly->bundle()) {
        return $this->error('recipe_not_found', "No render recipe $recipeKey for " . $assembly->bundle() . ' assemblies.');
      }
      $failedRecipe = $this->retrievability->check($chosenRecipe);
      if ($failedRecipe !== NULL) {
        return $this->error('recipe_excluded', "Render recipe $recipeKey is excluded by governance ($failedRecipe).", ['failed_test' => $failedRecipe]);
      }
    }

    // Pass 1: walk references and decide what is included.
    $included = [(int) $assembly->id() => $assembly];
    $excluded = [];
    $anonymize = [];
    $frontier = [$assembly];
    for ($depth = 1; $depth <= self::DEPTH && $frontier; $depth++) {
      $next = [];
      foreach ($frontier as $source) {
        $sourceNaming = $source->hasField('field_client_naming') ? $source->get('field_client_naming')->value : NULL;
        foreach ($this->model->nodeReferenceFields($source->bundle()) as $name => $field) {
          foreach ($source->get($name)->referencedEntities() as $target) {
            $nid = (int) $target->id();
            if (isset($included[$nid]) || isset($excluded[$nid])) {
              continue;
            }
            if ($target->bundle() === 'd_client') {
              if ($sourceNaming === 'prohibited') {
                $excluded[$nid] = ['node' => $target, 'test' => 'client_naming', 'via' => $this->normalizer->publicKey($source)];
                continue;
              }
              if ($sourceNaming === 'anonymized') {
                $anonymize[] = $nid;
              }
            }
            $test = $this->retrievability->check($target);
            if ($test === NULL && $this->model->layer($target->bundle()) === 'assembly' && $this->retrievability->assemblyFailures($target)) {
              $test = 'required_reference';
            }
            if ($test !== NULL) {
              $excluded[$nid] = ['node' => $target, 'test' => $test, 'via' => $this->normalizer->publicKey($source)];
              continue;
            }
            $included[$nid] = $target;
            $next[] = $target;
          }
        }
      }
      $frontier = $next;
    }

    $persona = NULL;
    if ($personaKey) {
      $persona = $this->lookup->load($personaKey, 'd_persona');
      if ($persona && $this->retrievability->check($persona) === NULL) {
        $included[(int) $persona->id()] = $persona;
      }
      else {
        $persona = NULL;
      }
    }

    // Pass 2: normalise with consistent client naming.
    $this->normalizer->setAnonymizedClients($anonymize);
    $keep = fn(NodeInterface $n) => isset($included[(int) $n->id()]);
    $records = [];
    foreach ($included as $node) {
      if ($node->id() === $assembly->id()) {
        continue;
      }
      // Records at the edge (depth 2) list references to records that are
      // not in the bundle; keep those as keys only if they pass the filter.
      $records[$this->normalizer->publicKey($node)] = $this->normalizer->normalize(
        $node,
        fn(NodeInterface $t) => $keep($t) || $this->retrievability->test($t) === NULL,
      );
    }

    $generation = $this->generation($assembly, $chosenRecipe);
    $excludedOut = array_values(array_map(fn(array $e) => [
      'key' => $this->normalizer->publicKey($e['node']),
      'bundle' => $e['node']->bundle(),
      'test' => $e['test'],
      'referenced_by' => $e['via'],
    ], $excluded));

    $revisions = [$this->line($assembly)];
    foreach ($included as $node) {
      if ($node->id() !== $assembly->id()) {
        $revisions[] = $this->line($node);
      }
    }
    foreach (['render_recipe', 'brand_voice', 'skill'] as $k) {
      if (!empty($generation['_nodes'][$k])) {
        $revisions[] = $this->line($generation['_nodes'][$k]);
      }
    }
    foreach ($generation['_nodes']['others'] ?? [] as $n) {
      $revisions[] = $this->line($n);
    }
    unset($generation['_nodes']);

    return [
      'status' => 'ok',
      'assembly' => $this->normalizer->normalize($assembly, $keep),
      'persona' => $persona ? $this->normalizer->publicKey($persona) : NULL,
      'records' => $records,
      'generation' => $generation,
      'excluded' => $excludedOut,
      'meta' => [
        'channel' => $this->context->channel(),
        'use' => $this->context->use(),
        'generated_at' => gmdate('c', $this->time->getRequestTime()),
        'record_count' => count($records) + 1,
        'records_used' => array_values(array_unique($revisions)),
        'elapsed_ms' => (int) round((microtime(TRUE) - $started) * 1000),
        'instructions' => 'Use only these records. Use claims verbatim with their qualifiers. Do not state any figure that is not in a claim or metric here. Log the output with ccr_log_rendition, passing meta.records_used.',
      ],
    ];
  }

  /**
   * Render recipe, skill, channel spec, brand voice and guardrails.
   */
  private function generation(NodeInterface $assembly, ?NodeInterface $chosenRecipe = NULL): array {
    $excluded = [];
    $channelTids = $this->retrievability->channelTermIds((string) $this->context->channel());
    $recipe = $chosenRecipe;
    $fallback = NULL;
    // Oldest first, so adding a second recipe never changes the default.
    $candidates = $chosenRecipe ? [] : $this->lookup->loadBundle('g_render_recipe', ['field_assembly_bundle' => $assembly->bundle()]);
    ksort($candidates);
    foreach ($candidates as $candidate) {
      if (!$this->rules->passes($candidate, $excluded)) {
        continue;
      }
      $specChannel = $candidate->get('field_ref_channel_spec')->entity?->get('field_ref_channel')->target_id;
      if ($specChannel && in_array((int) $specChannel, $channelTids, TRUE)) {
        $recipe = $candidate;
        break;
      }
      $fallback ??= $candidate;
    }
    $recipe ??= $fallback;
    $warnings = [];
    if (!$recipe) {
      $warnings[] = 'No approved render recipe for ' . $assembly->bundle() . ' passes the filter for this channel.';
    }

    $nodes = ['render_recipe' => $recipe, 'brand_voice' => NULL, 'skill' => NULL, 'others' => []];
    $out = ['render_recipe' => NULL, 'skill' => NULL, 'brand_voice' => NULL, 'channel_spec' => NULL, 'guardrails' => []];
    if ($recipe) {
      $out['render_recipe'] = $this->normalizer->normalize($recipe);
      foreach (['field_ref_channel_spec' => 'channel_spec', 'field_ref_brand_voice' => 'brand_voice'] as $field => $slot) {
        $target = $recipe->get($field)->entity;
        if ($target && $this->rules->passes($target, $excluded)) {
          $out[$slot] = $this->normalizer->normalize($target);
          $nodes[$slot === 'brand_voice' ? 'brand_voice' : 'others'][] = $target;
        }
        else {
          $warnings[] = "The recipe's $slot is missing or excluded.";
        }
      }
      if (is_array($nodes['brand_voice'])) {
        $nodes['brand_voice'] = $nodes['brand_voice'][0];
      }
      $guardrails = [];
      foreach ($recipe->get('field_ref_guardrails')->referencedEntities() as $g) {
        $guardrails[(int) $g->id()] = $g;
      }
      // Global and organization-scoped guardrails always apply too.
      [$org] = $this->rules->resolveScope($assembly);
      foreach ($this->rules->guardrails($org, $channelTids) as $g) {
        $guardrails[(int) $g->id()] = $g;
      }
      foreach ($guardrails as $g) {
        if ($this->rules->passes($g, $excluded)) {
          $out['guardrails'][] = $this->normalizer->normalize($g);
          $nodes['others'][] = $g;
        }
      }
      foreach ($this->lookup->loadBundle('g_skill', ['field_ref_render_recipe' => $recipe->id()]) as $skill) {
        if ($this->rules->passes($skill, $excluded)) {
          $out['skill'] = ['key' => $this->normalizer->publicKey($skill), 'name' => $skill->label(), 'version' => $skill->get('field_skill_version')->value];
          $nodes['skill'] = $skill;
          break;
        }
      }
    }
    $out['excluded'] = $excluded;
    $out['warnings'] = $warnings;
    $out['_nodes'] = $nodes;
    return $out;
  }

  private function line(NodeInterface $node): string {
    return sprintf('%s:%s:%d', $node->bundle(), $this->normalizer->publicKey($node), $node->getRevisionId());
  }

  private function error(string $code, string $message, array $extra = []): array {
    return ['status' => 'error', 'error' => $code, 'message' => $message] + $extra + [
      'meta' => ['channel' => $this->context->channel(), 'use' => $this->context->use()],
    ];
  }

}

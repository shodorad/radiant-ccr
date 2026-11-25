<?php

declare(strict_types=1);

namespace Drupal\ccr_api;

use Drupal\ccr_governance\GovernanceContext;
use Drupal\ccr_governance\Retrievability;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Validates and stores a rendition (ccr_log_rendition, spec 14).
 */
final class RenditionWriter {

  private const LINE = '/^([adfg]_[a-z_]+):([a-z0-9_]+\.[a-z0-9-]+):(\d+)$/';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly RecordLookup $lookup,
    private readonly Retrievability $retrievability,
    private readonly GovernanceContext $context,
  ) {}

  /**
   * @return array{status: string, rendition_id?: int, uuid?: string, errors?: string[]}
   */
  public function write(array $payload): array {
    $errors = [];
    foreach (['assembly_key', 'records_used', 'skill_version', 'output_location'] as $required) {
      if (empty($payload[$required])) {
        $errors[] = "$required is required.";
      }
    }
    $lines = (array) ($payload['records_used'] ?? []);
    $nodeStorage = $this->entityTypeManager->getStorage('node');
    $assemblyRevision = NULL;
    foreach ($lines as $line) {
      if (!preg_match(self::LINE, (string) $line, $m)) {
        $errors[] = "records_used entry \"$line\" is not bundle:key:revision_id.";
        continue;
      }
      if (str_starts_with($m[2], 'client.anonymized-')) {
        continue;
      }
      $revision = $nodeStorage->loadRevision((int) $m[3]);
      if (!$revision || $revision->bundle() !== $m[1] || $revision->get('field_ccr_key')->value !== $m[2]) {
        $errors[] = "records_used entry \"$line\" does not match a stored revision.";
        continue;
      }
      if ($m[2] === ($payload['assembly_key'] ?? NULL)) {
        $assemblyRevision = (int) $m[3];
      }
    }
    $assembly = !empty($payload['assembly_key']) ? $this->lookup->load((string) $payload['assembly_key']) : NULL;
    if (!$assembly) {
      $errors[] = 'assembly_key does not name an assembly.';
    }
    if ($errors) {
      return ['status' => 'error', 'errors' => $errors];
    }

    $skill = !empty($payload['skill_key']) ? $this->lookup->load((string) $payload['skill_key'], 'g_skill') : NULL;
    $recipe = !empty($payload['recipe_key']) ? $this->lookup->load((string) $payload['recipe_key'], 'g_render_recipe') : NULL;
    $channelTid = $this->retrievability->channelTermIds((string) ($payload['channel'] ?? $this->context->channel()))[0] ?? NULL;
    $guardrails = $payload['guardrail_results'] ?? [];

    $rendition = $this->entityTypeManager->getStorage('ccr_rendition')->create([
      'assembly' => $assembly->id(),
      'assembly_revision' => $assemblyRevision ?? (int) $assembly->getRevisionId(),
      'records_used' => array_values($lines),
      'render_recipe' => $recipe?->id(),
      'recipe_version' => (string) ($payload['recipe_version'] ?? $recipe?->get('field_recipe_version')->value ?? ''),
      'skill' => $skill?->id(),
      'skill_version' => (string) $payload['skill_version'],
      'channel' => $channelTid,
      'usage' => (string) ($payload['use'] ?? $this->context->use() ?? ''),
      'model' => (string) ($payload['model'] ?? ''),
      'provider' => (string) ($payload['provider'] ?? ''),
      'prompt_hash' => (string) ($payload['prompt_hash'] ?? ''),
      'output_location' => ['uri' => (string) $payload['output_location']],
      'guardrail_results' => is_string($guardrails) ? $guardrails : json_encode($guardrails, JSON_UNESCAPED_SLASHES),
      'status' => in_array($payload['status'] ?? 'generated', ['generated', 'in_review'], TRUE) ? ($payload['status'] ?? 'generated') : 'generated',
    ]);
    $violations = $rendition->validate();
    if ($violations->count()) {
      foreach ($violations as $v) {
        $errors[] = $v->getPropertyPath() . ': ' . strip_tags((string) $v->getMessage());
      }
      return ['status' => 'error', 'errors' => $errors];
    }
    $rendition->save();
    return ['status' => 'ok', 'rendition_id' => (int) $rendition->id(), 'uuid' => $rendition->uuid()];
  }

}

<?php

declare(strict_types=1);

namespace Drupal\ccr_mcp;

use Drupal\ccr_api\RecordLookup;
use Drupal\ccr_api\RecordNormalizer;
use Drupal\ccr_governance\Retrievability;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\node\NodeInterface;

/**
 * Approved g_skill records the signed-in user's roles may load (spec 14.1).
 *
 * Skills are not channel-filtered (a skill decides the channel), but they
 * follow ccr_editorial: only approved, in-date skills that do not prohibit
 * AI use are listed, and only to the roles named in field_user_roles.
 */
final class SkillCatalog {

  public function __construct(
    private readonly RecordLookup $lookup,
    private readonly RecordNormalizer $normalizer,
    private readonly Retrievability $retrievability,
    private readonly AccountProxyInterface $currentUser,
  ) {}

  /**
   * @return \Drupal\node\NodeInterface[]
   *   Keyed by skill name.
   */
  public function available(): array {
    $out = [];
    foreach ($this->lookup->loadBundle('g_skill') as $skill) {
      if ($this->usable($skill)) {
        $out[$skill->label()] = $skill;
      }
    }
    ksort($out);
    return $out;
  }

  public function byName(string $name): ?NodeInterface {
    return $this->available()[$name] ?? NULL;
  }

  public function listing(): array {
    return array_values(array_map(fn(NodeInterface $s) => [
      'name' => $s->label(),
      'description' => (string) $s->get('field_skill_description')->value,
      'version' => (string) $s->get('field_skill_version')->value,
      'key' => (string) $s->get('field_ccr_key')->value,
    ], $this->available()));
  }

  /**
   * The full skill: body plus resolved brand voice, channel spec, guardrails
   * and reference file links.
   */
  public function full(NodeInterface $skill): array {
    $resolve = function (string $field) use ($skill): array {
      $out = [];
      foreach ($skill->get($field)->referencedEntities() as $target) {
        if ($target->get('moderation_state')->value === 'approved') {
          $out[] = $this->normalizer->normalize($target);
        }
      }
      return $out;
    };
    $files = [];
    foreach ($skill->get('field_skill_files')->referencedEntities() as $media) {
      $files[] = ['name' => $media->label(), 'media_id' => (int) $media->id()];
    }
    return [
      'name' => $skill->label(),
      'key' => (string) $skill->get('field_ccr_key')->value,
      'version' => (string) $skill->get('field_skill_version')->value,
      'revision_id' => (int) $skill->getRevisionId(),
      'description' => (string) $skill->get('field_skill_description')->value,
      'required_tools' => array_column($skill->get('field_required_tools')->getValue(), 'value'),
      'body' => (string) $skill->get('field_skill_body')->value,
      'render_recipe' => $resolve('field_ref_render_recipe')[0] ?? NULL,
      'brand_voice' => $resolve('field_ref_brand_voice')[0] ?? NULL,
      'channel_spec' => $resolve('field_ref_channel_spec')[0] ?? NULL,
      'guardrails' => $resolve('field_ref_guardrails'),
      'reference_files' => $files,
    ];
  }

  private function usable(NodeInterface $skill): bool {
    if ($skill->get('moderation_state')->value !== 'approved' || $skill->get('field_ai_use')->value === 'prohibited') {
      return FALSE;
    }
    $reviewBy = $skill->get('field_review_by')->value;
    if ($reviewBy === NULL || $reviewBy < $this->retrievability->today()) {
      return FALSE;
    }
    if ($this->currentUser->hasPermission('bypass ccr governance')) {
      return TRUE;
    }
    $roles = array_column($skill->get('field_user_roles')->getValue(), 'value');
    return (bool) array_intersect($roles, $this->currentUser->getRoles());
  }

}

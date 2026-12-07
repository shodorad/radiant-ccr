<?php

declare(strict_types=1);

namespace Drupal\ccr_mcp\Plugin\Mcp;

use Drupal\ccr_api\ClaimList;
use Drupal\ccr_api\CcrSearch;
use Drupal\ccr_api\ContextBundle;
use Drupal\ccr_api\FactWriter;
use Drupal\ccr_api\GenerationRules;
use Drupal\ccr_api\RecordLookup;
use Drupal\ccr_api\RecordNormalizer;
use Drupal\ccr_api\RenditionWriter;
use Drupal\ccr_governance\GovernanceContext;
use Drupal\ccr_governance\GovernanceRefusal;
use Drupal\ccr_governance\Retrievability;
use Drupal\ccr_mcp\SkillCatalog;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp\Attribute\Mcp;
use Drupal\mcp\Plugin\McpPluginBase;
use Drupal\mcp\ServerFeatures\Resource;
use Drupal\mcp\ServerFeatures\ResourceTemplate;
use Drupal\mcp\ServerFeatures\Tool;
use Drupal\mcp\ServerFeatures\ToolAnnotations;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The CCR MCP tools (spec 14 and 14.1).
 *
 * Tool IDs are "<plugin>_<tool>", so this plugin's tools are exposed as
 * ccr_get_context_bundle, ccr_get_record, ccr_search, ccr_list_claims,
 * ccr_get_generation_rules, ccr_log_rendition, ccr_list_skills,
 * ccr_get_skill, ccr_propose_fact_update and ccr_apply_fact_update. The two
 * fact tools need the "apply ccr fact updates" permission (scope
 * ccr:facts:write) and read across states, because a draft holding a fact
 * is still a second home for it. Every content tool opens a governed context from its
 * channel and use arguments before reading, so the governance filter
 * applies to the signed-in user.
 */
#[Mcp(
  id: 'ccr',
  name: new TranslatableMarkup('Radiant CCR'),
  description: new TranslatableMarkup('Governed access to the Radiant Composable Content Repository: context bundles, records, claims, generation rules, skills and the rendition log.'),
)]
final class Ccr extends McpPluginBase {

  private GovernanceContext $context;

  private ContextBundle $contextBundle;

  private RecordLookup $lookup;

  private RecordNormalizer $normalizer;

  private Retrievability $retrievability;

  private CcrSearch $search;

  private ClaimList $claims;

  private GenerationRules $rules;

  private RenditionWriter $renditions;

  private SkillCatalog $skills;

  private FactWriter $facts;

  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->context = $container->get('ccr_governance.context');
    $instance->retrievability = $container->get('ccr_governance.retrievability');
    $instance->contextBundle = $container->get('ccr_api.context_bundle');
    $instance->lookup = $container->get('ccr_api.lookup');
    $instance->normalizer = $container->get('ccr_api.normalizer');
    $instance->search = $container->get('ccr_api.search');
    $instance->claims = $container->get('ccr_api.claims');
    $instance->rules = $container->get('ccr_api.generation_rules');
    $instance->renditions = $container->get('ccr_api.rendition_writer');
    $instance->skills = $container->get('ccr_mcp.skills');
    $instance->facts = $container->get('ccr_api.fact_writer');
    return $instance;
  }

  public function getTools(): array {
    $channelUse = [
      'channel' => ['type' => 'string', 'description' => 'The t_channel the output is for, by key or slug, for example "sales-deck", "ai-website", "product-website", "answer-engine".'],
      'use' => ['type' => 'string', 'enum' => GovernanceContext::USES, 'description' => 'What the output will be used for. Records whose usage rights do not include it are withheld.'],
    ];
    $factChange = ['type' => 'object', 'properties' => [
      'key' => ['type' => 'string', 'description' => 'Stable key of the record, for example message.autonomous-enterprise-headline.'],
      'bundle' => ['type' => 'string', 'description' => 'Bundle machine name. Required with create.'],
      'create' => ['type' => 'boolean', 'description' => 'true to add a new record. Fails if the key exists.'],
      'changes' => ['type' => 'object', 'description' => 'Field name (as ccr_get_record returns it, without field_) to new value. References are stable keys. A new record needs title.'],
      'source' => ['type' => 'object', 'description' => 'Where the fact comes from. url, or document with location (page, slide, section or line); quote is the supporting words.', 'properties' => [
        'url' => ['type' => 'string'], 'document' => ['type' => 'string'], 'location' => ['type' => 'string'], 'quote' => ['type' => 'string'],
      ]],
      'reason' => ['type' => 'string', 'description' => 'Why the fact changes. Kept in the audit trail.'],
      'requested_by' => ['type' => 'string', 'description' => 'The person who asked for the change.'],
    ], 'required' => ['key', 'changes', 'source', 'reason']];
    $readOnly = new ToolAnnotations(readOnlyHint: TRUE, idempotentHint: TRUE, destructiveHint: FALSE, openWorldHint: FALSE);
    return [
      new Tool(
        name: 'get_context_bundle',
        description: 'Returns an assembly with every referenced record resolved two levels deep, plus its render recipe, channel spec, brand voice and guardrails, all filtered by governance. The primary input for generating a deliverable. Use only the records it returns.',
        inputSchema: ['type' => 'object', 'properties' => [
          'assembly_key' => ['type' => 'string', 'description' => 'Stable key of the assembly, for example company_overview.radiant-digital.'],
          'persona_key' => ['type' => 'string', 'description' => 'Optional d_persona key to write for.'],
          'recipe_key' => ['type' => 'string', 'description' => 'Optional g_render_recipe key, when the assembly has more than one recipe on the channel. Without it the default recipe is returned.'],
        ] + $channelUse, 'required' => ['assembly_key', 'channel', 'use']],
        annotations: $readOnly,
      ),
      new Tool(
        name: 'get_record',
        description: 'Returns one record by stable key, with its references as keys. Withheld if it fails the governance filter for the channel and use.',
        inputSchema: ['type' => 'object', 'properties' => [
          'key' => ['type' => 'string', 'description' => 'Stable key, for example product.tracklynk-lite.'],
          'bundle' => ['type' => 'string', 'description' => 'Optional bundle machine name, for example d_product.'],
        ] + $channelUse, 'required' => ['key', 'channel', 'use']],
        annotations: $readOnly,
      ),
      new Tool(
        name: 'search',
        description: 'Keyword (and, once enabled, semantic) search across approved domain, fragment and assembly records, filtered by governance.',
        inputSchema: ['type' => 'object', 'properties' => [
          'query' => ['type' => 'string'],
          'bundles' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Limit to these bundles, for example ["f_claim", "a_case_study"].'],
          'markets' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'd_market keys.'],
          'products' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'd_product keys.'],
        ] + $channelUse, 'required' => ['query', 'channel', 'use']],
        annotations: $readOnly,
      ),
      new Tool(
        name: 'list_claims',
        description: 'Approved claims about an organization, product or service, with qualifiers and supporting metrics. Use statements verbatim with their qualifiers and state no other figures.',
        inputSchema: ['type' => 'object', 'properties' => [
          'subject_key' => ['type' => 'string', 'description' => 'Key of a d_organization, d_product or d_service.'],
        ] + $channelUse, 'required' => ['subject_key', 'channel', 'use']],
        annotations: $readOnly,
      ),
      new Tool(
        name: 'get_generation_rules',
        description: 'The brand voice, channel specs and guardrails that apply to a scope (organization, product line or product) on a channel.',
        inputSchema: ['type' => 'object', 'properties' => [
          'scope_key' => ['type' => 'string', 'description' => 'Key of a d_organization, d_product_line or d_product.'],
        ] + $channelUse, 'required' => ['scope_key', 'channel', 'use']],
        annotations: $readOnly,
      ),
      new Tool(
        name: 'log_rendition',
        description: 'Records a generated output: the exact record revisions used, skill and recipe versions, model, prompt hash, guardrail results and output location. Call once per deliverable, after guardrail checks pass. Returns the rendition ID.',
        inputSchema: ['type' => 'object', 'properties' => [
          'assembly_key' => ['type' => 'string'],
          'records_used' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'meta.records_used from the context bundle: bundle:key:revision_id.'],
          'skill_key' => ['type' => 'string'],
          'skill_version' => ['type' => 'string'],
          'recipe_key' => ['type' => 'string'],
          'recipe_version' => ['type' => 'string'],
          'model' => ['type' => 'string'],
          'provider' => ['type' => 'string'],
          'prompt_hash' => ['type' => 'string'],
          'output_location' => ['type' => 'string', 'description' => 'URL where the deliverable lives.'],
          'guardrail_results' => ['type' => 'object', 'description' => 'Rule key to "passed", "warned" or "blocked".'],
        ] + $channelUse, 'required' => ['assembly_key', 'records_used', 'skill_version', 'output_location', 'channel', 'use']],
        annotations: new ToolAnnotations(readOnlyHint: FALSE, idempotentHint: FALSE, destructiveHint: FALSE, openWorldHint: FALSE),
      ),
      new Tool(
        name: 'list_skills',
        description: 'Approved CCR skills you may load, with name, description and version. Pick the skill whose description fits the request, then call ccr_get_skill.',
        inputSchema: ['type' => 'object', 'properties' => new \stdClass()],
        annotations: $readOnly,
      ),
      new Tool(
        name: 'get_skill',
        description: "One skill's full body plus its resolved brand voice, channel spec, guardrails and reference files. Follow the body's steps.",
        inputSchema: ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name']],
        annotations: $readOnly,
      ),
      new Tool(
        name: 'propose_fact_update',
        description: 'Shows what a fact change would do and writes nothing: each field before and after, the records that reference this one (what a change affects), and any other record that already holds the value. Call before ccr_apply_fact_update. One fact lives in one record: if a duplicate is reported, reference that record instead.',
        inputSchema: $factChange,
        annotations: $readOnly,
      ),
      new Tool(
        name: 'apply_fact_update',
        description: 'Changes facts on one CCR record, or creates the record, with its source, and approves the change. Refused if the value already lives in another record. The change is a new revision whose log holds the source, the reason and who asked; the approved revision stays live until the new one passes validation. Pages pick the change up the next time they are generated.',
        inputSchema: $factChange,
        annotations: new ToolAnnotations(readOnlyHint: FALSE, idempotentHint: FALSE, destructiveHint: FALSE, openWorldHint: FALSE),
      ),
    ];
  }

  public function executeTool(string $toolId, mixed $arguments): array {
    $args = is_array($arguments) ? $arguments : (array) $arguments;
    try {
      $result = match ($toolId) {
        'list_skills' => ['status' => 'ok', 'skills' => $this->skills->listing()],
        'get_skill' => $this->getSkill((string) ($args['name'] ?? '')),
        'propose_fact_update' => $this->facts->propose($args),
        'apply_fact_update' => $this->facts->apply($args),
        default => $this->governed($toolId, $args),
      };
    }
    catch (GovernanceRefusal $e) {
      $result = ['status' => 'error', 'error' => $e->reason, 'message' => $e->getMessage()];
    }
    finally {
      $this->context->close();
    }
    $isError = ($result['status'] ?? 'ok') !== 'ok';
    return [
      'content' => [['type' => 'text', 'text' => json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)]],
      'isError' => $isError,
    ];
  }

  private function governed(string $toolId, array $args): array {
    $this->context->open('mcp', $args['channel'] ?? NULL, $args['use'] ?? NULL);
    // A missing argument is an error, never an empty answer: a model that
    // misnames scope_key must not carry on believing there are no rules.
    $required = ['get_context_bundle' => 'assembly_key', 'get_record' => 'key', 'list_claims' => 'subject_key', 'get_generation_rules' => 'scope_key'];
    if (isset($required[$toolId]) && trim((string) ($args[$required[$toolId]] ?? '')) === '') {
      return ['status' => 'error', 'error' => 'missing_argument', 'message' => "The argument {$required[$toolId]} is required. Arguments received: " . (implode(', ', array_keys($args)) ?: 'none') . '.'];
    }
    if ($toolId === 'get_generation_rules' && !$this->lookup->load((string) $args['scope_key'])) {
      return ['status' => 'error', 'error' => 'not_found', 'message' => "No organization, product line or product with key {$args['scope_key']}."];
    }
    return match ($toolId) {
      'get_context_bundle' => $this->contextBundle->build((string) ($args['assembly_key'] ?? ''), $args['persona_key'] ?? NULL, $args['recipe_key'] ?? NULL),
      'get_record' => $this->getRecord((string) ($args['key'] ?? ''), $args['bundle'] ?? NULL),
      'search' => $this->search->search((string) ($args['query'] ?? ''), (array) ($args['bundles'] ?? []), (array) ($args['markets'] ?? []), (array) ($args['products'] ?? [])),
      'list_claims' => $this->claims->forSubject((string) ($args['subject_key'] ?? '')),
      'get_generation_rules' => ['status' => 'ok'] + $this->rules->forScope((string) ($args['scope_key'] ?? ''), (string) $args['channel']),
      'log_rendition' => $this->renditions->write($args),
      default => throw new \InvalidArgumentException("Unknown tool $toolId"),
    };
  }

  private function getRecord(string $key, ?string $bundle): array {
    $node = $this->lookup->load($key, $bundle ?: NULL);
    if (!$node) {
      return ['status' => 'error', 'error' => 'not_found', 'message' => "No record with key $key."];
    }
    if ($failed = $this->retrievability->check($node)) {
      return ['status' => 'error', 'error' => 'excluded', 'message' => "Record $key is withheld by governance ($failed). Do not substitute other content; tell the user.", 'failed_test' => $failed];
    }
    if ($failures = $this->retrievability->assemblyFailures($node)) {
      return ['status' => 'error', 'error' => 'required_reference_excluded', 'failed_references' => $failures];
    }
    return ['status' => 'ok', 'record' => $this->normalizer->normalize($node, fn($t) => $this->retrievability->test($t) === NULL)];
  }

  private function getSkill(string $name): array {
    $skill = $this->skills->byName($name);
    if (!$skill) {
      return ['status' => 'error', 'error' => 'not_found', 'message' => "No approved skill named $name is available to you. Call ccr_list_skills."];
    }
    return ['status' => 'ok', 'skill' => $this->skills->full($skill)];
  }

  public function getResources(): array {
    $out = [];
    foreach ($this->skills->available() as $name => $skill) {
      $out[] = new Resource(
        uri: "skill/$name",
        name: $name,
        description: (string) $skill->get('field_skill_description')->value,
        mimeType: 'text/markdown',
        text: NULL,
      );
    }
    return $out;
  }

  public function getResourceTemplates(): array {
    return [
      new ResourceTemplate(
        uriTemplate: 'record/{bundle}/{key}?channel={channel}&use={use}',
        name: 'CCR record',
        description: 'One governed record by bundle and stable key. channel and use are required.',
        mimeType: 'application/json',
      ),
    ];
  }

  public function readResource(string $resourceId): array {
    try {
      if (preg_match('#^skill/([a-z0-9-]+)$#', $resourceId, $m)) {
        $skill = $this->skills->byName($m[1]);
        if (!$skill) {
          return [];
        }
        return [new Resource(uri: $resourceId, name: $m[1], description: (string) $skill->get('field_skill_description')->value, mimeType: 'text/markdown', text: (string) $skill->get('field_skill_body')->value)];
      }
      if (preg_match('#^record/([a-z_]+)/([a-z0-9_.-]+)(?:\?(.*))?$#', $resourceId, $m)) {
        parse_str($m[3] ?? '', $query);
        $this->context->open('mcp', $query['channel'] ?? NULL, $query['use'] ?? NULL);
        $result = $this->getRecord($m[2], $m[1]);
        return [new Resource(uri: $resourceId, name: $m[2], description: 'CCR record', mimeType: 'application/json', text: json_encode($result, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT))];
      }
    }
    catch (GovernanceRefusal $e) {
      return [new Resource(uri: $resourceId, name: 'refused', description: $e->getMessage(), mimeType: 'application/json', text: json_encode(['status' => 'error', 'error' => $e->reason, 'message' => $e->getMessage()]))];
    }
    finally {
      $this->context->close();
    }
    return [];
  }

}

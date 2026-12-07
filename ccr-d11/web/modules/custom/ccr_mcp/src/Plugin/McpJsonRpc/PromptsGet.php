<?php

declare(strict_types=1);

namespace Drupal\ccr_mcp\Plugin\McpJsonRpc;

use Drupal\jsonrpc\Exception\JsonRpcException;
use Drupal\jsonrpc\Object\ParameterBag;
use Drupal\mcp\Plugin\McpJsonRpcMethodBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Returns a skill as a prompt; the prompt body is the skill body.
 *
 * @JsonRpcMethod(
 *   id = "prompts/get",
 *   usage = @Translation("Get a CCR skill as a prompt."),
 *   params = {
 *     "name" = @JsonRpcParameterDefinition(
 *       schema={"type"="string"},
 *       required=true,
 *       description=@Translation("The skill name.")
 *     ),
 *     "arguments" = @JsonRpcParameterDefinition(
 *       schema={"type"="object"},
 *       required=false,
 *       description=@Translation("Prompt arguments.")
 *     )
 *   }
 * )
 */
class PromptsGet extends McpJsonRpcMethodBase {

  protected $skills;

  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->skills = $container->get('ccr_mcp.skills');
    return $instance;
  }

  public function execute(ParameterBag $params) {
    $name = (string) $params->get('name');
    $skill = $this->skills->byName($name);
    if (!$skill) {
      throw JsonRpcException::fromPrevious(new \InvalidArgumentException("No approved skill named $name is available to you."));
    }
    $args = (array) ($params->get('arguments') ?? []);
    $text = (string) $skill->get('field_skill_body')->value;
    if (!empty($args['request'])) {
      $text .= "\n\n## Request\n\n" . $args['request'];
    }
    return [
      'description' => (string) $skill->get('field_skill_description')->value,
      'messages' => [
        ['role' => 'user', 'content' => ['type' => 'text', 'text' => $text]],
      ],
    ];
  }

  public static function outputSchema() {
    return [
      'type' => 'object',
      'required' => ['messages'],
      'properties' => ['description' => ['type' => 'string'], 'messages' => ['type' => 'array']],
    ];
  }

}

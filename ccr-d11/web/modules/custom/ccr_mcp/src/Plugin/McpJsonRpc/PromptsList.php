<?php

declare(strict_types=1);

namespace Drupal\ccr_mcp\Plugin\McpJsonRpc;

use Drupal\jsonrpc\Object\ParameterBag;
use Drupal\mcp\Plugin\McpJsonRpcMethodBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * One MCP prompt per approved skill the user may load (spec 14.1).
 *
 * @JsonRpcMethod(
 *   id = "prompts/list",
 *   usage = @Translation("List CCR skills as prompts."),
 *   params = {
 *     "cursor" = @JsonRpcParameterDefinition(
 *       schema={"type"="string"},
 *       required=false,
 *       description=@Translation("Pagination cursor (unused).")
 *     )
 *   }
 * )
 */
class PromptsList extends McpJsonRpcMethodBase {

  protected $skills;

  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->skills = $container->get('ccr_mcp.skills');
    return $instance;
  }

  public function execute(ParameterBag $params) {
    $prompts = [];
    foreach ($this->skills->listing() as $skill) {
      $prompts[] = [
        'name' => $skill['name'],
        'description' => $skill['description'],
        'arguments' => [
          ['name' => 'request', 'description' => 'What you want generated, for example "for a federal audience".', 'required' => FALSE],
        ],
      ];
    }
    return ['prompts' => $prompts];
  }

  public static function outputSchema() {
    return [
      'type' => 'object',
      'required' => ['prompts'],
      'properties' => ['prompts' => ['type' => 'array']],
    ];
  }

}

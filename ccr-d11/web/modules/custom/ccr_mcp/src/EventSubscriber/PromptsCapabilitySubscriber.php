<?php

declare(strict_types=1);

namespace Drupal\ccr_mcp\EventSubscriber;

use Drupal\Core\Routing\RouteMatchInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Advertises the prompts capability and names the server in initialize.
 *
 * The contrib MCP module's initialize method declares tools and resources
 * only, and its JSON-RPC method definitions cannot be altered. Clients look
 * for "prompts" in the capabilities before calling prompts/list, so it is
 * added to the initialize response here. The body is decoded as objects so
 * empty capability objects stay {} rather than becoming [].
 */
final class PromptsCapabilitySubscriber implements EventSubscriberInterface {

  public function __construct(
    private readonly RouteMatchInterface $routeMatch,
  ) {}

  public static function getSubscribedEvents(): array {
    return [KernelEvents::RESPONSE => ['onResponse', 0]];
  }

  public function onResponse(ResponseEvent $event): void {
    if ($this->routeMatch->getRouteName() !== 'mcp.post') {
      return;
    }
    $response = $event->getResponse();
    $body = json_decode((string) $response->getContent());
    if (!is_object($body) && !is_array($body)) {
      return;
    }
    $changed = FALSE;
    foreach (is_array($body) ? $body : [$body] as $message) {
      if (is_object($message) && isset($message->result->capabilities, $message->result->protocolVersion)) {
        $message->result->capabilities->prompts = (object) ['listChanged' => FALSE];
        $message->result->serverInfo = (object) ['name' => 'Radiant CCR', 'version' => '1.0.0'];
        $message->result->instructions = 'Radiant CCR. Generate only from CCR records: call ccr_list_skills, then ccr_get_skill, and follow the skill. Every content tool needs a channel and a use.';
        $changed = TRUE;
      }
    }
    if ($changed) {
      $response->setContent(json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
  }

}

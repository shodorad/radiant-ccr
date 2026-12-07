<?php

declare(strict_types=1);

namespace Drupal\ccr_governance\EventSubscriber;

use Drupal\ccr_governance\GovernanceContext;
use Drupal\ccr_governance\GovernanceRefusal;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Opens the governance context for JSON:API and closes every other door.
 *
 *  - Anonymous users reach only the login and OAuth routes (spec 18).
 *  - Every JSON:API request must name a channel and a use, as ccr_channel
 *    and ccr_use (spec 14, step 3),
 *    and may not include deeper than the configured depth (spec 14, JSON:API
 *    step 5).
 */
final class GovernedRequestSubscriber implements EventSubscriberInterface {

  public function __construct(
    private readonly GovernanceContext $context,
    private readonly AccountProxyInterface $currentUser,
    private readonly RouteMatchInterface $routeMatch,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  public static function getSubscribedEvents(): array {
    // After routing (32) and authentication (300).
    return [KernelEvents::REQUEST => ['onRequest', 30]];
  }

  public function onRequest(RequestEvent $event): void {
    if (!$event->isMainRequest()) {
      return;
    }
    $request = $event->getRequest();
    $routeName = (string) $this->routeMatch->getRouteName();
    $settings = $this->configFactory->get('ccr_governance.settings');

    if ($this->currentUser->isAnonymous() && $routeName !== '') {
      $allowed = FALSE;
      foreach ($settings->get('anonymous_route_prefixes') ?? [] as $prefix) {
        if (str_starts_with($routeName, $prefix)) {
          $allowed = TRUE;
          break;
        }
      }
      if (!$allowed) {
        $event->setResponse(new JsonResponse(['error' => 'Authentication required.'], 401, ['WWW-Authenticate' => 'Bearer']));
        return;
      }
    }

    $route = $this->routeMatch->getRouteObject();
    if (!$route || !$route->getDefault('_is_jsonapi')) {
      return;
    }
    if ($routeName === 'jsonapi.resource_list') {
      // The entry point lists resource types only.
      return;
    }

    $maxDepth = (int) ($settings->get('max_include_depth') ?? 2);
    foreach (array_filter(explode(',', (string) $request->query->get('include', ''))) as $path) {
      if (count(explode('.', trim($path))) > $maxDepth) {
        $event->setResponse($this->error(400, 'include_depth', "Include paths are limited to $maxDepth levels."));
        return;
      }
    }

    try {
      // JSON:API only allows implementation-specific query parameters that
      // contain a non a-z character, hence ccr_channel and ccr_use.
      $this->context->open('jsonapi', $request->query->get('ccr_channel'), $request->query->get('ccr_use'));
    }
    catch (GovernanceRefusal $e) {
      $event->setResponse($this->error($e->reason === 'missing_context' || $e->reason === 'unknown_use' ? 400 : 403, $e->reason, $e->getMessage()));
    }
  }

  private function error(int $status, string $code, string $detail): JsonResponse {
    return new JsonResponse([
      'jsonapi' => ['version' => '1.0'],
      'errors' => [[
        'status' => (string) $status,
        'code' => $code,
        'title' => 'Refused by the CCR governance filter',
        'detail' => $detail,
      ]],
    ], $status, ['Content-Type' => 'application/vnd.api+json']);
  }

}

<?php

declare(strict_types=1);

namespace Drupal\ccr_api\Controller;

use Drupal\ccr_api\ContextBundle;
use Drupal\ccr_api\JsonLd;
use Drupal\ccr_api\Readiness;
use Drupal\ccr_api\RecordLookup;
use Drupal\ccr_api\RecordNormalizer;
use Drupal\ccr_governance\GovernanceContext;
use Drupal\ccr_governance\GovernanceRefusal;
use Drupal\ccr_governance\Retrievability;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * REST routes of the CCR (spec 14 "Context bundle endpoint").
 */
final class CcrApiController extends ControllerBase {

  use AutowireTrait;

  public function __construct(
    private readonly GovernanceContext $context,
    private readonly ContextBundle $contextBundle,
    private readonly RecordLookup $lookup,
    private readonly RecordNormalizer $normalizer,
    private readonly Retrievability $retrievability,
    private readonly Readiness $readiness,
    private readonly JsonLd $jsonLd,
  ) {}

  public function contextBundle(Request $request): JsonResponse {
    if ($refused = $this->open($request)) {
      return $refused;
    }
    $assembly = (string) $request->query->get('assembly', '');
    if ($assembly === '') {
      return $this->json(['status' => 'error', 'error' => 'missing_assembly', 'message' => 'Pass ?assembly=<assembly key>.'], 400);
    }
    $bundle = $this->contextBundle->build($assembly, $request->query->get('persona'));
    return $this->json($bundle, $bundle['status'] === 'ok' ? 200 : ($bundle['error'] === 'not_found' ? 404 : 403));
  }

  public function record(Request $request, string $key): JsonResponse {
    if ($refused = $this->open($request)) {
      return $refused;
    }
    $node = $this->lookup->load($key);
    if (!$node) {
      return $this->json(['status' => 'error', 'error' => 'not_found'], 404);
    }
    if ($failed = $this->retrievability->check($node)) {
      return $this->json(['status' => 'error', 'error' => 'excluded', 'failed_test' => $failed], 403);
    }
    return $this->json(['status' => 'ok', 'record' => $this->normalizer->normalize($node, fn($t) => $this->retrievability->test($t) === NULL)]);
  }

  public function readinessJson(): JsonResponse {
    return $this->json(['targets' => $this->readiness->report()]);
  }

  public function readinessPage(): array {
    $build = [];
    foreach ($this->readiness->report() as $target) {
      $rows = [];
      foreach ($target['requirements'] as $r) {
        $rows[] = [
          $r['label'],
          $r['bundle'],
          $r['approved'] . ' / ' . $r['required'],
          $r['in_ccr'],
          $r['ok'] ? $this->t('Met') : $this->t('Missing @n', ['@n' => $r['required'] - $r['approved']]),
        ];
      }
      $build[$target['id']] = [
        '#type' => 'details',
        '#open' => TRUE,
        '#title' => $this->t('@label: @status (@met of @total requirements met)', [
          '@label' => $target['label'],
          '@status' => $target['ready'] ? $this->t('ready') : $this->t('not ready'),
          '@met' => $target['met'],
          '@total' => $target['total'],
        ]),
        'table' => [
          '#type' => 'table',
          '#header' => [$this->t('Requirement'), $this->t('Bundle'), $this->t('Approved / required'), $this->t('In the CCR (any state)'), $this->t('Status')],
          '#rows' => $rows,
        ],
      ];
    }
    $build['#cache']['max-age'] = 0;
    return $build;
  }

  public function predicates(): JsonResponse {
    return $this->json(['predicates' => $this->jsonLd->predicateRegistry()]);
  }

  private function open(Request $request): ?JsonResponse {
    try {
      $this->context->open('api', $request->query->get('channel'), $request->query->get('use'));
      return NULL;
    }
    catch (GovernanceRefusal $e) {
      return $this->json(['status' => 'error', 'error' => $e->reason, 'message' => $e->getMessage()], in_array($e->reason, ['missing_context', 'unknown_use'], TRUE) ? 400 : 403);
    }
  }

  private function json(array $data, int $status = 200): JsonResponse {
    $response = new JsonResponse($data, $status);
    $response->setEncodingOptions(JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    $response->headers->set('Cache-Control', 'no-store');
    return $response;
  }

}

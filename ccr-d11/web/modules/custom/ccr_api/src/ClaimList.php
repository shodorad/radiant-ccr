<?php

declare(strict_types=1);

namespace Drupal\ccr_api;

use Drupal\ccr_governance\Retrievability;

/**
 * Approved claims about one subject, with qualifiers and metrics (spec 14).
 */
final class ClaimList {

  private const SUBJECT_FIELDS = [
    'd_organization' => 'field_ref_subject_org',
    'd_product' => 'field_ref_subject_product',
    'd_service' => 'field_ref_subject_service',
  ];

  public function __construct(
    private readonly RecordLookup $lookup,
    private readonly RecordNormalizer $normalizer,
    private readonly Retrievability $retrievability,
  ) {}

  public function forSubject(string $subjectKey): array {
    $subject = $this->lookup->load($subjectKey);
    if (!$subject || !isset(self::SUBJECT_FIELDS[$subject->bundle()])) {
      return ['status' => 'error', 'error' => 'not_found', 'message' => "No organization, product or service with key $subjectKey."];
    }
    $claims = [];
    $excluded = 0;
    foreach ($this->lookup->loadBundle('f_claim', [self::SUBJECT_FIELDS[$subject->bundle()] => $subject->id()]) as $claim) {
      if ($this->retrievability->check($claim) !== NULL) {
        $excluded++;
        continue;
      }
      $metrics = [];
      foreach ($claim->get('field_ref_metrics')->referencedEntities() as $metric) {
        if ($this->retrievability->check($metric) === NULL) {
          $metrics[] = $this->normalizer->normalize($metric, fn($t) => $this->retrievability->test($t) === NULL);
        }
      }
      $claims[] = [
        'key' => $this->normalizer->publicKey($claim),
        'statement' => (string) $claim->get('field_claim_statement')->value,
        'qualifier' => $claim->get('field_claim_qualifier')->value,
        'type' => $claim->get('field_claim_type')->value,
        'confidence' => $claim->get('field_confidence')->value,
        'revision_id' => (int) $claim->getRevisionId(),
        'metrics' => $metrics,
      ];
    }
    return [
      'status' => 'ok',
      'subject' => $this->normalizer->summary($subject),
      'claims' => $claims,
      'excluded_count' => $excluded,
      'rule' => 'Use each statement verbatim. Where a qualifier is present it must appear with the statement. State no other figures.',
    ];
  }

}

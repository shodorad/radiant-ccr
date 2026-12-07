<?php

declare(strict_types=1);

namespace Drupal\ccr_api\Drush\Commands;

use Drupal\ccr_api\JsonLd;
use Drupal\ccr_api\Readiness;
use Drupal\ccr_api\SeedRunner;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for building and operating the CCR.
 */
final class CcrCommands extends DrushCommands {

  use AutowireTrait;

  /**
   * OAuth clients of spec 14 (client credentials, automated jobs) plus the
   * Claude Desktop client (authorization code + PKCE, spec 14.1).
   */
  private const CLIENTS = [
    'rendering-service' => [
      'label' => 'Rendering service',
      'user' => 'svc-rendering-service',
      'role' => 'ccr_rendering_service',
      'scopes' => ['ccr_read', 'ccr_rendition_write'],
      'grants' => ['client_credentials'],
      'confidential' => TRUE,
    ],
    'rendering-service-restricted' => [
      'label' => 'Rendering service (restricted, federal deliverables only)',
      'user' => 'svc-rendering-restricted',
      'role' => 'ccr_rendering_service',
      'scopes' => ['ccr_read', 'ccr_rendition_write', 'ccr_restricted'],
      'grants' => ['client_credentials'],
      'confidential' => TRUE,
    ],
    'fact-editor' => [
      'label' => 'Fact editor (agents changing facts through the MCP)',
      'user' => 'svc-fact-editor',
      'role' => 'ccr_fact_editor',
      'scopes' => ['ccr_facts_write'],
      'grants' => ['client_credentials'],
      'confidential' => TRUE,
    ],
    'channel-reader' => [
      'label' => 'Channel reader',
      'user' => 'svc-channel-reader',
      'role' => 'ccr_channel_reader',
      'scopes' => ['ccr_read_public'],
      'grants' => ['client_credentials'],
      'confidential' => TRUE,
    ],
    'claude-desktop' => [
      'label' => 'Claude Desktop (CCR connector)',
      'user' => NULL,
      'role' => NULL,
      'scopes' => ['ccr_generator', 'ccr_rendition_write'],
      'grants' => ['authorization_code', 'refresh_token'],
      'confidential' => FALSE,
      'pkce' => TRUE,
      'redirect' => 'https://claude.ai/api/mcp/auth_callback',
    ],
  ];

  public function __construct(
    private readonly SeedRunner $seedRunner,
    private readonly Readiness $readiness,
    private readonly JsonLd $jsonLd,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct();
  }

  /**
   * Load seed/<layer>/<bundle>.json through the Migrate API (spec 16).
   */
  #[CLI\Command(name: 'ccr:seed')]
  #[CLI\Option(name: 'passes', description: 'Import passes; the second resolves forward references.')]
  #[CLI\Usage(name: 'drush ccr:seed', description: 'Seed every bundle in load order, twice.')]
  public function seed(array $options = ['passes' => 2]): void {
    $files = SeedRunner::seedFiles();
    $this->io()->writeln(sprintf('Seed path: %s (%d files)', SeedRunner::seedPath(), count($files)));
    $report = $this->seedRunner->run(max(1, (int) ($options['passes'] ?: 2)), fn(string $line) => $this->io()->writeln($line));
    $messages = 0;
    foreach ($report as $id => $r) {
      foreach ($r['messages'] as $m) {
        $this->io()->warning("$id: $m");
        $messages++;
      }
    }
    $this->io()->success(sprintf('%d seed migrations, %d unresolved references after the last pass.', count($report), $messages));
  }

  /**
   * Generation target readiness: records approved versus required (spec 17).
   */
  #[CLI\Command(name: 'ccr:readiness')]
  #[CLI\Option(name: 'format', description: 'table or json')]
  public function readiness(array $options = ['format' => 'table']): void {
    $report = $this->readiness->report();
    if ($options['format'] === 'json') {
      $this->io()->writeln(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
      return;
    }
    foreach ($report as $t) {
      $this->io()->section(sprintf('%s: %s (%d/%d)', $t['label'], $t['ready'] ? 'READY' : 'not ready', $t['met'], $t['total']));
      $rows = array_map(fn($r) => [$r['label'], $r['bundle'], $r['approved'] . '/' . $r['required'], $r['in_ccr'], $r['ok'] ? 'ok' : 'missing'], $t['requirements']);
      $this->io()->table(['Requirement', 'Bundle', 'Approved/required', 'In CCR', ''], $rows);
    }
  }

  /**
   * Create or update the OAuth clients and their service users.
   *
   * Secrets come from the environment (CCR_OAUTH_SECRET_<CLIENT>, upper
   * case with underscores), never from configuration.
   */
  #[CLI\Command(name: 'ccr:oauth-clients')]
  public function oauthClients(): void {
    $users = $this->entityTypeManager->getStorage('user');
    $consumers = $this->entityTypeManager->getStorage('consumer');
    foreach (self::CLIENTS as $clientId => $c) {
      $uid = NULL;
      if ($c['user']) {
        $account = current($users->loadByProperties(['name' => $c['user']])) ?: $users->create([
          'name' => $c['user'],
          'mail' => $c['user'] . '@ccr.invalid',
          'status' => 1,
          'pass' => bin2hex(random_bytes(24)),
        ]);
        $account->set('roles', [$c['role']]);
        $account->save();
        $uid = $account->id();
      }
      $consumer = current($consumers->loadByProperties(['client_id' => $clientId])) ?: $consumers->create(['client_id' => $clientId]);
      $consumer->set('label', $c['label']);
      $consumer->set('grant_types', $c['grants']);
      $consumer->set('scopes', $c['scopes']);
      $consumer->set('confidential', $c['confidential']);
      $consumer->set('pkce', $c['pkce'] ?? FALSE);
      $consumer->set('user_id', $uid);
      $consumer->set('access_token_expiration', 3600);
      $consumer->set('redirect', $c['redirect'] ?? NULL);
      $consumer->set('third_party', TRUE);
      $env = 'CCR_OAUTH_SECRET_' . strtoupper(str_replace('-', '_', $clientId));
      if ($c['confidential']) {
        $secret = getenv($env);
        if ($secret) {
          $consumer->set('secret', $secret);
        }
        elseif ($consumer->isNew()) {
          $secret = bin2hex(random_bytes(24));
          $consumer->set('secret', $secret);
          $this->io()->note("$clientId: generated secret (store it in the secret store as $env): $secret");
        }
      }
      $consumer->save();
      $this->io()->writeln(sprintf('%-30s %s; scopes %s', $clientId, implode('+', $c['grants']), implode(', ', $c['scopes'])));
    }
  }

  /**
   * Nightly JSON-LD export of approved records (spec 22).
   */
  #[CLI\Command(name: 'ccr:jsonld-export')]
  #[CLI\Argument(name: 'path', description: 'Output file (default: private://ccr/ccr-graph.jsonld)')]
  public function jsonldExport(string $path = ''): void {
    $graph = $this->jsonLd->exportGraph();
    $path = $path ?: 'public://ccr-export/ccr-graph.jsonld';
    $dir = dirname($path);
    \Drupal::service('file_system')->prepareDirectory($dir, 1 | 2);
    file_put_contents($path, json_encode($graph, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $this->io()->success(sprintf('%d records written to %s', count($graph['@graph']), $path));
  }

  /**
   * Print the predicate registry (spec 22).
   */
  #[CLI\Command(name: 'ccr:predicates')]
  public function predicates(): void {
    $rows = array_map(fn($p) => [$p['field'], $p['predicate'], $p['domain'], implode(', ', $p['range'])], $this->jsonLd->predicateRegistry());
    $this->io()->table(['Field', 'Predicate', 'Domain', 'Range'], $rows);
  }

}

<?php

declare(strict_types=1);

namespace Drupal\ccr_api;

use Drupal\migrate\MigrateExecutable;
use Drupal\migrate\MigrateMessage;
use Drupal\migrate\Plugin\MigrationInterface;
use Drupal\migrate\Plugin\MigrationPluginManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Runs the seed migrations in the spec 16 load order, twice.
 */
final class SeedRunner {

  /**
   * Spec 16 load order (dependencies first).
   */
  public const LOAD_ORDER = [
    ['taxonomy'],
    ['d_location', 'd_organization', 'd_credential'],
    ['d_market', 'd_sub_market', 'd_persona', 'd_contract_vehicle', 'd_client'],
    ['d_platform', 'd_platform_component', 'd_integration'],
    ['d_service', 'd_solution', 'd_product_line', 'd_product', 'd_feature', 'd_package'],
    ['d_use_case', 'd_person'],
    ['f_engagement', 'f_team_role', 'f_metric', 'f_claim', 'f_testimonial', 'f_recognition', 'f_client_reference'],
    ['f_message', 'f_value_prop', 'f_faq', 'f_insight'],
    ['a_'],
    ['g_brand_voice', 'g_channel_spec', 'g_guardrail', 'g_render_recipe', 'g_skill'],
  ];

  public function __construct(
    #[Autowire(service: 'plugin.manager.migration')]
    private readonly MigrationPluginManagerInterface $migrationManager,
  ) {}

  /**
   * Seed directory: <project root>/seed, overridable with CCR_SEED_PATH.
   */
  public static function seedPath(): string {
    return getenv('CCR_SEED_PATH') ?: dirname(DRUPAL_ROOT) . '/seed';
  }

  /**
   * @return string[]
   */
  public static function seedFiles(): array {
    return glob(self::seedPath() . '/*/*.json') ?: [];
  }

  public static function weight(string $bundle): int {
    foreach (self::LOAD_ORDER as $i => $group) {
      foreach ($group as $j => $entry) {
        if ($entry === $bundle || ($entry === 'taxonomy' && str_starts_with($bundle, 't_')) || ($entry === 'a_' && str_starts_with($bundle, 'a_'))) {
          return $i * 100 + $j;
        }
      }
    }
    return 9999;
  }

  /**
   * @return \Drupal\migrate\Plugin\MigrationInterface[]
   *   Seed migrations in load order.
   */
  public function migrations(): array {
    $this->migrationManager->clearCachedDefinitions();
    $migrations = $this->migrationManager->createInstancesByTag('ccr_seed');
    uasort($migrations, fn(MigrationInterface $a, MigrationInterface $b) => ($a->getPluginDefinition()['weight'] ?? 0) <=> ($b->getPluginDefinition()['weight'] ?? 0));
    return $migrations;
  }

  /**
   * Imports every seed file; the second pass resolves forward references.
   *
   * @return array<string, array{processed: int, created: int, updated: int, failed: int, messages: string[]}>
   */
  public function run(int $passes = 2, ?callable $log = NULL): array {
    $report = [];
    for ($pass = 1; $pass <= $passes; $pass++) {
      foreach ($this->migrations() as $id => $migration) {
        if ($pass > 1) {
          $migration->getIdMap()->prepareUpdate();
        }
        $migration->setStatus(MigrationInterface::STATUS_IDLE);
        $before = $migration->getIdMap()->importedCount();
        $executable = new MigrateExecutable($migration, new MigrateMessage());
        $executable->import();
        $map = $migration->getIdMap();
        $messages = [];
        foreach ($map->getMessages() as $m) {
          $messages[] = $m->message;
        }
        $report[$id] = [
          'processed' => $map->processedCount(),
          'imported' => $map->importedCount(),
          'created_this_pass' => max(0, $map->importedCount() - $before),
          'failed' => $map->errorCount(),
          'messages' => $pass === $passes ? array_values(array_unique($messages)) : [],
        ];
        if ($pass === $passes) {
          $map->clearMessages();
        }
        $log && $log(sprintf('pass %d  %-40s imported %d, failed %d', $pass, $id, $map->importedCount(), $map->errorCount()));
      }
    }
    return $report;
  }

}

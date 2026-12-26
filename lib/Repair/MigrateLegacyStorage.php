<?php

/**
 * Declares the legacy → OpenRegister cutover complete, on a path that runs.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * `integriq.storage_migrated` gates
 * {@see \OCA\Integriq\Service\Integration\SynchronizationContractProvider::isEnabled()}
 * — while it is false, "Synced from" provenance is absent from every object in
 * the instance. Two places already try to set it, and NEITHER can on a fresh
 * install:
 *
 *   * {@see \OCA\Integriq\Migration\Version2Date20260908000000} sets it
 *     from `postSchemaChange()`.
 *   * {@see \OCA\Integriq\Migration\Version2Date20260908000000} sets it
 *     from `postSchemaChange()` too — added specifically to fix the fresh-install
 *     case, and placed in the one hook that fresh installs skip.
 *
 * The mechanism, in Nextcloud core: `Installer::installAppLastSteps()` calls
 * `$ms->migrate('latest', $previousVersion === '')`, so a first install passes
 * `$schemaOnly = true`. `MigrationService::migrate()` then routes to
 * `migrateSchemaOnly()`, which calls ONLY `changeSchema()` on each migration and
 * then marks every version as executed — `preSchemaChange` and `postSchemaChange`
 * never run, and because the versions are recorded, they never will. The same
 * method guards `repair-steps.post-migration` behind `$previousVersion !== ''`,
 * so those are skipped on a first install as well.
 *
 * `repair-steps.install` is the only hook that runs unconditionally on a first
 * install, which is why this work lives in a repair step wired under BOTH
 * `<install>` and `<post-migration>`.
 *
 * @category Repair
 * @package  OCA\Integriq\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Repair;

use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Service\Migration\LegacyToRegisterMigratorInterface;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Sets `storage_migrated` once no legacy table holds rows, copying any that do.
 */
class MigrateLegacyStorage implements IRepairStep {

	/**
	 * The legacy tables, unprefixed, dependents before the rows they point at.
	 *
	 * Mirrors `Version2Date20260908000000::LEGACY_TABLES`. The two are pinned
	 * identical by
	 * {@see \OCA\Integriq\Tests\Unit\Repair\MigrateLegacyStorageTest}, so
	 * a table added to one and not the other fails a test rather than silently
	 * dropping out of the cutover check.
	 *
	 * @var string[]
	 */
	public const LEGACY_TABLES = [
		// Dependent / log tables first.
		'openconnector_synchronization_contract_logs',
		'openconnector_synchronization_logs',
		'openconnector_job_logs',
		'openconnector_call_logs',
		'openconnector_event_messages',
		// Mid-tier referencing tables.
		'openconnector_synchronization_contracts',
		'openconnector_synchronizations',
		'openconnector_event_subscriptions',
		'openconnector_events',
		// Leaf tables (no inter-app FKs). The table names below are FROZEN on
		// the old id: they are the legacy schema this step reads FROM, created
		// by migrations that have already run. No rename migration exists.
		'openconnector_endpoints',
		'openconnector_sources',
		'openconnector_jobs',
		'openconnector_mappings',
		'openconnector_rules',
		'openconnector_consumers',
	];

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves LegacyToRegisterMigrator lazily,
	 *                                      so an instance whose legacy tables are
	 *                                      already gone never builds it.
	 * @param IAppConfig $appConfig Reads and writes `storage_migrated`.
	 * @param IDBConnection $db Used to count rows in the legacy tables.
	 * @param LoggerInterface $logger Non-fatal diagnostics.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly IAppConfig $appConfig,
		private readonly IDBConnection $db,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Human-readable name surfaced by `occ` during install / upgrade.
	 *
	 * @return string The step name.
	 */
	public function getName(): string {
		return 'Complete the Integriq legacy → OpenRegister storage cutover';
	}//end getName()

	/**
	 * Copy any remaining legacy rows, then declare the cutover complete.
	 *
	 * @param IOutput $output Progress channel piped to occ stdout.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md
	 */
	public function run(IOutput $output): void {
		if ($this->appConfig->getValueString(AppIdentity::APP_ID, 'storage_migrated', 'false') === 'true') {
			$output->info('Integriq: storage_migrated is already true — nothing to do.');
			return;
		}

		$remaining = $this->tablesHoldingRows(output: $output);
		if ($this->settle(remaining: $remaining, output: $output) === true) {
			return;
		}

		$output->info(
			sprintf('Integriq: %d legacy table(s) still hold rows — running the row migration.', $remaining)
		);

		$this->migrateRemainingRows(output: $output);
	}//end run()

	/**
	 * Declare the cutover when nothing is left to migrate, or explain why it cannot be.
	 *
	 * @param int     $remaining Non-empty legacy tables, or -1 when a count failed.
	 * @param IOutput $output    Progress channel.
	 *
	 * @return bool True when the run is finished, false when rows still need migrating.
	 */
	private function settle(int $remaining, IOutput $output): bool {
		// -1 is "at least one count FAILED", not "one table". The contents of
		// an uncountable table are unknown, and declaring the cutover complete
		// over unknown data would strand those rows outside OpenRegister with
		// nothing left pointing at them.
		if ($remaining === -1) {
			$this->warnUncountable(output: $output);
			return true;
		}

		if ($remaining === 0) {
			$this->declareCutover(output: $output);
			return true;
		}

		return false;
	}//end settle()

	/**
	 * Say why the cutover cannot be declared when a table could not be counted.
	 *
	 * @param IOutput $output Progress channel.
	 *
	 * @return void
	 */
	private function warnUncountable(IOutput $output): void {
		$output->warning(
			'Integriq: could not count every legacy table, so the cutover cannot be declared'
			. ' complete. Leaving storage_migrated untouched; re-run `occ maintenance:repair` once'
			. ' the database is reachable.'
		);
	}//end warnUncountable()

	/**
	 * Flag the storage as migrated and say so.
	 *
	 * @param IOutput $output Progress channel.
	 *
	 * @return void
	 */
	private function declareCutover(IOutput $output): void {
		$this->appConfig->setValueString(AppIdentity::APP_ID, 'storage_migrated', 'true');
		$output->info(
			'Integriq: no legacy table holds rows — storage_migrated set to true.'
			. ' Sync-contract provenance ("Synced from") is enabled.'
		);
	}//end declareCutover()

	/**
	 * How many legacy tables still exist AND hold at least one row.
	 *
	 * A table that no longer exists is not a gap: `Version2Date20260908000000`
	 * drops each one once it is empty, and on a fresh install the whole set is
	 * dropped in the same schema pass that created it, so a first install
	 * legitimately finds none of them.
	 *
	 * @param IOutput $output Progress channel.
	 *
	 * @return integer The number of non-empty tables, or -1 when any count failed.
	 */
	private function tablesHoldingRows(IOutput $output): int {
		$nonEmpty = 0;

		foreach (self::LEGACY_TABLES as $table) {
			$rows = $this->rowCount(table: $table, output: $output);
			if ($rows < 0) {
				return -1;
			}

			if ($rows > 0) {
				$nonEmpty++;
			}
		}

		return $nonEmpty;
	}//end tablesHoldingRows()

	/**
	 * The row count of one legacy table: 0 when it does not exist, -1 when it cannot be read.
	 *
	 * @param string  $table  The legacy table name
	 * @param IOutput $output The repair output
	 *
	 * @return int
	 */
	private function rowCount(string $table, IOutput $output): int {
		try {
			return $this->countRows(table: $table, output: $output);
		} catch (\Throwable $e) {
			return $this->countFailed(failure: ['table' => $table, 'output' => $output, 'error' => $e]);
		}
	}//end rowCount()

	/**
	 * Count one legacy table, reading nothing when it is gone.
	 *
	 * @param string  $table  The legacy table name
	 * @param IOutput $output The repair output
	 *
	 * @return int The row count, 0 when the table does not exist, -1 when the count returned nothing.
	 */
	private function countRows(string $table, IOutput $output): int {
		if ($this->db->tableExists($table) === false) {
			return 0;
		}

		// `fetchOne()`, not `fetchAssociative()`: the latter only
		// reached `OCP\DB\IResult` in Nextcloud 33, and this app
		// advertises `min-version="32"`. On 32 it raises an Error that
		// the catch in rowCount() would turn into "cannot count", which reads
		// as a database problem rather than a missing method.
		$qb = $this->db->getQueryBuilder();
		$count = $qb->select($qb->func()->count('*', 'c'))->from($table)->executeQuery()->fetchOne();

		// A COUNT always has one row, so `false` means the read
		// produced nothing. `(int) false` is 0, which would be read
		// as an empty table and let the cutover be declared complete
		// over contents nobody measured.
		if ($count === false) {
			$output->warning(sprintf('Integriq: legacy table `%s` returned no count.', $table));
			return -1;
		}

		return (int)$count;
	}//end countRows()

	/**
	 * Report a count that raised, and answer "cannot count".
	 *
	 * @param array{table: string, output: IOutput, error: \Throwable} $failure The table, the output and what was thrown.
	 *
	 * @return int Always -1.
	 */
	private function countFailed(array $failure): int {
		$failure['output']->warning(
			sprintf('Integriq: could not count legacy table `%s`: %s', $failure['table'], $failure['error']->getMessage())
		);
		$this->logger->warning(
			sprintf('Integriq: legacy row count failed for %s', $failure['table']),
			['exception' => $failure['error']->getMessage()]
		);
		return -1;
	}//end countFailed()

	/**
	 * Hand the remaining rows to the migrator, which flips the flag itself.
	 *
	 * Deliberately does NOT set the flag on its own afterwards: `migrateAll()`
	 * only sets it on a full, non-dry, skip-free run, and second-guessing that
	 * here would declare a cutover complete over rows it reported as skipped.
	 *
	 * @param IOutput $output Progress channel.
	 *
	 * @return void
	 */
	private function migrateRemainingRows(IOutput $output): void {
		$migrator = $this->resolveMigrator(output: $output);
		if ($migrator === null) {
			return;
		}

		try {
			$results = $migrator->migrateAll(dryRun: false, entitySlug: null, batchSize: 10000);
		} catch (\Throwable $e) {
			$output->warning('Integriq: the legacy row migration failed: ' . $e->getMessage());
			$this->logger->error(
				'Integriq: migrateAll() failed',
				['exception' => $e->getMessage()]
			);
			return;
		}

		$this->reportResults(output: $output, results: $results);
		$this->reportCutover(output: $output);

	}//end migrateRemainingRows()

	/**
	 * The legacy migrator, or null after saying why it could not be resolved.
	 *
	 * @param IOutput $output Progress channel.
	 *
	 * @return LegacyToRegisterMigratorInterface|null The migrator.
	 */
	private function resolveMigrator(IOutput $output): ?LegacyToRegisterMigratorInterface {
		try {
			return $this->container->get(LegacyToRegisterMigratorInterface::class);
		} catch (\Throwable $e) {
			$output->warning(
				'Integriq: could not resolve the legacy migrator (' . $e->getMessage() . ').'
				. ' Run `occ integriq:migrate-storage` once OpenRegister is enabled.'
			);
			$this->logger->error('Integriq: LegacyToRegisterMigrator resolution failed', ['exception' => $e->getMessage()]);
			return null;
		}

	}//end resolveMigrator()

	/**
	 * One progress line per migrated entity.
	 *
	 * @param IOutput                         $output  Progress channel.
	 * @param array<int, array<string,mixed>> $results The migrator's per-entity results.
	 *
	 * @return void
	 */
	private function reportResults(IOutput $output, array $results): void {
		foreach ($results as $perEntity) {
			$output->info(
				sprintf(
					'  %s: legacy=%d migrated=%d skipped=%d',
					($perEntity['slug'] ?? '?'),
					(int)($perEntity['legacyCount'] ?? 0),
					(int)($perEntity['migratedCount'] ?? 0),
					(int)($perEntity['skipped'] ?? 0)
				)
			);
		}

	}//end reportResults()

	/**
	 * Say whether the migrator completed the cutover; it sets the flag itself.
	 *
	 * @param IOutput $output Progress channel.
	 *
	 * @return void
	 */
	private function reportCutover(IOutput $output): void {
		if ($this->appConfig->getValueString(AppIdentity::APP_ID, 'storage_migrated', 'false') === 'true') {
			$output->info('Integriq: storage_migrated set to true — the cutover is complete.');
			return;
		}

		$output->warning(
			'Integriq: storage_migrated NOT set — at least one entity reported skips or errors.'
			. ' Use `occ integriq:migrate-storage` to retry per-entity.'
		);

	}//end reportCutover()
}//end class

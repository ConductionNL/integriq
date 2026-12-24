<?php

/**
 * Integriq PublicationRegimeReadAcross.
 *
 * Copies the retired category, body-identifier and delivery-package rows of
 * the app that used to hold them into integriq's own tables, once per row
 * (change publication-regime-mappings-from-decidiq).
 *
 * @category Service
 * @package  OCA\Integriq\Service\Publication
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Publication;

use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Service\SystemWrite;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The read-across, keyed on the source row's uuid.
 *
 * Every integriq row it writes carries the source uuid in `migratedFrom`.
 * A source row whose uuid is already there is skipped, whatever the
 * integriq row now says, so a second run writes nothing and an edit an
 * administrator made is never overwritten. A source table that cannot be
 * read (the sibling app is not installed) counts as empty. A row integriq
 * refuses to save, such as a second active identifier for one body, is
 * counted as failed and logged, and the rest still runs.
 *
 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-decidiqs-retired-rows-are-read-across-once-req-woom-007
 */
class PublicationRegimeReadAcross {

	/**
	 * The register the retired rows live in.
	 */
	public const SOURCE_REGISTER = 'decidiq';

	/**
	 * Each retired source schema and the integriq schema it is read into.
	 */
	public const PLAN = [
		'woo-categorie-mapping' => PublicationBindingTable::SCHEMA_CATEGORY,
		'woo-bestuursorgaan' => PublicationBindingTable::SCHEMA_IDENTIFIER,
		'regeling-export-package' => DeliveryPackageBuild::SCHEMA,
	];

	/**
	 * The retired package states and the package state each one becomes.
	 */
	private const PACKAGE_STATES = [
		'building' => 'draft',
		'ready' => 'built',
		'delivering' => 'built',
		'delivered' => 'delivered',
		'failed' => 'refused',
	];

	/**
	 * Constructor.
	 *
	 * @param EngineObjectReader $reader        Reads both sides.
	 * @param ORObjectService    $objectService Writes integriq's rows.
	 * @param LoggerInterface    $logger        Logger.
	 * @param SystemWrite $systemWrite The declared-system-write runner.
	 */
	public function __construct(
		private readonly EngineObjectReader $reader,
		private readonly ORObjectService $objectService,
		private readonly LoggerInterface $logger,
		private readonly SystemWrite $systemWrite = new SystemWrite(),
	) {

	}//end __construct()

	/**
	 * Read every retired table across.
	 *
	 * @return array{read: int, written: int, present: int, failed: int}
	 *
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-decidiqs-retired-rows-are-read-across-once-req-woom-007
	 */
	public function run(): array {
		$total = ['read' => 0, 'written' => 0, 'present' => 0, 'failed' => 0];
		foreach (self::PLAN as $source => $target) {
			foreach ($this->table(source: $source, target: $target) as $key => $count) {
				$total[$key] += $count;
			}
		}

		return $total;

	}//end run()

	/**
	 * Read one retired table across.
	 *
	 * @param string $source The retired schema slug.
	 * @param string $target The integriq schema slug.
	 *
	 * @return array{read: int, written: int, present: int, failed: int}
	 */
	private function table(string $source, string $target): array {
		$count = ['read' => 0, 'written' => 0, 'present' => 0, 'failed' => 0];
		try {
			$rows = $this->reader->rows(register: self::SOURCE_REGISTER, schema: $source);
		} catch (Throwable $failure) {
			$this->logger->info('[integriq] read-across: ' . self::SOURCE_REGISTER . '/' . $source . ' not readable: ' . $failure->getMessage());
			return $count;
		}

		$present = [];
		foreach ($this->reader->rows(register: PublicationBindingTable::REGISTER, schema: $target) as $existing) {
			$present[(string)($existing['migratedFrom'] ?? '')] = true;
		}

		unset($present['']);
		foreach ($rows as $row) {
			$count['read']++;
			$uuid = (string)($row['id'] ?? '');
			if ($uuid === '' || isset($present[$uuid]) === true) {
				$count['present']++;
				continue;
			}

			$key = 'written';
			$data = ($this->translate(source: $source, row: $row) + ['migratedFrom' => $uuid]);
			if ($this->write(target: $target, data: $data) === false) {
				$key = 'failed';
			}

			$count[$key]++;
			$present[$uuid] = true;
		}

		return $count;

	}//end table()

	/**
	 * Save one integriq row as the system.
	 *
	 * @param string              $target The integriq schema slug.
	 * @param array<string,mixed> $data   The row.
	 *
	 * @return bool Whether it was saved.
	 */
	private function write(string $target, array $data): bool {
		try {
			$this->save(target: $target, data: $data);
		} catch (Throwable $failure) {
			$this->logRefused(from: $data['migratedFrom'], target: $target, reason: $failure->getMessage());
			return false;
		}

		return true;

	}//end write()

	/**
	 * Save a read-across as a system write.
	 *
	 * @param string $target The target schema.
	 * @param array $data The object to save.
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) RegisterSave is the shared, pure save-options builder
	 */
	private function save(string $target, array $data): void {
		$this->systemWrite->run(
			what: 'a publication regime read-across',
			operation: fn () => $this->objectService->saveObject(
				object: $data,
				options: RegisterSave::options(register: PublicationBindingTable::REGISTER, schema: $target)
			)
		);
	}//end save()

	/**
	 * Log a read-across the save refused.
	 *
	 * @param string $from The migrated-from reference.
	 * @param string $target The target schema.
	 * @param string $reason The failure message.
	 *
	 * @return void
	 */
	private function logRefused(string $from, string $target, string $reason): void {
		$this->logger->warning('[integriq] read-across of ' . $from . ' into ' . $target . ' refused: ' . $reason);
	}//end logRefused()

	/**
	 * A retired row in integriq's shape.
	 *
	 * @param string              $source The retired schema slug.
	 * @param array<string,mixed> $row    The retired row.
	 *
	 * @return array<string,mixed>
	 */
	private function translate(string $source, array $row): array {
		$active = ($row['active'] ?? true) !== false;
		if ($source === 'woo-categorie-mapping') {
			return [
				'objectSchema' => (string)($row['objectType'] ?? ''),
				'category' => (string)($row['informatiecategorie'] ?? ''),
				'label' => (string)($row['informatiecategorieLabel'] ?? ''),
				'callableBy' => [self::SOURCE_REGISTER],
				'isActive' => $active,
			];
		}

		if ($source === 'woo-bestuursorgaan') {
			return [
				'body' => (string)($row['governanceBody'] ?? ''),
				'identifier' => (string)($row['governingBody'] ?? ''),
				'label' => (string)($row['label'] ?? ''),
				'callableBy' => [self::SOURCE_REGISTER],
				'isActive' => $active,
			];
		}

		return $this->package(row: $row);

	}//end translate()

	/**
	 * A retired delivery package in integriq's shape.
	 *
	 * @param array<string,mixed> $row The retired package.
	 *
	 * @return array<string,mixed>
	 */
	private function package(array $row): array {
		$errors = [];
		$reason = trim((string)($row['validationErrors'] ?? ''));
		if ($reason !== '') {
			$errors[] = ['code' => 'read-across', 'version' => '', 'message' => $reason];
		}

		return [
			'document' => (string)($row['regulation'] ?? ''),
			'versions' => array_values(array_map('strval', (array)($row['versies'] ?? []))),
			'status' => self::PACKAGE_STATES[(string)($row['status'] ?? '')] ?? 'draft',
			'validationErrors' => $errors,
			'sourceSlug' => (string)($row['sourceSlug'] ?? ''),
			'remoteReference' => (string)($row['remoteReference'] ?? ''),
		];

	}//end package()
}//end class

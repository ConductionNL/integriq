<?php

/**
 * Integriq MaterializeCatalogItems Repair Step
 *
 * Upserts one `catalog_item` OpenRegister object per entry returned by
 * {@see CatalogRegistryServiceInterface::collect()},
 * keyed by a stable `kind:slug` identifier so re-runs update in place
 * rather than duplicating (REQ-003 idempotency).
 *
 * Runs after `InitializeRegister` (both `<post-migration>` in
 * appinfo/info.xml) so the `catalog_item` schema already exists and, for
 * mock-seeded entries, the underlying seeded Source objects are already
 * materialised — resolveStatus() reads them live.
 *
 * @category Repair
 * @package  OCA\Integriq\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V. <info@conduction.nl>
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/connector-catalog/spec.md#scenario-materialization-is-idempotent
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Repair;

use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Service\SystemWrite;
use OCA\Integriq\Service\CatalogRegistryServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Materialises catalog_item objects from CatalogRegistryService::collect().
 *
 * @spec openspec/specs/connector-catalog/spec.md#scenario-materialization-is-idempotent
 */
class MaterializeCatalogItems implements IRepairStep {
	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Server DI container — resolves
	 *                                      CatalogRegistryService lazily so
	 *                                      the class_exists guard can
	 *                                      short-circuit when OpenRegister
	 *                                      isn't loaded yet.
	 * @param LoggerInterface $logger For non-fatal errors that
	 *                                shouldn't trip the IRepairStep
	 *                                contract.
	 * @param SystemWrite $systemWrite The declared-system-write runner.
	 */
	public function __construct(
		private ContainerInterface $container,
		private LoggerInterface $logger,
		private readonly SystemWrite $systemWrite = new SystemWrite(),
	) {
	}//end __construct()

	/**
	 * Human-readable name surfaced by `occ` during install / upgrade.
	 *
	 * @return string
	 *
	 * @spec exclude Repair-step display name for occ output — framework metadata, no domain behavior.
	 */
	public function getName(): string {
		return 'Materialize Integriq catalog_item objects (connector-catalog-ui)';
	}//end getName()

	/**
	 * Upsert one catalog_item object per CatalogRegistryService::collect() entry.
	 *
	 * @param IOutput $output Repair output channel.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/connector-catalog/spec.md#scenario-materialization-is-idempotent
	 */
	public function run(IOutput $output): void {
		if (class_exists('\\OCA\\OpenRegister\\Service\\Integration\\IntegrationRegistry') === false) {
			$output->info('Integriq: OpenRegister IntegrationRegistry not available, skipping catalog materialization');
			return;
		}

		$services = $this->resolveServices(output: $output);
		if ($services === null) {
			return;
		}

		[$registryService, $orObjectService] = $services;

		$entries = $this->collectEntries(registryService: $registryService, output: $output);
		if ($entries === null) {
			return;
		}

		// OpenRegister RBAC denies object writes to an Anonymous principal — which
		// is exactly the principal `occ maintenance:repair` / `occ upgrade` (and a
		// fresh `occ app:enable`) run as, since no user session exists at repair
		// time. Left unwrapped, every catalog_item upsert is rejected as
		// "User 'Anonymous' does not have permission to 'create' objects in schema
		// 'Catalog Item'" (the schema is created default-secure with RBAC on), so
		// the catalog materialises 0 of N on EVERY install/upgrade.
		//
		// Run the whole materialisation as a scoped system operation — the same
		// escape hatch OpenRegister's own ConfigurationService::importFromApp uses
		// for its seed writes — so the read-back (for idempotent update-in-place)
		// and the upserts are authorised as the CLI system principal. Guarded by
		// class_exists so the app degrades gracefully if a future OR drops it
		// (the IntegrationRegistry guard above already requires a compatible OR).
		$materialise = fn (): int => $this->materialiseEntries(
			entries: $entries,
			registryService: $registryService,
			orObjectService: $orObjectService,
			output: $output
		);

		// 🔴 NO FALLBACK. See SystemWrite: the else branch here ran the same
		// upsert as the acting user and reported the same count.
		$upserted = $this->systemWrite->run(what: 'materialising catalog items', operation: $materialise);

		$output->info('Integriq: materialized ' . $upserted . ' of ' . count($entries) . ' catalog_item entries.');

	}//end run()

	/**
	 * Resolve the registry and object services, or null (after reporting) when either is missing.
	 *
	 * @param IOutput $output The repair output.
	 *
	 * @return array{0: mixed, 1: mixed}|null The two services.
	 */
	private function resolveServices(IOutput $output): ?array {
		try {
			return [
				$this->container->get(CatalogRegistryServiceInterface::class),
				$this->container->get(OrObjectService::class),
			];
		} catch (\Throwable $e) {
			$output->warning('Integriq: could not resolve catalog services: ' . $e->getMessage());
			$this->logger->error(
				'Integriq: MaterializeCatalogItems service resolution failed',
				['exception' => $e->getMessage()]
			);
			return null;
		}
	}//end resolveServices()

	/**
	 * Collect the catalog entries, or null (after reporting) when collecting fails.
	 *
	 * @param mixed   $registryService The catalog registry service.
	 * @param IOutput $output          The repair output.
	 *
	 * @return array|null The entries.
	 */
	private function collectEntries(mixed $registryService, IOutput $output): ?array {
		try {
			return $registryService->collect();
		} catch (\Throwable $e) {
			$output->warning('Integriq: CatalogRegistryService::collect() failed: ' . $e->getMessage());
			$this->logger->error(
				'Integriq: catalog collect() failed',
				['exception' => $e->getMessage()]
			);
			return null;
		}
	}//end collectEntries()

	/**
	 * Upsert every collected entry as a catalog_item and drop the stale cards.
	 *
	 * @param array $entries The collected entries.
	 * @param mixed $registryService The catalog registry service.
	 * @param mixed $orObjectService The OpenRegister object service.
	 * @param IOutput $output The repair output.
	 *
	 * @return int The number of upserted entries.
	 */
	private function materialiseEntries(array $entries, mixed $registryService, mixed $orObjectService, IOutput $output): int {
		$existingBySlug = $this->indexExistingBySlug(orObjectService: $orObjectService);

		$upserted = 0;
		foreach ($entries as $entry) {
			$slug = (string)($entry['slug'] ?? '');
			if ($slug === '') {
				continue;
			}

			$status = $registryService->resolveStatus(entry: $entry);

			$payload = $this->payloadFor(entry: $entry, slug: $slug, status: $status);

			$upserted += $this->upsertOne(
				payload: $payload,
				target: ['service' => $orObjectService, 'uuid' => ($existingBySlug[$slug] ?? null), 'output' => $output]
			);
		}//end foreach

		$this->removeStaleCards(
			orObjectService: $orObjectService,
			existingBySlug: $existingBySlug,
			entries: $entries
		);

		return $upserted;
	}//end materialiseEntries()

	/**
	 * Save one catalog_item payload; a failure is reported and counts as zero.
	 *
	 * @param array $payload The catalog_item payload.
	 * @param array $target  The OpenRegister object `service`, the existing `uuid` to update in place (or null)
	 *                       and the repair `output`.
	 *
	 * @return int One when saved, zero when it failed.
	 */
	private function upsertOne(array $payload, array $target): int {
		try {
			$target['service']->saveObject(
				object: $payload,
				options: RegisterSave::options(register: 'integriq', schema: 'catalog_item', uuid: $target['uuid'])
			);
			return 1;
		} catch (\Throwable $e) {
			$this->upsertFailed(output: $target['output'], failure: ['slug' => (string)($payload['slug'] ?? ''), 'message' => $e->getMessage()]);
			return 0;
		}
	}//end upsertOne()

	/**
	 * Report a catalog_item that could not be saved, on the repair output and in the log.
	 *
	 * @param IOutput                                $output  The repair output.
	 * @param array{slug: string, message: string} $failure The item's slug and why it failed.
	 *
	 * @return void
	 */
	private function upsertFailed(IOutput $output, array $failure): void {
		$output->warning('Integriq: failed to upsert catalog_item "' . $failure['slug'] . '": ' . $failure['message']);
		$this->logger->error(
			'Integriq: catalog_item upsert failed',
			['slug' => $failure['slug'], 'exception' => $failure['message']]
		);
	}//end upsertFailed()

	/**
	 * The catalog_item payload for one collected entry.
	 *
	 * @param array<string,mixed> $entry  A collect() entry.
	 * @param string              $slug   Its slug.
	 * @param string              $status Its resolved status.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/specs/connector-catalog/spec.md#requirement-the-store-counts-only-real-connectors-once-each-req-ccx-004
	 */
	private function payloadFor(array $entry, string $slug, string $status): array {
		$payload = [
			'slug' => $slug,
			'name' => (string)($entry['name'] ?? $slug),
			'description' => (string)($entry['description'] ?? ''),
			'category' => (string)($entry['category'] ?? ''),
			'kind' => (string)($entry['kind'] ?? 'adapter'),
			'mechanism' => (string)($entry['mechanism'] ?? 'always-available'),
			'flagKey' => (string)($entry['flagKey'] ?? ''),
			'sourceTemplateSlug' => (string)($entry['sourceTemplateSlug'] ?? ''),
			'status' => $status,
			'standards' => (array)($entry['standards'] ?? []),
			'icon' => (string)($entry['icon'] ?? ''),
			'tier' => (string)($entry['tier'] ?? 'adapter'),
		];
		// Where a template was checked, and the directory snapshot a
		// generated one came from (connectors-catalogue-expansion).
		// The extension app that contributed a template (platform-connector-extension-kit).
		foreach (['verifiedAgainst', 'snapshotDate', 'providedBy'] as $key) {
			if (empty($entry[$key]) === false) {
				$payload[$key] = (string)$entry[$key];
			}
		}

		return $payload;
	}//end payloadFor()

	/**
	 * Remove the cards the registry no longer lists: environment
	 * placeholders and duplicates an earlier version materialised, so an
	 * upgraded install counts what a fresh one counts (REQ-CCX-004).
	 *
	 * @param OrObjectService $orObjectService The OR object service.
	 * @param array<string,string> $existingBySlug The stored cards, slug => uuid.
	 * @param array<int,array<string,mixed>> $entries The collected entries.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/connector-catalog/spec.md#requirement-the-store-counts-only-real-connectors-once-each-req-ccx-004
	 */
	private function removeStaleCards(OrObjectService $orObjectService, array $existingBySlug, array $entries): void {
		$listed = array_flip(array_map(static fn (array $entry): string => (string)($entry['slug'] ?? ''), $entries));
		foreach ($existingBySlug as $slug => $uuid) {
			if (isset($listed[$slug]) === true) {
				continue;
			}

			try {
				$orObjectService->deleteObject(new ObjectDeletion(uuid: $uuid));
			} catch (\Throwable $e) {
				$this->logger->warning('Integriq: could not remove stale catalog_item', ['slug' => $slug, 'exception' => $e->getMessage()]);
			}
		}

	}//end removeStaleCards()

	/**
	 * Build a slug => uuid index of every existing catalog_item object, so
	 * upserts update in place instead of duplicating (idempotency).
	 *
	 * @param OrObjectService $orObjectService The OR object service.
	 *
	 * @return array<string,string>
	 */
	private function indexExistingBySlug(OrObjectService $orObjectService): array {
		$result = $orObjectService->findAll(
			config: ['filters' => ['register' => 'integriq', 'schema' => 'catalog_item']]
		);
		$items = ($result['results'] ?? $result);

		$index = [];
		foreach ($items as $item) {
			if ($item instanceof ObjectEntity === false) {
				continue;
			}

			$data = $item->getObject();
			$slug = (string)($data['slug'] ?? '');
			if ($slug !== '') {
				$index[$slug] = $item->getUuid();
			}
		}

		return $index;
	}//end indexExistingBySlug()
}//end class

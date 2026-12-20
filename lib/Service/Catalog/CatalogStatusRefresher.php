<?php

/**
 * CatalogStatusRefresher: keeps a catalog card's stored status in step with what it gates on.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Catalog
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Catalog;

use OCA\Integriq\Service\CatalogRegistryServiceInterface;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Service\SystemWrite;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use Psr\Log\LoggerInterface;

/**
 * Writes a catalog_item's resolved status back when it has changed.
 *
 * The store's cards show the stored `status`. Only the materialise repair step
 * wrote it, so a Source switched on, a flag enabled from the card, or a live
 * re-check in the detail dialog left the card on its old badge until the next
 * upgrade (#1187: the card read "dormant" while the dialog read "available").
 *
 * @spec openspec/specs/connector-catalog/spec.md#scenario-status-badge-reflects-a-mock-seeded-available-item
 */
class CatalogStatusRefresher {

	/**
	 * Constructor.
	 *
	 * @param CatalogRegistryServiceInterface $registryService Resolves an item's live status.
	 * @param ObjectService                   $objectService   OpenRegister's object service.
	 * @param LoggerInterface                 $logger          Logger for write failures.
	 * @param SystemWrite $systemWrite The declared-system-write runner.
	 */
	public function __construct(
		private readonly CatalogRegistryServiceInterface $registryService,
		private readonly ObjectService $objectService,
		private readonly LoggerInterface $logger,
		private readonly SystemWrite $systemWrite = new SystemWrite(),
	) {

	}//end __construct()

	/**
	 * Refresh every catalog card whose template is the Source with this slug.
	 *
	 * @param string $sourceSlug The Source's slug.
	 *
	 * @return int How many cards changed.
	 *
	 * @spec openspec/specs/connector-catalog/spec.md#scenario-status-badge-reflects-a-mock-seeded-available-item
	 */
	public function refreshForSource(string $sourceSlug): int {
		if ($sourceSlug === '') {
			return 0;
		}

		$changed = 0;
		foreach ($this->itemsForSource(sourceSlug: $sourceSlug) as $item) {
			if ($this->refresh(item: $item) !== null) {
				$changed++;
			}
		}

		return $changed;
	}//end refreshForSource()

	/**
	 * Write one card's resolved status back when it differs from the stored one.
	 *
	 * Never throws: a failed write leaves the old badge, it must not fail the
	 * Source save or the catalog action that asked for it.
	 *
	 * @param ObjectEntity $item The catalog_item object.
	 *
	 * @return string|null The new status when it was written, null when nothing changed.
	 *
	 * @spec openspec/specs/connector-catalog/spec.md#scenario-status-badge-reflects-a-mock-seeded-available-item
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) RegisterSave::options() is the shared, pure save-options builder.
	 */
	public function refresh(ObjectEntity $item): ?string {
		$data = $item->getObject();

		try {
			$status = $this->registryService->resolveStatus(entry: self::entryOf(data: $data));
			if ($status === ($data['status'] ?? null)) {
				return null;
			}

			$data['status'] = $status;
			($this->systemWrite ?? new SystemWrite())->run(
				what: 'refreshing a catalog card status',
				operation: fn () => $this->objectService->saveObject(
					object: $data,
					options: RegisterSave::options(register: 'integriq', schema: 'catalog_item', uuid: $item->getUuid())
				)
			);
		} catch (\Throwable $e) {
			$this->logger->warning(
				'Integriq: could not refresh the catalog card status',
				['slug' => ($data['slug'] ?? ''), 'exception' => $e->getMessage()]
			);
			return null;
		}

		return $status;
	}//end refresh()

	/**
	 * The catalog cards whose template is the Source with this slug.
	 *
	 * @param string $sourceSlug The Source's slug.
	 *
	 * @return list<ObjectEntity>
	 */
	private function itemsForSource(string $sourceSlug): array {
		try {
			// Unscoped: the cards are refreshed for whoever saved the Source.
			$result = $this->objectService->findAll(
				config: ['filters' => ['register' => 'integriq', 'schema' => 'catalog_item', 'sourceTemplateSlug' => $sourceSlug]],
				_rbac: false,
				_multitenancy: false
			);
		} catch (\Throwable $e) {
			$this->logger->warning(
				'Integriq: could not read the catalog cards of a source',
				['sourceSlug' => $sourceSlug, 'exception' => $e->getMessage()]
			);
			return [];
		}

		$items = ($result['results'] ?? $result);
		if (is_array($items) === false) {
			return [];
		}

		return array_values(
			array_filter(
				$items,
				static fn ($item): bool => $item instanceof ObjectEntity
					&& (($item->getObject()['sourceTemplateSlug'] ?? '') === $sourceSlug)
			)
		);
	}//end itemsForSource()

	/**
	 * The registry entry shape resolveStatus() reads, from a stored card.
	 *
	 * @param array<string,mixed> $data The stored catalog_item data.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/specs/connector-catalog/spec.md#scenario-status-badge-reflects-a-mock-seeded-available-item
	 */
	public static function entryOf(array $data): array {
		return [
			'slug' => ($data['slug'] ?? ''),
			'mechanism' => ($data['mechanism'] ?? 'always-available'),
			'flagKey' => ($data['flagKey'] ?? ''),
			'sourceTemplateSlug' => ($data['sourceTemplateSlug'] ?? ''),
		];
	}//end entryOf()
}//end class

<?php

/**
 * Integriq DeadLetterReads.
 *
 * The read side of the dead-letter surface: the filtered listing and the
 * detail of one dead-lettered synchronization item (`sync_item_dead_letter`).
 *
 * @category Controller
 * @package  OCA\Integriq\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;

/**
 * Lists and shows dead-lettered sync items for the admin controller.
 *
 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
 */
final class DeadLetterReads {
	/**
	 * Synchronization names resolved so far in this request.
	 *
	 * @var array<string,string>
	 */
	private array $synchronizationNames = [];

	/**
	 * Constructor.
	 *
	 * @param OrObjectService $orObjectService The OR object service.
	 * @param IRequest        $request         The request the filters are read from.
	 * @param IL10N           $l               The localization service.
	 */
	public function __construct(
		private readonly OrObjectService $orObjectService,
		private readonly IRequest $request,
		private readonly IL10N $l,
	) {
	}//end __construct()

	/**
	 * List `sync_item_dead_letter` entries with filters and pagination
	 * (REQ-DLR-007). Default status filter is `failed`.
	 *
	 * @return JSONResponse The filtered listing.
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
	 */
	public function list(): JSONResponse {
		$statuses = $this->requestedStatuses();
		$matches = $this->orObjectService->findAll(config: $this->listConfig(statuses: $statuses));
		$rows = $this->rowsOf(entries: ($matches['results'] ?? $matches), statuses: $statuses);

		$total = count($rows);
		if (isset($matches['total']) === true) {
			$total = (int)$matches['total'];
		}

		return new JSONResponse(['results' => $rows, 'total' => max($total, count($rows))]);
	}//end list()

	/**
	 * The statuses the caller asked for; failed when none.
	 *
	 * @return array<int,string> The statuses.
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
	 */
	private function requestedStatuses(): array {
		$statusParam = (string)$this->request->getParam('status', '');
		if ($statusParam === '') {
			return ['failed'];
		}

		return array_values(array_filter(array_map('trim', explode(',', $statusParam))));
	}//end requestedStatuses()

	/**
	 * The findAll configuration of the listing.
	 *
	 * @param array<int,string> $statuses The statuses to list.
	 *
	 * @return array<string,mixed> The configuration.
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
	 */
	private function listConfig(array $statuses): array {
		return [
			'filters' => $this->listFilters(statuses: $statuses),
			'limit' => (int)$this->request->getParam('limit', 50),
			'offset' => (int)$this->request->getParam('offset', 0),
		];
	}//end listConfig()

	/**
	 * The register filters of the listing.
	 *
	 * @param array<int,string> $statuses The statuses to list.
	 *
	 * @return array<string,mixed> The filters.
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
	 */
	private function listFilters(array $statuses): array {
		$filters = [
			'register' => 'integriq',
			'schema' => 'sync_item_dead_letter',
			'status' => $statuses,
		];

		$synchronizationId = $this->request->getParam('synchronizationId');
		if ($synchronizationId !== null && $synchronizationId !== '') {
			$filters['synchronization'] = (string)$synchronizationId;
		}

		return $filters;
	}//end listFilters()

	/**
	 * The rows of the entries that match the statuses and the time window.
	 *
	 * @param iterable          $entries  The dead-letter entities.
	 * @param array<int,string> $statuses The statuses to keep.
	 *
	 * @return array<int,array<string,mixed>> The listing rows.
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
	 */
	private function rowsOf(iterable $entries, array $statuses): array {
		$rows = [];
		foreach ($entries as $entry) {
			$data = $this->rowOf(entry: $entry);
			if ($this->isListed(data: $data, statuses: $statuses) === true) {
				$rows[] = $data;
			}
		}

		return $rows;
	}//end rowsOf()

	/**
	 * One listing row: the entry's data with its created time, error preview and synchronization name.
	 *
	 * @param object $entry The dead-letter entity.
	 *
	 * @return array<string,mixed> The row.
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
	 */
	private function rowOf(object $entry): array {
		$data = $entry->getObject();
		if (($data['created'] ?? null) === null) {
			$data['created'] = $entry->getCreated()?->format('c');
		}

		$data['errorPreview'] = $this->truncate(value: (string)($data['error'] ?? ''), length: 200);
		$data['synchronizationName'] = $this->synchronizationName(id: (string)($data['synchronization'] ?? ''));

		return $data;
	}//end rowOf()

	/**
	 * Whether a row has a wanted status and falls in the requested time window.
	 *
	 * @param array<string,mixed> $data     The row.
	 * @param array<int,string>   $statuses The statuses to keep.
	 *
	 * @return boolean
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
	 */
	private function isListed(array $data, array $statuses): bool {
		if (in_array(($data['status'] ?? ''), $statuses, true) === false) {
			return false;
		}

		return $this->withinWindow(
			created: ($data['created'] ?? null),
			from: $this->request->getParam('from'),
			to: $this->request->getParam('to')
		);
	}//end isListed()

	/**
	 * The display name of a synchronization, looked up once per request.
	 *
	 * @param string $id The synchronization uuid.
	 *
	 * @return string The name, or an empty string when it cannot be read.
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
	 */
	private function synchronizationName(string $id): string {
		if ($id === '') {
			return '';
		}

		if (isset($this->synchronizationNames[$id]) === false) {
			$this->synchronizationNames[$id] = $this->readSynchronizationName(id: $id);
		}

		return $this->synchronizationNames[$id];
	}//end synchronizationName()

	/**
	 * Read one synchronization's name from the register.
	 *
	 * @param string $id The synchronization uuid.
	 *
	 * @return string The name, or an empty string when it cannot be read.
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
	 */
	private function readSynchronizationName(string $id): string {
		try {
			$found = $this->orObjectService->find(
				id: $id,
				options: new ObjectFindOptions(register: 'integriq', schema: 'synchronization'),
				_rbac: false
			);
		} catch (\Throwable $exception) {
			return '';
		}

		return (string)(($found?->getObject() ?? [])['name'] ?? '');
	}//end readSynchronizationName()

	/**
	 * Whether a `created` timestamp falls within an optional [from, to] window.
	 *
	 * @param string|null $created The entry's created timestamp.
	 * @param string|null $from Lower bound (ISO 8601), or null.
	 * @param string|null $to Upper bound (ISO 8601), or null.
	 *
	 * @return boolean
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
	 */
	private function withinWindow(?string $created, ?string $from, ?string $to): bool {
		return (new TimeWindow(from: $from, to: $to))->contains(timestamp: $created);
	}//end withinWindow()

	/**
	 * Truncate a string to a preview length.
	 *
	 * @param string $value The value to truncate.
	 * @param integer $length Maximum length.
	 *
	 * @return string The truncated value.
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
	 */
	private function truncate(string $value, int $length): string {
		if (strlen($value) <= $length) {
			return $value;
		}

		return (substr($value, 0, $length) . '…');
	}//end truncate()

	/**
	 * Show full detail for one dead-lettered sync item, including the
	 * resolved synchronization context (REQ-DLR-008).
	 *
	 * @param string $id The dead-letter entry UUID.
	 *
	 * @return JSONResponse The entry detail, or 404 when it does not exist.
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-inspection-req-dlr-008
	 */
	public function detail(string $id): JSONResponse {
		try {
			$entry = $this->findIntegriqObject(id: $id, schema: 'sync_item_dead_letter');
		} catch (DoesNotExistException $e) {
			return new JSONResponse(['error' => $this->l->t('Entry not found')], 404);
		}

		$data = $entry->getObject();

		$context = $this->synchronizationContext(synchronizationId: ($data['synchronization'] ?? null));

		return new JSONResponse(['entry' => $data, 'synchronization' => $context]);
	}//end detail()

	/**
	 * The name, source and target of the synchronization a dead-letter entry belongs to.
	 *
	 * @param mixed $synchronizationId The entry's synchronization UUID, if any.
	 *
	 * @return array{name: mixed, sourceId: mixed, targetId: mixed}|null The context, or null when there is none.
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-inspection-req-dlr-008
	 */
	private function synchronizationContext(mixed $synchronizationId): ?array {
		if ($synchronizationId === null || $synchronizationId === '') {
			return null;
		}

		try {
			$syncData = $this->findIntegriqObject(id: (string)$synchronizationId, schema: 'synchronization')->getObject();
		} catch (DoesNotExistException $e) {
			return null;
		}

		return [
			'name' => ($syncData['name'] ?? null),
			'sourceId' => ($syncData['sourceId'] ?? null),
			'targetId' => ($syncData['targetId'] ?? null),
		];
	}//end synchronizationContext()
	/**
	 * One object of an integriq schema, read without RBAC as the dead-letter endpoints do.
	 *
	 * @param string $id     The object UUID.
	 * @param string $schema The schema slug in the integriq register.
	 *
	 * @return mixed The object entity.
	 *
	 * @throws DoesNotExistException When the object does not exist.
	 */
	private function findIntegriqObject(string $id, string $schema): mixed {
		return $this->orObjectService->find(
			id: $id,
			options: new ObjectFindOptions(register: 'integriq', schema: $schema),
			_rbac: false
		);
	}//end findIntegriqObject()
}//end class

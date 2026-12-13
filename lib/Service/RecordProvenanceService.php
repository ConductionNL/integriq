<?php

/**
 * Integriq RecordProvenanceService: where an OpenRegister record came from,
 * as integriq's synchronizations know it.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://github.com/ConductionNL/integriq
 *
 * @spec openspec/specs/synced-from-tab/spec.md#requirement-a-record-says-where-it-was-synchronized-from
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUserSession;

/**
 * Reads the synchronization contract whose target is the record, and the log of that contract.
 *
 * @spec openspec/specs/synced-from-tab/spec.md#requirement-a-record-says-where-it-was-synchronized-from
 */
class RecordProvenanceService implements RecordProvenanceServiceInterface {

	/**
	 * The register integriq keeps its synchronizations in.
	 */
	private const REGISTER = 'integriq';

	/**
	 * How many log entries the answer carries.
	 */
	private const RECENT = 5;

	/**
	 * Constructor.
	 *
	 * @param OrObjectService    $objectService Reads contracts, synchronizations and sources.
	 * @param IL10N              $l10n          Translates the labels.
	 * @param IUserSession|null  $userSession   Who asks; without one, the caller is not an admin.
	 * @param IGroupManager|null $groupManager  Whether the caller is an admin.
	 */
	public function __construct(
		private readonly OrObjectService $objectService,
		private readonly IL10N $l10n,
		private readonly ?IUserSession $userSession = null,
		private readonly ?IGroupManager $groupManager = null,
	) {
	}//end __construct()

	/**
	 * Where one record came from.
	 *
	 * @param string $recordId The OpenRegister object uuid.
	 *
	 * @return array<string, mixed> `synced: false` for a record no synchronization wrote, else the provenance.
	 *
	 * @spec openspec/specs/synced-from-tab/spec.md#requirement-a-record-says-where-it-was-synchronized-from
	 */
	public function provenance(string $recordId): array {
		$contract = ($this->read(schema: 'synchronization_contract', filters: ['targetId' => $recordId], limit: 1)[0] ?? null);
		if ($contract === null) {
			return ['synced' => false, 'none' => true];
		}

		$data = ($contract->getObject() ?? []);
		$synchronization = $this->one(schema: 'synchronization', id: (string)($data['synchronization'] ?? ($data['synchronizationId'] ?? '')));
		$syncData = ($synchronization?->getObject() ?? []);
		$source = $this->one(schema: 'source', id: (string)($syncData['sourceId'] ?? ''));
		$sourceData = ($source?->getObject() ?? []);

		$sourceName = (string)($sourceData['name'] ?? $this->l10n->t('Unknown source'));
		$logs = $this->read(
			schema: 'synchronization_contract_log',
			// The engine links a log to its contract by synchronizationContractId, holding the contract's serialised id (its uuid).
			filters: ['synchronizationContractId' => (string)$contract->getUuid()],
			limit: 100
		);

		// A log message can carry upstream error text (URLs, response fragments): admins only (#2847).
		$withMessage = $this->callerIsAdmin();
		$recent = [];
		foreach (array_slice($logs, 0, self::RECENT) as $log) {
			$entry = ($log->getObject() ?? []);
			$line = [
				'id' => $log->getUuid(),
				'created' => ($entry['created'] ?? null),
				'result' => ($entry['targetResult'] ?? null),
			];
			if ($withMessage === true) {
				$line['message'] = ($entry['message'] ?? null);
			}

			$recent[] = $line;
		}

		return [
			'synced' => true,
			'none' => false,
			'source' => $this->l10n->t('%s, via Integriq', [$sourceName]),
			'sourceName' => $sourceName,
			'sourceRecord' => ($data['originId'] ?? null),
			'lastSynced' => ($data['targetLastSynced'] ?? ($data['sourceLastSynced'] ?? null)),
			'synchronization' => [
				'id' => $synchronization?->getUuid(),
				'name' => ($syncData['name'] ?? null),
			],
			'owner' => $this->l10n->t('The source. Fields that come from the source cannot be changed here.'),
			'recent' => $recent,
			'logTotal' => count($logs),
			'logSummary' => $this->l10n->t('%1$d of %2$d · full log in Integriq', [count($recent), count($logs)]),
		];
	}//end provenance()

	/**
	 * Whether the signed-in caller is an admin. No session or group manager: not an admin.
	 *
	 * @return bool
	 */
	private function callerIsAdmin(): bool {
		$user = $this->userSession?->getUser();
		if ($user === null || $this->groupManager === null) {
			return false;
		}

		return $this->groupManager->isAdmin($user->getUID());
	}//end callerIsAdmin()

	/**
	 * One object of a schema by uuid.
	 *
	 * @param string $schema The schema slug.
	 * @param string $id     The uuid.
	 *
	 * @return ObjectEntity|null The object.
	 */
	private function one(string $schema, string $id): ?ObjectEntity {
		if ($id === '') {
			return null;
		}

		try {
			return $this->objectService->find(id: $id, options: new ObjectFindOptions(register: self::REGISTER, schema: $schema), _rbac: false);
		} catch (\Throwable) {
			return null;
		}
	}//end one()

	/**
	 * Objects of a schema matching filters, newest first.
	 *
	 * @param string               $schema  The schema slug.
	 * @param array<string, mixed> $filters Field filters.
	 * @param integer              $limit   The most rows.
	 *
	 * @return ObjectEntity[] The objects.
	 */
	private function read(string $schema, array $filters, int $limit): array {
		$result = $this->objectService->findAll(
			config: [
				'filters' => array_merge(['register' => self::REGISTER, 'schema' => $schema], $filters),
				'limit' => $limit,
				'sort' => ['created' => 'DESC'],
			],
			_rbac: false
		);

		return array_values(array_filter(($result['results'] ?? $result), static fn ($item): bool => $item instanceof ObjectEntity));
	}//end read()
}//end class

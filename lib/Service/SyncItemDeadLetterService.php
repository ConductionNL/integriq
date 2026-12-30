<?php

/**
 * Integriq Sync Item Dead Letter Service.
 *
 * Capture, replay and discard machinery for per-object synchronization
 * failures ("sync_item_dead_letter"). Mirrors EventService's
 * recordFailure()/replayMessage()/discardMessage() shape (see local ADR-013)
 * adapted for manual-only replay — there is no automatic retry sweep for
 * sync-item failures (synchronization-engine spec REQ-008).
 *
 * @category Service
 * @package  OCA\Integriq\Service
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
 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-audited-manual-replay-of-a-dead-lettered-sync-item-req-dlr-009
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use DateTime;
use OCA\Integriq\Exception\InvalidMessageStateException;
use OCA\Integriq\Service\Exchange\ExchangeRejectionService;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Capture/replay/discard machinery for dead-lettered synchronization items.
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-per-item-isolation-and-dead-letter-capture-during-extern-to-intern-sync-req-008
 */
class SyncItemDeadLetterService implements SyncItemDeadLetterServiceInterface {
	private const PHASE_ITEM_PROCESSING = 'item-processing';

	/**
	 * Most attempts kept on one dead letter.
	 */
	private const MAX_ATTEMPTS = 50;

	/**
	 * Constructor.
	 *
	 * @param ORObjectService $objectService The OR ObjectService for data access.
	 * @param ContainerInterface $containerInterface The PSR-11 container (lazy SynchronizationService
	 *                                               resolution — see SynchronizationService's
	 *                                               `$syncItemDeadLetterService` property docblock for
	 *                                               the constructor-cycle rationale).
	 * @param LoggerInterface $logger PSR logger.
	 */
	public function __construct(
		private readonly ORObjectService $objectService,
		private readonly ContainerInterface $containerInterface,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Resolve SynchronizationService lazily from the container. Resolved
	 * lazily (not constructor-injected) because SynchronizationService
	 * itself lazily resolves THIS class for failure capture — a direct
	 * two-way constructor dependency would be circular.
	 *
	 * @return SynchronizationService|null
	 */
	private function getSynchronizationService(): ?SynchronizationService {
		try {
			$service = $this->containerInterface->get(SynchronizationService::class);
		} catch (\Throwable $e) {
			return null;
		}

		if ($service instanceof SynchronizationService) {
			return $service;
		}

		return null;
	}//end getSynchronizationService()

	/**
	 * Append a single attempt entry to the audit trail.
	 *
	 * @param array $attempts The existing attempts array.
	 * @param string $at ISO 8601 timestamp of the attempt.
	 * @param string|null $error Error message, or null on a successful replay.
	 *
	 * @return array The attempts array with the new entry appended.
	 */
	private function appendAttempt(array $attempts, string $at, ?string $error): array {
		$attempts[] = [
			'at' => $at,
			'error' => $error,
		];

		return $attempts;
	}//end appendAttempt()

	/**
	 * Find the open (`failed`) dead letter of one item of one synchronization.
	 *
	 * @param string      $synchronizationId The synchronization uuid.
	 * @param string|null $originId          The item's origin id; none means no lookup.
	 *
	 * @return ObjectEntity|null The open entry, or null when there is none.
	 */
	private function findOpenEntry(string $synchronizationId, ?string $originId): ?ObjectEntity {
		if ($originId === null || $originId === '' || $synchronizationId === '') {
			return null;
		}

		return $this->firstEntity(matches: $this->queryOpenEntries(synchronizationId: $synchronizationId, originId: $originId));

	}//end findOpenEntry()

	/**
	 * Ask the register for the open entry of one item; a failed lookup answers nothing.
	 *
	 * @param string $synchronizationId The synchronization uuid.
	 * @param string $originId          The item's origin id.
	 *
	 * @return mixed What findAll returned, or null when the lookup failed.
	 */
	private function queryOpenEntries(string $synchronizationId, string $originId): mixed {
		try {
			return $this->objectService->findAll(
				config: $this->openEntryQuery(synchronizationId: $synchronizationId, originId: $originId),
				_rbac: false,
				_multitenancy: false
			);
		} catch (\Throwable $exception) {
			// A failed lookup must not lose the failure: fall back to a new entry.
			$this->logger->warning('SyncItemDeadLetterService: open entry lookup failed.', ['exception' => $exception->getMessage()]);
			return null;
		}

	}//end queryOpenEntries()

	/**
	 * The query for the open dead letter of one item.
	 *
	 * @param string $synchronizationId The synchronization uuid.
	 * @param string $originId          The item's origin id.
	 *
	 * @return array<string,mixed> The findAll configuration.
	 */
	private function openEntryQuery(string $synchronizationId, string $originId): array {
		return [
			'filters' => [
				'register' => 'integriq',
				'schema' => 'sync_item_dead_letter',
				'synchronization' => $synchronizationId,
				'originId' => $originId,
				'phase' => self::PHASE_ITEM_PROCESSING,
				'status' => 'failed',
			],
			'limit' => 1,
		];

	}//end openEntryQuery()

	/**
	 * The first object entity of a findAll answer.
	 *
	 * @param mixed $matches What findAll returned.
	 *
	 * @return ObjectEntity|null The entity, or null when there is none.
	 */
	private function firstEntity(mixed $matches): ?ObjectEntity {
		$rows = [];
		if (is_array($matches) === true) {
			$rows = ($matches['results'] ?? $matches);
		}

		foreach ($rows as $row) {
			if ($row instanceof ObjectEntity) {
				return $row;
			}
		}

		return null;

	}//end firstEntity()

	/**
	 * Keep only the newest attempts so a long-lived entry stays small.
	 *
	 * @param array $attempts The attempts, oldest first.
	 *
	 * @return array The newest MAX_ATTEMPTS attempts.
	 */
	private function boundAttempts(array $attempts): array {
		return array_values(array_slice($attempts, -self::MAX_ATTEMPTS));

	}//end boundAttempts()

	/**
	 * Captures a per-object synchronization failure as a `sync_item_dead_letter`
	 * entry (synchronization-engine spec REQ-008).
	 *
	 * @param array $synchronization The synchronization payload whose pass produced the failure.
	 * @param array $payload The raw source object at the moment of failure.
	 * @param string $error The exception message captured at failure time.
	 * @param string|null $originId Best-effort origin id, when resolvable before the failure.
	 *
	 * @return ObjectEntity The persisted `sync_item_dead_letter` entry.
	 *
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-per-item-isolation-and-dead-letter-capture-during-extern-to-intern-sync-req-008
	 */
	public function recordFailure(
		array $synchronization,
		array $payload,
		string $error,
		?string $originId = null,
	): ObjectEntity {
		$nowIso = (new DateTime())->format('c');
		$synchronizationId = (string)($synchronization['uuid'] ?? $synchronization['id'] ?? '');

		$open = $this->findOpenEntry(synchronizationId: $synchronizationId, originId: $originId);
		if ($open !== null) {
			return $this->saveEntry(
				entry: $this->repeatedFailure(entry: $open->getObject(), payload: $payload, error: $error, nowIso: $nowIso),
				uuid: $open->getUuid()
			);
		}

		return $this->saveEntry(
			entry: $this->firstFailure(synchronizationId: $synchronizationId, originId: $originId, payload: $payload, error: $error),
			uuid: null
		);

	}//end recordFailure()

	/**
	 * The data of a dead letter for an item that has no open one.
	 *
	 * @param string      $synchronizationId The synchronization uuid.
	 * @param string|null $originId          The item's origin id, when known.
	 * @param array       $payload           The raw source object at the moment of failure.
	 * @param string      $error             The error message.
	 *
	 * @return array The entry data.
	 */
	private function firstFailure(string $synchronizationId, ?string $originId, array $payload, string $error): array {
		return [
			'synchronization' => $synchronizationId,
			'originId' => $originId,
			'phase' => self::PHASE_ITEM_PROCESSING,
			'payload' => $payload,
			'error' => $error,
			'status' => 'failed',
			'retryCount' => 0,
			'attempts' => $this->appendAttempt(attempts: [], at: (new DateTime())->format('c'), error: $error),
		];

	}//end firstFailure()

	/**
	 * An open entry's data after the same item failed again.
	 *
	 * @param array  $entry   The open entry's data.
	 * @param array  $payload The raw source object at the moment of failure.
	 * @param string $error   The new error message.
	 * @param string $nowIso  The failure time, ISO 8601.
	 *
	 * @return array The updated data.
	 */
	private function repeatedFailure(array $entry, array $payload, string $error, string $nowIso): array {
		$entry['payload'] = $payload;
		$entry['error'] = $error;
		$entry['retryCount'] = ((int)($entry['retryCount'] ?? 0) + 1);
		$entry['attempts'] = $this->boundAttempts(
			attempts: $this->appendAttempt(attempts: (array)($entry['attempts'] ?? []), at: $nowIso, error: $error)
		);

		return $entry;

	}//end repeatedFailure()

	/**
	 * Persist a dead-letter entry, as a new one or over an existing uuid.
	 *
	 * @param array       $entry The entry data.
	 * @param string|null $uuid  The existing entry's uuid, or null for a new one.
	 *
	 * @return ObjectEntity The saved entry.
	 */
	private function saveEntry(array $entry, ?string $uuid): ObjectEntity {
		return $this->objectService->saveObject(
			object: $entry,
			options: RegisterSave::options(register: 'integriq', schema: 'sync_item_dead_letter', uuid: $uuid),
			// Engine-written record; the schema is admin-only to write through the
			// object API (99-audit-records-lockdown, integriq#2145).
			_rbac: false
		);

	}//end saveEntry()

	/**
	 * Replay a dead-lettered sync item back through
	 * SynchronizationService::replaySynchronizationItem() (dead-letter-replay
	 * spec REQ-DLR-009).
	 *
	 * On success: `status='replayed'`, `replayedBy`/`replayedAt` stamped,
	 * the existing `attempts[]` history preserved. On renewed failure:
	 * `status` stays `failed`, `retryCount` increments, a new `attempts[]`
	 * entry is appended. Unlike event-message replay, this is a synchronous,
	 * immediate re-attempt only — no automatic re-entry into a backoff state.
	 *
	 * @param string $id The dead-letter entry UUID.
	 * @param string $actorUid The acting operator's user id.
	 *
	 * @return ObjectEntity The updated entry.
	 *
	 * @throws \OCP\AppFramework\Db\DoesNotExistException When the entry does not exist.
	 * @throws InvalidMessageStateException When the entry is not in `failed` state.
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-audited-manual-replay-of-a-dead-lettered-sync-item-req-dlr-009
	 */
	public function replayMessage(string $id, string $actorUid): ObjectEntity {
		$entry = $this->objectService->find(id: $id, options: new ObjectFindOptions(register: 'integriq', schema: 'sync_item_dead_letter'), _rbac: false);
		$data = $entry->getObject();
		$this->requireReplayable(data: $data);

		// An exchange rejection has no synchronization to re-run: replaying it
		// resubmits the record as a single-record exchange job
		// (learniq-exchange-jobs-native design D6).
		if (empty($data['exchangeJob']) === false) {
			$resubmitter = $this->containerInterface->get(ExchangeRejectionService::class);
			if ($resubmitter instanceof ExchangeRejectionService) {
				return $resubmitter->resubmit(rejectionId: $entry->getUuid(), actor: $actorUid)['rejection'];
			}
		}

		$nowIso = (new DateTime())->format('c');
		$replayErrorMessage = $this->attemptReplay(data: $data, id: $id);

		// On failure the status remains 'failed' and the attempt is recorded.
		$data = $this->withReplayOutcome(data: $data, actorUid: $actorUid, nowIso: $nowIso, errorMessage: $replayErrorMessage);

		return $this->objectService->saveObject(
			object: $data,
			options: RegisterSave::options(register: 'integriq', schema: 'sync_item_dead_letter', uuid: $entry->getUuid()),
			// Engine-written record; the schema is admin-only to write through the
			// object API (99-audit-records-lockdown, integriq#2145).
			_rbac: false
		);

	}//end replayMessage()

	/**
	 * Apply the outcome of a replay attempt to an entry's data.
	 *
	 * @param array       $data         The entry's object data.
	 * @param string      $actorUid     The user who triggered the replay.
	 * @param string      $nowIso       The attempt time, ISO 8601.
	 * @param string|null $errorMessage The replay error, or null when it succeeded.
	 *
	 * @return array The entry's data after the attempt.
	 */
	private function withReplayOutcome(array $data, string $actorUid, string $nowIso, ?string $errorMessage): array {
		if ($errorMessage === null) {
			$data['status'] = 'replayed';
			$data['replayedBy'] = $actorUid;
			$data['replayedAt'] = $nowIso;
			// The attempts[] history is deliberately preserved on a successful replay.
			return $data;
		}

		$data['retryCount'] = ((int)($data['retryCount'] ?? 0) + 1);
		$data['attempts'] = $this->appendAttempt(attempts: (array)($data['attempts'] ?? []), at: $nowIso, error: $errorMessage);

		return $data;
	}//end withReplayOutcome()

	/**
	 * Refuse to replay a dead-letter entry that is not in the `failed` state.
	 *
	 * @param array $data The entry's object data.
	 *
	 * @return void
	 *
	 * @throws InvalidMessageStateException When the entry is not in `failed` state.
	 */
	private function requireReplayable(array $data): void {
		$status = ($data['status'] ?? '');
		if ($status !== 'failed') {
			throw new InvalidMessageStateException(
				message: 'Cannot replay a sync item dead letter in state "' . $status . '"; only failed entries are replayable.'
			);
		}

	}//end requireReplayable()

	/**
	 * Re-run the entry's synchronization item once.
	 *
	 * @param array  $data The entry's object data.
	 * @param string $id   The dead-letter entry UUID, for the log.
	 *
	 * @return string|null Null when the replay succeeded, otherwise why it failed.
	 */
	private function attemptReplay(array $data, string $id): ?string {
		$synchronizationId  = ($data['synchronization'] ?? null);
		$synchronizationSvc = $this->getSynchronizationService();
		if ($synchronizationSvc === null || empty($synchronizationId) === true) {
			return 'Replay unavailable: SynchronizationService could not be resolved.';
		}

		try {
			$synchronization = $synchronizationSvc->getSynchronization(id: $synchronizationId)->jsonSerialize();
			$synchronizationSvc->replaySynchronizationItem(synchronization: $synchronization, payload: (array)($data['payload'] ?? []));
		} catch (\Throwable $exception) {
			$this->logger->warning('SyncItemDeadLetterService: replay attempt failed.', ['id' => $id, 'exception' => $exception->getMessage()]);
			return $exception->getMessage();
		}

		return null;

	}//end attemptReplay()

	/**
	 * Discard a dead-lettered sync item into the terminal `discarded` state
	 * (dead-letter-replay spec REQ-DLR-010). Never hard-deleted; remains
	 * queryable for audit.
	 *
	 * @param string $id The dead-letter entry UUID.
	 * @param string $actorUid The acting operator's user id.
	 *
	 * @return ObjectEntity The updated entry.
	 *
	 * @throws \OCP\AppFramework\Db\DoesNotExistException When the entry does not exist.
	 * @throws InvalidMessageStateException When the entry is not in `failed` state.
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-audited-discard-of-a-dead-lettered-sync-item-req-dlr-010
	 */
	public function discardMessage(string $id, string $actorUid): ObjectEntity {
		$entry = $this->objectService->find(id: $id, options: new ObjectFindOptions(register: 'integriq', schema: 'sync_item_dead_letter'), _rbac: false);
		$data = $entry->getObject();
		$this->requireFailed(data: $data);

		$data['status'] = 'discarded';
		$data['discardedBy'] = $actorUid;
		$data['discardedAt'] = (new DateTime())->format('c');

		return $this->objectService->saveObject(
			object: $data,
			options: RegisterSave::options(register: 'integriq', schema: 'sync_item_dead_letter', uuid: $entry->getUuid()),
			// Engine-written record; the schema is admin-only to write through the
			// object API (99-audit-records-lockdown, integriq#2145).
			_rbac: false
		);

	}//end discardMessage()

	/**
	 * Refuse an entry that is not in the failed state.
	 *
	 * @param array<string,mixed> $data The dead letter data.
	 *
	 * @return void
	 *
	 * @throws InvalidMessageStateException When the entry is not failed.
	 */
	private function requireFailed(array $data): void {
		$status = ($data['status'] ?? '');
		if ($status !== 'failed') {
			throw new InvalidMessageStateException(
				message: 'Cannot discard a sync item dead letter in state "' . $status . '"; only failed entries are discardable.'
			);
		}

	}//end requireFailed()
}//end class

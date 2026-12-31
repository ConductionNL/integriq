<?php

/**
 * Integriq Dead Letter Replay Dispatch.
 *
 * Where a replayed dead letter goes: back through its synchronization, or, for
 * an exchange rejection, back into a single-record exchange job.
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

use OCA\Integriq\Service\Exchange\ExchangeRejectionService;
use OCA\OpenRegister\Db\ObjectEntity;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Resolves the services a dead-letter replay runs through, lazily from the container.
 *
 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-audited-manual-replay-of-a-dead-lettered-sync-item-req-dlr-009
 */
final class DeadLetterReplayDispatch {

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container The PSR-11 container the targets resolve through (lazily:
	 *                                      SynchronizationService itself resolves the dead-letter
	 *                                      service for failure capture, so a constructor dependency
	 *                                      would be circular).
	 * @param LoggerInterface    $logger    Logs a failed replay attempt.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Resubmit an exchange rejection as a single-record exchange job.
	 *
	 * @param string $rejectionId The rejection (dead-letter entry) uuid.
	 * @param string $actor       The user who replays it.
	 *
	 * @return ObjectEntity|null The resubmitted rejection, or null when the exchange service cannot be resolved.
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-audited-manual-replay-of-a-dead-lettered-sync-item-req-dlr-009
	 */
	public function  resubmitRejection(string $rejectionId, string $actor): ?ObjectEntity {
		$resubmitter = $this->container->get(ExchangeRejectionService::class);
		if ($resubmitter instanceof ExchangeRejectionService) {
			return $resubmitter->resubmit(rejectionId: $rejectionId, actor: $actor)['rejection'];
		}

		return null;
	}//end resubmitRejection()

	/**
	 * Re-run the entry's synchronization item once.
	 *
	 * @param array  $data The entry's object data.
	 * @param string $id   The dead-letter entry UUID, for the log.
	 *
	 * @return string|null Null when the replay succeeded, otherwise why it failed.
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-audited-manual-replay-of-a-dead-lettered-sync-item-req-dlr-009
	 */
	public function  attempt(array $data, string $id): ?string {
		$synchronizationId  = ($data['synchronization'] ?? null);
		$synchronizationSvc = $this->synchronizationService();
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
	}//end attempt()

	/**
	 * Resolve SynchronizationService from the container.
	 *
	 * @return SynchronizationService|null
	 */
	private function synchronizationService(): ?SynchronizationService {
		try {
			$service = $this->container->get(SynchronizationService::class);
		} catch (\Throwable $e) {
			return null;
		}

		if ($service instanceof SynchronizationService) {
			return $service;
		}

		return null;
	}//end synchronizationService()
}//end class

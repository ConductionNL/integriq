<?php

/**
 * Queues the synchronization of a followed object onto a background job.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Synchronization
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-synchronization-orchestration-and-direction-routing-req-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Synchronization;

use OCA\Integriq\BackgroundJob\DeferredObjectSyncJob;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Deferral\ListenerDeferralService;

/**
 * Hands an object event to DeferredObjectSyncJob instead of synchronising inside the write.
 *
 * The entry carries the whole serialised object, because a deleted object can
 * no longer be read by the time the job runs. OpenRegister's deferral service
 * carries the acting user into the job and stores an entry that is too large
 * for a job argument aside.
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-synchronization-orchestration-and-direction-routing-req-001
 */
class ObjectSyncQueue {
	/**
	 * Constructor.
	 *
	 * @param ListenerDeferralService $deferral OpenRegister's actor-forwarding deferral service.
	 */
	public function __construct(
		private readonly ListenerDeferralService $deferral,
	) {

	}//end __construct()

	/**
	 * Queue one object event for synchronization.
	 *
	 * A second delete of the same object in one request is queued once. Every create
	 * and update is queued, in order: the deferral keeps the first entry for a key,
	 * so coalescing updates would sync the object as the first write left it.
	 *
	 * @param ObjectEntity $object   The object from the event.
	 * @param string       $mutation The mutation: create, update or delete.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-synchronization-orchestration-and-direction-routing-req-001
	 */
	public function queue(ObjectEntity $object, string $mutation): void {
		$uuid = (string)$object->getUuid();
		$dedupeKey = null;
		if ($mutation === 'delete') {
			$dedupeKey = 'delete|' . $uuid;
		}

		$this->deferral->defer(
			jobClass: DeferredObjectSyncJob::class,
			entry: [
				'uuid' => $uuid,
				'mutation' => $mutation,
				'object' => $object->jsonSerialize(),
			],
			dedupeKey: $dedupeKey
		);

	}//end queue()
}//end class

<?php

/**
 * Hands the object of a write to the background sync when a synchronization follows it.
 *
 * @category Service
 * @package  OCA\Integriq\EventListener\Synchronization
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

namespace OCA\Integriq\EventListener\Synchronization;

use OCA\Integriq\BackgroundJob\ObjectSyncDeferral;
use OCA\OpenRegister\Db\ObjectEntity;

/**
 * What the created, updated and deleted object listeners do with the object of their event.
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-synchronization-orchestration-and-direction-routing-req-001
 */
class FollowedObjectSync {

	/**
	 * Constructor.
	 *
	 * @param ObjectSyncDeferral $deferral Queues the synchronization onto a background job.
	 * @param SyncedPairIndex    $pairs    The register/schema pairs a synchronization follows.
	 */
	public function __construct(
		private readonly ObjectSyncDeferral $deferral,
		private readonly SyncedPairIndex $pairs,
	) {

	}//end __construct()

	/**
	 * Queue the synchronization of an object a synchronization follows; leave any other object alone.
	 *
	 * A saved or deleted synchronization changes which pairs are followed, so it drops the cached pairs first.
	 *
	 * @param ObjectEntity|null $object   The object of the event.
	 * @param string            $mutation The mutation: create, update or delete.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-synchronization-orchestration-and-direction-routing-req-001
	 */
	public function sync(?ObjectEntity $object, string $mutation): void {
		if ($object === null) {
			return;
		}

		if ($this->pairs->isSynchronization(data: (array)$object->getObject()) === true) {
			$this->pairs->forget();
		}

		// Most objects are synchronised by nothing: those are answered from the cache, without a query.
		if ($this->pairs->follows(register: $object->getRegister(), schema: $object->getSchema()) === true) {
			$this->deferral->queue(object: $object, mutation: $mutation);
		}

	}//end sync()
}//end class

<?php

/**
 * Integriq ObjectUpdated EventListener.
 *
 * Listens for OpenRegister ObjectUpdatedEvent and triggers downstream
 * synchronization for the affected object.
 *
 * @category EventListener
 * @package  OCA\Integriq\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\EventListener;

use OCA\Integriq\Service\Synchronization\SyncedPairIndex;
use OCA\Integriq\Service\SynchronizationServiceInterface;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Event listener that triggers synchronization on object updates.
 *
 * @SuppressWarnings(PHPMD.LongVariable)
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-synchronization-orchestration-and-direction-routing-req-001
 */
class ObjectUpdatedEventListener implements IEventListener {
	/**
	 * Constructor.
	 *
	 * @param SynchronizationServiceInterface $synchronizationService Service that performs the synchronization.
	 * @param SyncedPairIndex                 $syncedPairs            The register/schema pairs a synchronization follows.
	 */
	public function __construct(
		private readonly SynchronizationServiceInterface $synchronizationService,
		private readonly SyncedPairIndex $syncedPairs,
	) {

	}//end __construct()

	/**
	 * Handle a fired event.
	 *
	 * @param Event $event Event payload to handle.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-synchronization-orchestration-and-direction-routing-req-001
	 */
	public function handle(Event $event): void {
		if ($event instanceof ObjectUpdatedEvent === false) {
			return;
		}

		if (method_exists($event, 'getNewObject') === false) {
			return;
		}

		$object = $event->getNewObject();
		if ($object === null) {
			return;
		}

		// A saved or deleted synchronization changes which pairs are followed.
		if ($this->syncedPairs->isSynchronization(data: (array)$object->getObject()) === true) {
			$this->syncedPairs->forget();
		}

		// Most objects are synchronised by nothing: answer those from the cache, without a query.
		if ($this->syncedPairs->follows(register: $object->getRegister(), schema: $object->getSchema()) === false) {
			return;
		}

		$this->synchronizationService->handleObjectEventSynchronization(
			object: $object,
			eventMutationType: 'update'
		);

	}//end handle()
}//end class

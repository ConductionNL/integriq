<?php

/**
 * Integriq ObjectDeleted EventListener.
 *
 * Listens for OpenRegister ObjectDeletedEvent and triggers downstream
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

use OCA\Integriq\EventListener\Synchronization\FollowedObjectSync;
use OCA\OpenRegister\Event\ObjectDeletedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Event listener that triggers synchronization on object deletion.
 *
 * @SuppressWarnings(PHPMD.LongVariable)
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-synchronization-orchestration-and-direction-routing-req-001
 */
class ObjectDeletedEventListener implements IEventListener {
	/**
	 * Constructor.
	 *
	 * @param FollowedObjectSync $followed Queues the synchronization of a followed object onto a background job.
	 */
	public function __construct(
		private readonly FollowedObjectSync $followed,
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
		if ($event instanceof ObjectDeletedEvent === true && method_exists($event, 'getObject') === true) {
			$this->followed->sync(object: $event->getObject(), mutation: 'delete');
		}

	}//end handle()
}//end class

<?php

/**
 * Binds OpenRegister's subscription end to the handler that stops following.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category EventListener
 * @package  OCA\Integriq\EventListener
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.integriq.app
 *
 * @spec openspec/specs/registry-subscription-connector/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener;

use OCA\Integriq\Service\Registry\SubscriptionRequestHandlerInterface;
use OCA\OpenRegister\Event\RegistrySubscriptionEndedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * OpenRegister ends the subscription of one object (its case closed, or a user
 * ended it). This tells the handler that the object no longer follows the
 * identity; when it was the last one, the registry is asked to unsubscribe and
 * the identity leaves the roster (#2706).
 *
 * Like the request listener, it swallows its own failures: the event is
 * dispatched inside OpenRegister's own save, which must not fail for it.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/specs/registry-subscription-connector/spec.md#requirement-a-subscription-request-is-turned-into-a-live-subscription-req-rsc-002
 */
class RegistrySubscriptionEndedListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param SubscriptionRequestHandlerInterface $handler Stops following an identity.
	 * @param LoggerInterface                     $logger  Structured logger.
	 */
	public function __construct(
		private readonly SubscriptionRequestHandlerInterface $handler,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Release the object's subscription.
	 *
	 * @param Event $event The dispatched event.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/registry-subscription-connector/spec.md#requirement-a-subscription-request-is-turned-into-a-live-subscription-req-rsc-002
	 */
	public function handle(Event $event): void {
		if (($event instanceof RegistrySubscriptionEndedEvent) === false) {
			return;
		}

		try {
			$this->handler->release(
				[
					'objectUuid' => $event->getObjectUuid(),
					'registry' => $event->getRegistry(),
					'identityValue' => $event->getIdentityValue(),
				]
			);
		} catch (Throwable $e) {
			$this->logger->error(
				'registry-subscription.release.failed',
				[
					'registry' => $event->getRegistry(),
					'objectUuid' => $event->getObjectUuid(),
					'exception' => $e->getMessage(),
				]
			);
		}
	}//end handle()
}//end class

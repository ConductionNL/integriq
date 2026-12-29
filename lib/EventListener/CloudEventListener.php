<?php

/**
 * Integriq CloudEvent EventListener.
 *
 * Forwards OpenRegister object change events to the Integriq
 * EventService so CloudEvents can be dispatched downstream.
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

use OCA\Integriq\Service\ActiveSubscriptionGate;
use OCA\Integriq\Service\Event\EventForwardingGuardInterface;
use OCA\Integriq\Service\EventServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectDeletedEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * Listener that forwards object changes to the EventService.
 *
 * Two safety guards on top of the plain forward, both required before this
 * listener is safe to register (see design.md "The recursion bug"):
 *
 * - **Firehose gate**: when the instance has zero active `event_subscription`s
 *   (the common case — outbound webhooks are opt-in), skip entirely. No
 *   `event` OR object is persisted, no matching logic runs, for ANY object
 *   mutation fleet-wide.
 * - **Self-reference guard**: Integriq's own `event`/`event_message`
 *   plumbing objects (register `openconnector`) are never re-forwarded.
 *   `handleObjectCreated`/`Updated`/`Deleted` themselves persist an `event`
 *   (and, on a match, an `event_message`) OR object — without this guard,
 *   that persistence would re-trigger this very listener and recurse forever.
 *
 * @spec openspec/changes/archive/2026-07-14-outbound-webhooks-activation/tasks.md#task-2
 */
class CloudEventListener implements IEventListener {
	/**
	 * Resolved ids of the CloudEvent machinery's own schemas (see {@see EventServiceInterface::getSelfSchemaIds()}),
	 * or null until first use.
	 *
	 * Static so the lookup happens once per PHP process rather than once per
	 * dispatched event.
	 *
	 * @var array<int, string>|null
	 */
	private static ?array $selfSchemaIds = null;

	/**
	 * Decides, per object, whether forwarding it would feed the machinery
	 * its own output. One instance per listener, and the listener is built
	 * once per request, so its chain counter bounds one request.
	 *
	 * @var EventForwardingGuardInterface
	 */
	private EventForwardingGuardInterface $guard;

	/**
	 * Constructor.
	 *
	 * @param EventServiceInterface $eventService Service for managing CloudEvents.
	 * @param LoggerInterface $logger Logger instance.
	 * @param EventForwardingGuardInterface $guard The loop guard of this listener instance.
	 * @param ActiveSubscriptionGate|null $subscriptions The cached answer to whether any subscription is active.
	 */
	public function __construct(
		private readonly EventServiceInterface $eventService,
		private readonly LoggerInterface $logger,
		EventForwardingGuardInterface $guard,
		private readonly ?ActiveSubscriptionGate $subscriptions = null,
	) {
		$this->guard = $guard;

	}//end __construct()

	/**
	 * Handle incoming events by forwarding them to the EventService.
	 *
	 * @param Event $event The incoming event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-07-14-outbound-webhooks-activation/tasks.md#task-4
	 */
	public function handle(Event $event): void {
		if ($this->isObjectEvent(event: $event) === false) {
			return;
		}

		try {
			// Firehose gate: no configured subscriptions anywhere on this
			// instance means the outbound-webhooks capability is unused —
			// do not pay a persistence cost for every object mutation.
			if ($this->anyActiveSubscription(event: $event) === false) {
				return;
			}

			$this->forward(event: $event);
		} catch (\Throwable $e) {
			// Broad catch is deliberate: this listener runs synchronously
			// inside whatever host app's save triggered the OR event. A
			// failure here (including a TypeError/Error, not just Exception)
			// must never unwind into — and 500 — that unrelated save.
			$this->logger->error(
				'Failed to process object event: ' . $e->getMessage(),
				[
					'exception' => $e,
					'event' => get_class($event),
				]
			);
		}//end try

	}//end handle()

	/**
	 * Whether any subscription is active, from the cache when there is one.
	 *
	 * A saved or deleted event subscription drops the cached answer first.
	 *
	 * @param Event $event The object event.
	 *
	 * @return bool True when at least one subscription is active.
	 */
	private function anyActiveSubscription(Event $event): bool {
		if ($this->subscriptions === null) {
			return $this->eventService->hasActiveSubscriptions();
		}

		$object = match (true) {
			$event instanceof ObjectUpdatedEvent => $event->getNewObject(),
			$event instanceof ObjectCreatedEvent, $event instanceof ObjectDeletedEvent => $event->getObject(),
			default => null,
		};
		if ($object !== null && $this->subscriptions->isSubscription(data: (array)$object->getObject()) === true) {
			$this->subscriptions->forget();
		}

		return $this->subscriptions->anyActive();
	}//end anyActiveSubscription()

	/**
	 * Whether the event is an OpenRegister object create, update or delete.
	 *
	 * @param Event $event The incoming event.
	 *
	 * @return bool
	 */
	private function isObjectEvent(Event $event): bool {
		return $event instanceof ObjectCreatedEvent
			|| $event instanceof ObjectUpdatedEvent
			|| $event instanceof ObjectDeletedEvent;

	}//end isObjectEvent()

	/**
	 * Forward the object event to the EventService method of its kind.
	 *
	 * @param Event $event An object create, update or delete.
	 *
	 * @return void
	 */
	private function forward(Event $event): void {
		if ($event instanceof ObjectCreatedEvent) {
			$this->forwardCreated(event: $event);
		}

		if ($event instanceof ObjectUpdatedEvent) {
			$this->forwardUpdated(event: $event);
		}

		if ($event instanceof ObjectDeletedEvent) {
			$this->forwardDeleted(event: $event);
		}

	}//end forward()

	/**
	 * Forward a create, unless the object is the machinery's own.
	 *
	 * @param ObjectCreatedEvent $event The create.
	 *
	 * @return void
	 */
	private function forwardCreated(ObjectCreatedEvent $event): void {
		if ($this->isSelfReference(object: $event->getObject()) === true) {
			return;
		}

		$this->eventService->handleObjectCreated($event->getObject());

	}//end forwardCreated()

	/**
	 * Forward an update with both states, unless the object is the machinery's own.
	 *
	 * @param ObjectUpdatedEvent $event The update.
	 *
	 * @return void
	 */
	private function forwardUpdated(ObjectUpdatedEvent $event): void {
		$newObject = $event->getNewObject();
		$oldObject = $event->getOldObject();

		if ($this->isSelfReference(object: $newObject) === true) {
			return;
		}

		// OR's own event class declares getOldObject() nullable
		// ("null if not available"); EventService::handleObjectUpdated()
		// requires a non-null old state. Every current OR call site
		// populates it, but this listener runs synchronously inside
		// an arbitrary host app's save — a null here must degrade to
		// a skipped CloudEvent, never an uncaught TypeError that
		// would 500 that unrelated save.
		if ($oldObject === null) {
			$this->logger->warning(
				'Skipped CloudEvent forwarding: ObjectUpdatedEvent carried no previous object state.',
				['uuid' => $newObject->getUuid()]
			);
			return;
		}

		$this->eventService->handleObjectUpdated($oldObject, $newObject);

	}//end forwardUpdated()

	/**
	 * Forward a delete, unless the object is the machinery's own.
	 *
	 * @param ObjectDeletedEvent $event The delete.
	 *
	 * @return void
	 */
	private function forwardDeleted(ObjectDeletedEvent $event): void {
		if ($this->isSelfReference(object: $event->getObject()) === true) {
			return;
		}

		$this->eventService->handleObjectDeleted($event->getObject());

	}//end forwardDeleted()

	/**
	 * Whether the given object is CloudEvent-machinery's own storage
	 * (register `openconnector`, schema `event`/`event_message`) and must
	 * therefore not be re-forwarded (see class docblock).
	 *
	 * @param ObjectEntity $object The object under evaluation.
	 *
	 * @return boolean
	 */
	private function isSelfReference(ObjectEntity $object): bool {
		// `ObjectEntity::getRegister()` / `getSchema()` return numeric IDs as
		// strings ("65", "25") — NOT slugs. Comparing them directly against
		// 'openconnector' / 'event' could never match, so this guard returned
		// false for EVERY object and the recursion it documents ran unchecked.
		//
		// Measured 2026-07-28 before this fix: ONE object create produced 255
		// CloudEvents, and the table held 45,715 rows of which 45,398 (99.3%)
		// carried `source = /objects/com.nextcloud.openregister.object.created`
		// — i.e. events generated from other events, growing 3-5k/hour, with
		// object creates taking >120s.
		//
		// Compare id-to-id instead, resolving the slugs once.
		if (self::$selfSchemaIds === null) {
			self::$selfSchemaIds = $this->resolveSelfSchemaIds();
		}

		$decision = $this->guard->decide(
			payload: $object->getObject(),
			schemaId: (string)$object->getSchema(),
			selfSchemaIds: self::$selfSchemaIds
		);

		if ($decision['forward'] === true) {
			return false;
		}

		$this->logSuppression(decision: $decision, uuid: $object->getUuid());

		return true;
	}//end isSelfReference()

	/**
	 * Log why the guard refused to forward an object: one line per suppression, naming the guard.
	 *
	 * The ceiling in particular must be loud: reaching it means the marker
	 * and the schema ids both failed to recognise our own output, and the
	 * only thing standing between this instance and the storm is a counter.
	 * It is also the one refusal an operator can act on.
	 *
	 * @param array<string,mixed> $decision The guard's decision: reason, chain, identified.
	 * @param string|null         $uuid     The object's uuid.
	 *
	 * @return void
	 */
	private function logSuppression(array $decision, ?string $uuid): void {
		if ($decision['reason'] === EventForwardingGuardInterface::REFUSED_CEILING) {
			$this->logger->warning($this->ceilingMessage(decision: $decision), ['uuid' => $uuid]);
			return;
		}

		$this->logger->debug(
			'[CloudEventListener] suppressed: ' . $decision['reason'],
			['uuid' => $uuid]
		);

	}//end logSuppression()

	/**
	 * The warning for a request that reached the forwarding ceiling.
	 *
	 * @param array<string,mixed> $decision The guard's decision: reason, chain, identified.
	 *
	 * @return string
	 */
	private function ceilingMessage(array $decision): string {
		$ceilingNote = '';
		if ($decision['identified'] === false) {
			$ceilingNote = '; the event-machinery schema ids resolved to nothing, so only the ceiling was left';
		}

		return '[CloudEventListener] stopped forwarding: ' . $decision['reason']
			. ' after ' . $decision['chain'] . ' events in one request'
			. $ceilingNote;

	}//end ceilingMessage()

	/**
	 * Resolve the CloudEvent machinery's own schemas to schema ids owned by the
	 * `integriq` register.
	 *
	 * Cached for the process. Fails OPEN (empty set) so a resolution problem
	 * degrades to the previous behaviour rather than silently swallowing every
	 * event — but it warns loudly, because an inert guard is what caused the
	 * storm in the first place.
	 *
	 * @return array<int, string> Schema ids as strings.
	 */
	private function resolveSelfSchemaIds(): array {
		$ids = [];
		try {
			foreach ($this->eventService->getSelfSchemaIds() as $id) {
				$ids[] = (string)$id;
			}
		} catch (\Throwable $e) {
			$this->logger->warning(
				'[CloudEventListener] could not resolve self-reference schema ids; '
				. 'the recursion guard is INERT: ' . $e->getMessage()
			);
		}

		return $ids;
	}//end resolveSelfSchemaIds()
}//end class

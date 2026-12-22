<?php

/**
 * Integriq EventService.
 *
 * Service class for managing events and their delivery.
 *
 * @category Service
 * @package  OCA\Integriq\Service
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

namespace OCA\Integriq\Service;

use DateTime;
use Exception;
use JWadhams\JsonLogic;
use OCA\Integriq\BackgroundJob\EventFanOutSchedulerInterface;
use OCA\Integriq\Service\Broker\BrokerCredentialResolver;
use OCA\Integriq\Broker\BrokerPublication;
use OCA\Integriq\Broker\BrokerResult;
use OCA\Integriq\Broker\BrokerTransportRegistryInterface;
use OCA\Integriq\Broker\CloudEventHttpBindingInterface;
use OCA\Integriq\Event\DeliveryConcludedEvent;
use OCA\Integriq\Event\DeliveryRequestedEvent;
use OCA\Integriq\Exception\BrokerTransportException;
use OCA\Integriq\Exception\EgressRefusedException;
use OCA\Integriq\Exception\FormsFeatureDisabledException;
use OCA\Integriq\Exception\InvalidMessageStateException;
use OCA\Integriq\Service\Event\EventLoopGuard;
use OCA\Integriq\Service\Event\PushDelivery;
use OCA\Integriq\Service\Event\MappingActionDispatch;
use OCA\Integriq\Service\Forms\FormsAnswerResolver;
use OCA\Integriq\Service\Forms\FormsSyncAdapter;
use OCA\Integriq\Service\Event\ActionDelivery;
use OCA\Integriq\Service\Event\RequestedSourceRoute;
use OCA\Integriq\Service\Helper\ExecutionTraceContext;
use OCA\Integriq\Service\Helper\OrganisationBoundary;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Service\Security\EgressGuard;
use OCA\Integriq\Service\Security\FilterExpressionLanguage;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCA\Integriq\Outbound\Identity\OptOutCategoriesInterface;
use OCA\Integriq\Outbound\OutboundSendGateInterface;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Service class for managing events and their delivery.
 *
 * @SuppressWarnings(PHPMD.CyclomaticComplexity)
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)     -- emitCloudEvent() (peppol-access-point-connector)
 * generalises handleObjectCreated/Updated/Deleted for connectors that need a domain-specific
 * CloudEvent `type`; splitting the class would fragment the single owner of `event` OR-object
 * construction + fan-out without reducing real complexity.
 * @SuppressWarnings(PHPMD.ExcessiveClassLength)     -- nextcloud-event-hub added the
 * action-dispatch (webhook/synchronization/job) + retryPolicy machinery to this
 * single owner of the `event`/`event_message` state machine; keeping delivery,
 * dispatch, retry, and dead-letter/replay in one class is the deliberate reuse
 * constraint (design.md), not sprawl.
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)   -- the SynchronizationService +
 * JobService deps are the two new action-dispatch targets (REQ-008); they cannot
 * be delivered without referencing them.
 * @SuppressWarnings(PHPMD.LongVariable)             -- $synchronizationService reads clearer
 * than an abbreviation for the ADR-023 action target.
 * @SuppressWarnings(PHPMD.TooManyMethods)           -- dispatchNotificatiesAction() (REQ-010,
 * notificaties-api-subscriber) and dispatchMappingAction() (REQ-012, nextcloud-forms-connector)
 * are the fourth and fifth action-dispatch branches (webhook/synchronization/job/notificaties/
 * mapping), the same single-owner reuse constraint as the ExcessiveClassLength
 * suppression above; splitting it into a sibling class would duplicate the retry/backoff/
 * dead-letter bookkeeping it exists to reuse.
 * @SuppressWarnings(PHPMD.StaticAccess)             -- NotificatiesSubscriberService::
 * buildNotificationBody() is deliberately static (pure function, no service dependencies)
 * so this class can call it directly without a constructor dependency on
 * NotificatiesSubscriberService — that class already depends on EventService for inbound
 * normalization, so a two-way constructor dependency would be circular (see that class's
 * docblock).
 *
 * @spec openspec/changes/archive/2026-06-14-openconnector-webhook-signing/tasks.md#task-2
 * @spec openspec/changes/archive/2026-06-14-openconnector-event-retry-hardening/tasks.md#task-2
 * @spec openspec/specs/peppol-access-point-connector/spec.md#requirement-delivery-status-cloudevents-on-every-state-change-req-004
 */
class EventService implements EventServiceInterface {
	use OrganisationBoundary;

	/**
	 * CloudEvents extension attribute naming the organisation that owns the object an event is about.
	 *
	 * @var string
	 */
	public const ORGANISATION_ATTRIBUTE = 'sourceorganisation';

	/**
	 * Base backoff interval in seconds for the first retry.
	 *
	 * @var integer
	 */
	private const RETRY_BASE_SECONDS = 60;

	/**
	 * Exponential growth factor between retries.
	 *
	 * @var integer
	 */
	private const RETRY_FACTOR = 4;

	/**
	 * Maximum backoff interval in seconds (6 hours).
	 *
	 * @var integer
	 */
	private const RETRY_CAP_SECONDS = 21600;

	/**
	 * Log prefix of an action dispatch whose run threw, per action kind.
	 *
	 * @var array<string, string>
	 */
	private const ACTION_RUN_FAILURES = [
		'synchronization' => 'Failed to run synchronization action for event message: ',
		'job' => 'Failed to run job action for event message: ',
		'flow' => 'Failed to run flow action for event message: ',
		'notificaties' => 'Failed to publish notificaties action for event message: ',
		'broker' => 'Failed to dispatch broker action for event message: ',
	];

	/**
	 * CloudEvents `type` for cross-app delivery requests ingested through the
	 * ADR-041 typed-event seam ({@see DeliveryRequestedEvent}). Subscriptions
	 * route on this type plus `data.delivery.*` provenance filters.
	 *
	 * @var string
	 *
	 * @spec openspec/changes/archive/2026-11-12-absorb-dossiq-deliveries/specs/delivery-intake/spec.md
	 */
	public const DELIVERY_REQUESTED_TYPE = 'nl.conduction.delivery.requested';

	/**
	 * Refuses a push sink that points into the instance's own network (integriq#2212).
	 *
	 * @var EgressGuard
	 */
	private readonly EgressGuard $egressGuard;

	/**
	 * Constructor.
	 *
	 * @param ORObjectService $objectService The OR ObjectService for data access.
	 * @param IClientService $clientService HTTP client service used to deliver push messages.
	 * @param LoggerInterface $logger Logger for delivery successes and failures.
	 * @param WebhookSignatureService $signatureService Signs outbound deliveries when configured.
	 * @param SynchronizationService $synchronizationService Runs `action.kind = 'synchronization'` dispatches (REQ-008).
	 * @param JobService $jobService Runs `action.kind = 'job'` dispatches (REQ-008).
	 * @param CallServiceInterface $callService Runs `action.kind = 'notificaties'`/`'mapping'`
	 *                                 dispatches against a `Source`
	 *                                 (REQ-010/REQ-012).
	 * @param EngineFlowRunnerInterface $engineFlowRunner Runs `action.kind = 'flow'` dispatches on
	 *                                                   OpenRegister's flow engine, as `action.runAs`.
	 * @param MappingService $mappingService Runs the answer->target transform for `action.kind = 'mapping'` (REQ-012).
	 * @param FormsAnswerResolver $formsAnswerResolver Answer-by-question resolution for `action.kind = 'mapping'` (REQ-012).
	 * @param FormsSyncAdapter $formsSyncAdapter Feature detection + submission/form fetch for `action.kind = 'mapping'`
	 *                                           (nullable, mirrors `SynchronizationService`'s `?TablesSyncAdapter`
	 *                                           pattern — REQ-012).
	 * @param ExecutionTraceService|null $executionTraceService Persists the traced delivery attempt's
	 *                                                          execution_trace (execution-trace
	 *                                                          REQ-001/REQ-004). Nullable + defaulted
	 *                                                          so pre-existing positional test
	 *                                                          instantiations keep working
	 *                                                          unmodified.
	 * @param IEventDispatcher|null $eventDispatcher Dispatches {@see DeliveryConcludedEvent} when a
	 *                                               provenance-carrying delivery reaches a terminal
	 *                                               state (ADR-041 seam). Nullable + defaulted for
	 *                                               the same test-compatibility reason as above.
	 * @param BrokerTransportRegistryInterface|null $brokerRegistry The broker transports this instance has, for
	 *                                                     `action.kind = 'broker'` (REQ-013). Nullable +
	 *                                                     defaulted for the same test-compatibility reason
	 *                                                     as above; null means no broker is wired, which
	 *                                                     the dispatch reports as a configuration error
	 *                                                     rather than as a delivery.
	 * @param EgressGuard|null $egressGuard Judges a push sink before every post (integriq#2212). Nullable +
	 *                                      defaulted for the same test-compatibility reason as above;
	 *                                      null means a guard without an allowlist, never no guard.
	 * @param BrokerCredentialResolver|null $brokerCredentials Resolves a broker subscription's credentialRef at
	 *                                                        publish (REQ-EBSC-003). Null leaves the settings as stored.
	 * @param EventFanOutSchedulerInterface|null $fanOutScheduler Queues the fan-out of an object write's CloudEvent
	 *                                                        ({@see \OCA\Integriq\BackgroundJob\ProcessEventJob}). Null (unit tests that
	 *                                                        predate it) fans out inline as before.
	 * @param OutboundSendGateInterface|null         $sendGate          Asks the opt-out list before a delivery that names
	 *                                                        a personal recipient (opt-out-before-send). Null
	 *                                                        (unit tests that predate it) answers such a
	 *                                                        delivery closed unless its category is exempt.
	 * @param ProductDeliveryGate|null $productGate Stops a product channel's push delivery once its product
	 *                                              subscription is not active, and defers one over quota
	 *                                              (events-async-api-products). Null gates nothing.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-must-support-a-broker-kind-req-013
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-must-support-webhook-synchronization-or-job-kinds-req-008
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-must-support-a-notificaties-kind-for-zgw-notificaties-api-publishing-req-010
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-may-additionally-support-a-mapping-kind-req-012
	 * @spec openspec/specs/flow-orchestration/spec.md#requirement-a-flow-runs-via-cron-endpoint-rule-event-or-manual-trigger-req-007
	 */
	public function __construct(
		private readonly ORObjectService $objectService,
		private readonly IClientService $clientService,
		private readonly LoggerInterface $logger,
		private readonly WebhookSignatureService $signatureService,
		private readonly SynchronizationService $synchronizationService,
		private readonly JobService $jobService,
		private readonly CallServiceInterface $callService,
		private readonly EngineFlowRunnerInterface $engineFlowRunner,
		private readonly ?MappingService $mappingService = null,
		private readonly ?FormsAnswerResolver $formsAnswerResolver = null,
		private readonly ?FormsSyncAdapter $formsSyncAdapter = null,
		private readonly ?ExecutionTraceService $executionTraceService = null,
		private readonly ?IEventDispatcher $eventDispatcher = null,
		private readonly ?BrokerTransportRegistryInterface $brokerRegistry = null,
		?EgressGuard $egressGuard = null,
		private readonly ?BrokerCredentialResolver $brokerCredentials = null,
		private readonly ?EventFanOutSchedulerInterface $fanOutScheduler = null,
		private readonly ?OutboundSendGateInterface $sendGate = null,
		private readonly ?ProductDeliveryGate $productGate = null,
	) {
		$this->egressGuard = ($egressGuard ?? new EgressGuard());

	}//end __construct()

	/**
	 * Cheap existence check: is there at least one active `event_subscription`
	 * anywhere on this instance?
	 *
	 * Used as a firehose gate by {@see \OCA\Integriq\EventListener\CloudEventListener}
	 * so that an install with zero configured subscriptions (the common case —
	 * outbound webhooks are opt-in) pays no persistence cost at all for OR
	 * object mutations fleet-wide: no `event` record is written, no matching
	 * logic runs. An install that HAS at least one active subscription falls
	 * through to the full, already-specified {@see processEvent} contract
	 * (REQ-001) unchanged.
	 *
	 * @return boolean True when at least one `event_subscription` with
	 *                 `status = 'active'` exists.
	 *
	 * @spec openspec/changes/archive/2026-07-14-outbound-webhooks-activation/tasks.md#task-3
	 */
	public function hasActiveSubscriptions(): bool {
		$matches = $this->objectService->findAll(
			config: ['filters' => [ 'register' => 'integriq', 'schema' => 'event_subscription', 'status' => 'active', ], 'limit' => 1],
			// System context: see processEvent(). The gate runs in sessionless
			// listeners too, and must not report "no subscriptions" there.
			_rbac: false,
			_multitenancy: false
		);
		$results = ($matches['results'] ?? $matches);

		return (count($results) > 0);
	}//end hasActiveSubscriptions()

	/**
	 * Resolve the numeric schema ids of this app's own CloudEvent storage
	 * (`event`, `event_message`) within the `openconnector` register.
	 *
	 * {@see \OCA\Integriq\EventListener\CloudEventListener} needs these
	 * to recognise its own writes and not re-forward them. It cannot compare
	 * slugs, because `ObjectEntity::getSchema()` returns a numeric id.
	 *
	 * Resolved by reading one object per schema rather than through the schema
	 * mapper, so this stays inside the ObjectService boundary (ADR-022) — the
	 * ids are a property of whatever objects the register actually holds.
	 * A schema with zero objects contributes no id, which is correct: with no
	 * rows there is nothing to recurse on yet, and the id appears as soon as
	 * the first one is written.
	 *
	 * @return array<int, string> Schema ids as strings; empty when unresolvable.
	 *
	 * @spec openspec/changes/archive/2026-11-29-stop-cloudevent-recursion/specs/events/spec.md
	 */
	public function getSelfSchemaIds(): array {
		$ids = [];
		foreach (['event', 'event_message'] as $slug) {
			try {
				$matches = $this->objectService->findAll(
					config: [
						'filters' => [
							'register' => 'integriq',
							'schema' => $slug,
						],
						'limit' => 1,
					],
					// System context: see processEvent(). A sessionless caller that
					// read no rows would fail to recognise integriq's own writes.
					_rbac: false,
					_multitenancy: false
				);
				$results = ($matches['results'] ?? $matches);
				foreach ($results as $row) {
					if ($row instanceof ObjectEntity) {
						$ids[] = (string)$row->getSchema();
					}
				}
			} catch (Exception $e) {
				$this->logger->warning(
					'[EventService] could not resolve own schema id for "' . $slug . '": ' . $e->getMessage()
				);
			}//end try
		}//end foreach

		return array_values(array_unique($ids));
	}//end getSelfSchemaIds()

	/**
	 * Process a new event and create messages for all matching subscriptions.
	 *
	 * @param ObjectEntity                  $event         The event ObjectEntity to process.
	 * @param array<int, ObjectEntity>|null $subscriptions The active subscriptions when the caller already
	 *                                                     holds them; null fetches them.
	 *
	 * @return array<ObjectEntity> Array of created message ObjectEntities.
	 *
	 * @throws Exception On failure to process the event.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-cloudevent-fan-out-to-matching-subscriptions-req-001
	 */
	public function processEvent(ObjectEntity $event, ?array $subscriptions = null): array {
		try {
			// A queued run passes the set it fetched once for all its events
			// (stop-cloudevent-recursion section 4); a direct call fetches it.
			$subscriptions = ($subscriptions ?? $this->activeSubscriptions());
			$messages = [];

			foreach ($subscriptions as $subscription) {
				if ($this->doesEventMatchSubscription(event: $event, subscription: $subscription) === true) {
					$message = $this->createEventMessage(event: $event, subscription: $subscription);
					$messages[] = $message;

					$subscriptionData = $subscription->getObject();
					// If it's a push subscription, attempt immediate delivery via
					// the subscription's resolved action (webhook by default —
					// see REQ-008).
					if (($subscriptionData['style'] ?? '') === 'push') {
						$this->attemptDelivery(message: $message, subscription: $subscription);
					}
				}
			}

			return $messages;
		} catch (Exception $e) {
			$this->logger->error(
				'Failed to process event: ' . $e->getMessage(),
				[
					'exception' => $e,
					'event' => $event->jsonSerialize(),
				]
			);
			throw $e;
		}//end try

	}//end processEvent()

	/**
	 * The active `event_subscription` objects.
	 *
	 * @return array<int, ObjectEntity>
	 *
	 * @spec openspec/changes/archive/2026-11-29-stop-cloudevent-recursion/specs/events/spec.md#requirement-active-subscriptions-shall-be-resolved-once-per-processing-run
	 */
	private function activeSubscriptions(): array {
		// System context. Events are raised in requests without a session too
		// (the LTI AGS score route and webhooks are public pages); OpenRegister
		// filters such a request as anonymous, and its tenant scope then hides
		// every subscription, so the event reached none (0 messages). Who may
		// raise an event is decided where it is raised, not here, the same way
		// emitCloudEvent() saves the event in system context (#2224).
		$matches = $this->objectService->findAll(
			config: ['filters' => [ 'register' => 'integriq', 'schema' => 'event_subscription', 'status' => 'active', ]],
			_rbac: false,
			_multitenancy: false
		);

		return array_values(($matches['results'] ?? $matches));
	}//end activeSubscriptions()

	/**
	 * Fan out queued CloudEvents, fetching the active subscriptions once.
	 *
	 * Runs on the cron worker ({@see \OCA\Integriq\BackgroundJob\ProcessEventJob}), never in the request
	 * that wrote the object. An event that is gone by now (purged, or deleted
	 * by an admin) is skipped.
	 *
	 * @param array<int, string> $eventIds Uuids of stored `event` objects.
	 *
	 * @return integer The number of `event_message` objects created.
	 *
	 * @spec openspec/changes/archive/2026-11-29-stop-cloudevent-recursion/specs/events/spec.md#requirement-event-fan-out-shall-not-run-inside-the-originating-write-request
	 * @spec openspec/changes/archive/2026-11-29-stop-cloudevent-recursion/specs/events/spec.md#requirement-active-subscriptions-shall-be-resolved-once-per-processing-run
	 */
	public function processQueuedEvents(array $eventIds): int {
		$events = [];
		foreach ($eventIds as $eventId) {
			try {
				$event = $this->objectService->find(
					id: $eventId,
					options: new ObjectFindOptions(register: 'integriq', schema: 'event'),
					_rbac: false,
					_multitenancy: false
				);
			} catch (Exception $e) {
				$event = null;
			}

			if ($event instanceof ObjectEntity === false) {
				$this->logger->info('[EventService] queued event ' . $eventId . ' no longer exists; skipped');
				continue;
			}

			$events[] = $event;
		}//end foreach

		if ($events === []) {
			return 0;
		}

		$subscriptions = $this->activeSubscriptions();
		$created = 0;
		foreach ($events as $event) {
			$created += count($this->processEvent(event: $event, subscriptions: $subscriptions));
		}

		return $created;
	}//end processQueuedEvents()

	/**
	 * Queue the fan-out of an object write's CloudEvent.
	 *
	 * The request that wrote someone else's object pays for one `event` save
	 * and one queued job, not for matching, `event_message` rows or a push
	 * delivery to a subscriber that may never answer.
	 *
	 * @param ObjectEntity $event The stored CloudEvent.
	 *
	 * @return array<ObjectEntity> Nothing when queued; the messages when no job list is wired.
	 *
	 * @spec openspec/changes/archive/2026-11-29-stop-cloudevent-recursion/specs/events/spec.md#requirement-event-fan-out-shall-not-run-inside-the-originating-write-request
	 */
	private function queueFanOut(ObjectEntity $event): array {
		if ($this->fanOutScheduler === null) {
			return $this->processEvent(event: $event);
		}

		$this->fanOutScheduler->scheduleFanOut(eventId: (string)$event->getUuid());

		return [];
	}//end queueFanOut()

	/**
	 * Check if an event matches a subscription's criteria.
	 *
	 * @param ObjectEntity $event The event to evaluate.
	 * @param ObjectEntity $subscription The subscription whose filters/types are checked.
	 *
	 * @return boolean
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md
	 * @spec openspec/changes/archive/2026-11-17-integriq-tenant-scoping/specs/tenant-scoping/spec.md#requirement-a-user-only-reaches-their-own-organisations-integriq-objects-req-ten-001
	 */
	private function doesEventMatchSubscription(ObjectEntity $event, ObjectEntity $subscription): bool {
		$eventData = $event->getObject();
		$subscriptionData = $subscription->getObject();

		// The fan-out reads every organisation's subscriptions, so an object event is kept to its own organisation here.
		$eventOrganisation = (string)($eventData[self::ORGANISATION_ATTRIBUTE] ?? '');
		if ($this->sameOrganisation(first: $eventOrganisation, second: $this->organisationOf(object: $subscription)) === false) {
			return false;
		}

		// Check event type matches.
		$types = ($subscriptionData['types'] ?? []);
		if (empty($types) === false
			&& in_array(($eventData['type'] ?? ''), $types) === false
		) {
			return false;
		}

		// Check source matches.
		$subscriptionSource = ($subscriptionData['source'] ?? null);
		if ($subscriptionSource !== null
			&& ($eventData['source'] ?? null) !== $subscriptionSource
		) {
			return false;
		}

		// Process filters if any exist.
		$filters = ($subscriptionData['filters'] ?? []);
		if (empty($filters) === false) {
			return $this->evaluateFilters(eventData: $eventData, filters: $filters);
		}

		return true;
	}//end doesEventMatchSubscription()

	/**
	 * The CloudEvents extension attribute naming the organisation of the object an event is about.
	 *
	 * @param ObjectEntity $object The created, updated or deleted object.
	 *
	 * @return array<string, string> The attribute, or [] when the object has no organisation.
	 *
	 * @spec openspec/changes/archive/2026-11-17-integriq-tenant-scoping/specs/tenant-scoping/spec.md#requirement-a-user-only-reaches-their-own-organisations-integriq-objects-req-ten-001
	 */
	private function organisationAttribute(ObjectEntity $object): array {
		$organisation = $this->organisationOf(object: $object);
		if ($organisation === '') {
			return [];
		}

		return [self::ORGANISATION_ATTRIBUTE => $organisation];
	}//end organisationAttribute()

	/**
	 * Evaluate filter conditions against an event data array.
	 *
	 * @param array $eventData The event data as plain array.
	 * @param array $filters Subscription filters.
	 *
	 * @return boolean
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) -- JWadhams\JsonLogic exposes only a
	 * static `apply()` entry point (same call convention EndpointService's
	 * rule-condition engine already uses); there is no instance API to inject.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-cloudevent-fan-out-to-matching-subscriptions-req-001
	 */
	private function evaluateFilters(array $eventData, array $filters): bool {
		foreach ($filters as $filter) {
			foreach ($filter as $dialect => $condition) {
				if ($this->dialectPasses(dialect: (string)$dialect, condition: $condition, eventData: $eventData) === false) {
					return false;
				}
			}
		}

		return true;
	}//end evaluateFilters()

	/**
	 * Whether one filter dialect's condition holds for the event data; an unknown dialect holds.
	 *
	 * The expression language is built only inside the `expression` arm: symfony/expression-language
	 * is not this app's own composer dependency, so building it for every dialect broke the others
	 * in the standalone composer/PHPUnit environment.
	 *
	 * @param string $dialect The filter dialect: exact, prefix, suffix, expression or jsonlogic.
	 * @param mixed $condition The dialect's condition.
	 * @param array $eventData The event data as plain array.
	 *
	 * @return boolean
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) -- JWadhams\JsonLogic exposes only a static `apply()`.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-cloudevent-fan-out-to-matching-subscriptions-req-001
	 */
	private function dialectPasses(string $dialect, mixed $condition, array $eventData): bool {
		return match ($dialect) {
			'exact', 'prefix', 'suffix' => $this->fieldsPass(match: $dialect, fields: (array)$condition, eventData: $eventData),
			// A subscriber-written expression: no functions, plain data only (integriq#967). New filters use `jsonlogic`.
			'expression' => (new FilterExpressionLanguage())->evaluateFilter(expression: (string)$condition, eventData: $eventData) !== false,
			// The same json-logic library EndpointService's rule engine uses; its truthy/falsy results gate through a `(bool)` cast.
			'jsonlogic' => (bool)JsonLogic::apply(logic: $condition, data: $eventData),
			default => true,
		};
	}//end dialectPasses()

	/**
	 * Whether every field of a filter condition matches the event data.
	 *
	 * @param string $match How a field matches: exact (identical), prefix (starts with) or suffix (ends with).
	 * @param array $fields Field name => wanted value.
	 * @param array $eventData The event data as plain array.
	 *
	 * @return boolean
	 */
	private function fieldsPass(string $match, array $fields, array $eventData): bool {
		foreach ($fields as $field => $wanted) {
			$actual = ($eventData[$field] ?? null);
			$passes = match ($match) {
				'prefix' => str_starts_with(($actual ?? ''), $wanted),
				'suffix' => str_ends_with(($actual ?? ''), $wanted),
				default => $actual === $wanted,
			};
			if ($passes === false) {
				return false;
			}
		}

		return true;
	}//end fieldsPass()

	/**
	 * Create a new event message.
	 *
	 * @param ObjectEntity $event The event to materialise.
	 * @param ObjectEntity $subscription The subscription owning the message.
	 *
	 * @return ObjectEntity
	 *
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md
	 * @spec openspec/changes/archive/2026-11-29-stop-cloudevent-recursion/tasks.md
	 */
	private function createEventMessage(ObjectEntity $event, ObjectEntity $subscription): ObjectEntity {
		$subscriptionData = $subscription->getObject();

		return $this->objectService->saveObject(
			object: [
				// 🔴 `event` and `subscription` (both string, format uuid) are the
				// real FKs. `eventId`/`subscriptionId` are the LEGACY INTEGER FKs
				// kept only during the transition (see the schema's own
				// description; cleanup tracked at #821). Writing a UUID into an
				// integer property fails validation with "Property '<name>' should
				// be type 'integer or null' but is 'string'", so EVERY event
				// message was rejected — two logged exceptions on every
				// OpenRegister object write, fleet-wide, for a row that was never
				// created. The `event`/`eventId` half was fixed first; the
				// `subscription`/`subscriptionId` half was missed, so every write
				// still 400'd on `subscriptionId` (empty event_message table).
				// Write both references to their uuid FK and omit the legacy
				// integer keys entirely rather than sending null.
				'event' => $event->getUuid(),
				'consumerId' => ($subscriptionData['consumerId'] ?? null),
				'subscription' => $subscription->getUuid(),
				'status' => 'pending',
				'payload' => $event->jsonSerialize(),
				'created' => (new DateTime())->format('c'),
				'updated' => (new DateTime())->format('c'),
				// Our own output, like every `event` row: CloudEventListener
				// drops it on the marker even before the schema ids are known
				// (the first message on an instance came back as two CloudEvents).
				EventLoopGuard::MARKER_KEY => EventLoopGuard::MARKER_VALUE,
			],
			options: RegisterSave::options(register: 'integriq', schema: 'event_message'),
			_rbac: false,
			_multitenancy: false
		);

	}//end createEventMessage()

	/**
	 * Attempt to deliver a message.
	 *
	 * @param ObjectEntity $message The pending message to deliver.
	 * @param ExecutionTraceContext|null $trace The active execution trace context. `deliverMessage()` dispatches
	 *                                          via `IClientService` directly (not `CallService`), so — unlike
	 *                                          every other outbound-call path — this method redacts and
	 *                                          appends its own `call` step (execution-trace REQ-002/REQ-003).
	 *
	 * @return boolean True when delivered successfully.
	 *
	 * @spec openspec/changes/archive/2026-06-14-openconnector-webhook-signing/tasks.md#task-2
	 * @spec openspec/changes/archive/2026-06-14-openconnector-event-retry-hardening/tasks.md#task-2
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-push-delivery-with-status-tracking-and-retry-sweep-req-002
	 */
	public function deliverMessage(ObjectEntity $message, ?ExecutionTraceContext $trace = null): bool {
		$delivery = new PushDelivery(message: $message, trace: $trace);

		try {
			if ($this->loadPushSubscription(delivery: $delivery) === false) {
				return false;
			}

			$this->buildPushRequest(delivery: $delivery);

		// Egress guard (integriq#2212, hydra ADR-067 decision 3): the sink is
		// judged here, at the one place a push leaves the instance, because a
		// subscription can be written through the object API as well as the
		// subscribe route. A refusal is abandoned at once: retrying it only
		// repeats the refusal.
			$refusal = $this->refuseUnsafeSink(message: $message, subscriptionData: $delivery->subscriptionData);
			if ($refusal !== null) {
				return false;
			}

			if ($this->holdForProduct(message: $message, subscriptionData: $delivery->subscriptionData) === true) {
				return false;
			}

			$response = $this->clientService->newClient()->post(
				$delivery->subscriptionData['sink'],
				[
					'body' => $delivery->rawBody,
					'headers' => $delivery->headers,
					'timeout' => 30,
				]
			);
			$this->tracePushCall(delivery: $delivery, response: $response);

			if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
				$this->markPushDelivered(delivery: $delivery, response: $response);
				return true;
			}

			$statusCode = $response->getStatusCode();
			$this->recordFailure(
				message: $message,
				error: 'Delivery failed with status code: ' . $statusCode,
				statusCode: $statusCode,
				retryAfter: $this->parseRetryAfter(header: $response->getHeader('Retry-After')),
				retryPolicy: $this->resolveRetryPolicy(subscriptionData: $delivery->subscriptionData),
				signed: $delivery->signed
			);

			return false;
		} catch (Exception $e) {
			// The exception is described, not attached.
			//
			// Passing the object made Nextcloud serialise the whole thing, and a
			// Guzzle transfer exception carries the Request — headers, body and
			// every middleware frame. Measured on this instance: 7.2 MB PER
			// FAILURE, from one subscription pointing at 127.0.0.1:9 that can
			// never answer. Three of those lines were 75% of a 2.1 GB log.
			//
			// Nothing was lost by dropping it. A delivery failure is fully
			// described by its class, its message (which already names the host,
			// port and curl error) and which subscription was being served; the
			// stack is always the same few frames inside the HTTP client.
			//
			// NOT 'message': Nextcloud's logger treats a `message` key in the
			// CONTEXT as the log message itself, so an array here makes
			// OC\Log::getLogLevel() receive an array and throw — the error
			// handler fatals, turning a handled delivery failure into an
			// uncaught TypeError.
			$this->logger->error(
				'Failed to deliver message: ' . $e->getMessage(),
				[
					'exceptionClass' => get_class($e),
					'eventMessage' => $message->jsonSerialize(),
				]
			);

			// The subscription data is empty when the exception was thrown before it was read.
			$this->recordFailure(
				message: $message,
				error: $e->getMessage(),
				statusCode: null,
				retryAfter: null,
				retryPolicy: $this->resolveRetryPolicy(subscriptionData: $delivery->subscriptionData),
				signed: $delivery->signed
			);

			return false;
		}//end try

	}//end deliverMessage()

	/**
	 * Reads the message's subscription onto the delivery.
	 *
	 * @param PushDelivery $delivery The delivery attempt.
	 *
	 * @return bool True when the message names an existing push subscription.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-push-delivery-with-status-tracking-and-retry-sweep-req-002
	 */
	private function loadPushSubscription(PushDelivery $delivery): bool {
		$delivery->messageData = $delivery->message->getObject();
		$subscriptionId = ($delivery->messageData['subscription'] ?? null);

		if ($subscriptionId === null) {
			return false;
		}

		// System context (ocon#147): `protocolSettings` is `writeOnly`, so a
		// rendered read returns the subscription WITHOUT its signingSecret and
		// headers. This is the delivery engine reading a subscription in order
		// to sign an outbound push — not a user reading it — so it reads in
		// system context exactly as CallService reads a source's credential.
		//
		// `_render: false` IS THE LOAD-BEARING ARGUMENT, not `_rbac: false`
		// (ocon#215, openregister#389/#429). The writeOnly strip stopped being
		// rbac-gated: RenderObject::renderEntity() computes
		// `$doWriteOnly = $schema->hasWriteOnlyProperties()` and strips on that
		// alone — admins, `_rbac: false` and SystemOperationContext included
		// (only the property-`authorization` strip is still rbac-gated). So
		// `_rbac: false` ALONE no longer preserves protocolSettings, and every
		// push was silently going out UNSIGNED. Only `_render: false`, which
		// returns the entity before renderEntity() is ever reached, keeps it.
		// `$subscriptionId` holds the message's `subscription` uuid FK; the
		// `(string)` cast is defensive (find() signs for a string $id).
		$subscription = $this->objectService->find(
			id: (string)$subscriptionId,
			options: new ObjectFindOptions(register: 'integriq', schema: 'event_subscription', render: false),
			_rbac: false,
			_multitenancy: false
		);

		if ($subscription === null) {
			return false;
		}

		$delivery->subscriptionData = $subscription->getObject();

		return (($delivery->subscriptionData['style'] ?? '') === 'push');
	}//end loadPushSubscription()

	/**
	 * Builds the push body and headers, and signs the body when the subscription asks for it.
	 *
	 * A signing failure throws, so it surfaces as a failed attempt rather than an unsigned send.
	 *
	 * @param PushDelivery $delivery The delivery attempt, with its subscription read.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-06-14-openconnector-webhook-signing/tasks.md#task-2
	 */
	private function buildPushRequest(PushDelivery $delivery): void {
		$subscriptionData = $delivery->subscriptionData;

		// Serialize the body exactly once; the signature (when configured)
		// covers these exact bytes.
		$delivery->rawBody = json_encode($delivery->messageData['payload'] ?? []);

		$delivery->headers = [
			'Content-Type' => 'application/cloudevents+json',
			...($subscriptionData['protocolSettings']['headers'] ?? []),
		];

		// REQ-SOW-001: `unsigned` (a decision with a reason on it) wins over a
		// secret left from before, the same rule SubscriptionSigningPolicy::isSigned()
		// reads for the list, so the list and the wire never disagree.
		$signingSecret = ($subscriptionData['protocolSettings']['signingSecret'] ?? null);
		$delivery->signed = ($signingSecret !== null && $signingSecret !== ''
			&& array_key_exists('unsigned', (array)($subscriptionData['protocolSettings'] ?? [])) === false);
		if ($delivery->signed === false) {
			return;
		}

		$delivery->headers['X-OpenConnector-Signature'] = $this->signatureService->sign(
			rawBody: $delivery->rawBody,
			secret: $signingSecret,
			previousSecret: $this->previousSigningSecret(subscriptionData: $subscriptionData)
		);
		$delivery->headers['X-OpenConnector-Event-Id'] = $delivery->message->getUuid();
	}//end buildPushRequest()

	/**
	 * The previous signing secret, while the rotation grace period of the current one runs.
	 *
	 * @param array $subscriptionData The subscription's object data.
	 *
	 * @return string|null The previous secret, or null outside the grace period.
	 *
	 * @spec openspec/changes/archive/2026-06-14-openconnector-webhook-signing/tasks.md#task-2
	 */
	private function previousSigningSecret(array $subscriptionData): ?string {
		if ($this->signatureService->isRotationGraceActive(
			secretRotatedAt: ($subscriptionData['protocolSettings']['secretRotatedAt'] ?? null)
		) === false
		) {
			return null;
		}

		return ($subscriptionData['protocolSettings']['previousSigningSecret'] ?? null);
	}//end previousSigningSecret()

	/**
	 * Records the push as a redacted `call` step on the delivery's trace, if it has one.
	 *
	 * @param PushDelivery $delivery The delivery attempt.
	 * @param IResponse    $response The sink's response.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-push-delivery-with-status-tracking-and-retry-sweep-req-002
	 */
	private function tracePushCall(PushDelivery $delivery, IResponse $response): void {
		// Execution-trace REQ-002/REQ-003: this dispatch bypasses
		// CallService (it uses IClientService directly), so it must
		// redact and record its own `call` step rather than relying on
		// CallService's already-redacted output.
		if ($delivery->trace === null) {
			return;
		}

		$sensitiveFieldRegistry = new SensitiveFieldRegistry();
		$subscriptionData = $delivery->subscriptionData;

		$callStepStatus = 'success';
		if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
			$callStepStatus = 'error';
		}

		$delivery->trace->addStep(
			type: 'call',
			name: ($subscriptionData['name'] ?? $subscriptionData['sink'] ?? 'webhook'),
			status: $callStepStatus,
			detail: [
				'timing' => null,
				'input' => $sensitiveFieldRegistry->redactArray(
					data: [
						'url' => ($subscriptionData['sink'] ?? null),
						'method' => 'POST',
						'headers' => $delivery->headers,
					]
				),
				'output' => $sensitiveFieldRegistry->redactArray(
					data: [
						'statusCode' => $response->getStatusCode(),
						'headers' => $response->getHeaders(),
					]
				),
				'startedAtMicrotime' => $delivery->startedAt,
				'finishedAtMicrotime' => microtime(true),
			],
		);
	}//end tracePushCall()

	/**
	 * Saves the message as delivered, with the sink's response and one more attempt.
	 *
	 * @param PushDelivery $delivery The delivery attempt.
	 * @param IResponse    $response The sink's 2xx response.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-push-delivery-with-status-tracking-and-retry-sweep-req-002
	 */
	private function markPushDelivered(PushDelivery $delivery, IResponse $response): void {
		$now = (new DateTime())->format('c');
		$messageData = $delivery->messageData;
		$priorAttempts = (array)($messageData['attempts'] ?? []);
		$messageData['status'] = 'delivered';
		$messageData['deliveredAt'] = $now;
		$messageData['lastAttempt'] = $now;
		$messageData['nextAttempt'] = null;
		$messageData['deliveryResponse'] = [
			'statusCode' => $response->getStatusCode(),
			'body' => $response->getBody(),
		];
		$messageData['attempts'] = $this->appendAttempt(
			attempts: $priorAttempts,
			at: $now,
			statusCode: $response->getStatusCode(),
			error: null,
			signed: $delivery->signed
		);
		$this->saveMessage(messageData: $messageData, uuid: $delivery->message->getUuid());
	}//end markPushDelivered()

	/**
	 * Resolve a subscription's effective retry policy, falling back to the
	 * class defaults for any key it does not declare.
	 *
	 * Each `retryPolicy` key overrides independently — a subscription that
	 * sets only `maxRetries` still uses the default `baseSeconds`/`factor`/
	 * `capSeconds` (REQ-009).
	 *
	 * @param array $subscriptionData The subscription's OR object array.
	 *
	 * @return array{baseSeconds: integer, factor: integer, capSeconds: integer, maxRetries: integer}
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-retry-backoff-policy-must-be-independently-configurable-req-009
	 */
	private function resolveRetryPolicy(array $subscriptionData): array {
		$policy = $subscriptionData['retryPolicy'] ?? [];
		if (is_array($policy) === false) {
			$policy = [];
		}

		return [
			'baseSeconds' => (int)($policy['baseSeconds'] ?? self::RETRY_BASE_SECONDS),
			'factor' => (int)($policy['factor'] ?? self::RETRY_FACTOR),
			'capSeconds' => (int)($policy['capSeconds'] ?? self::RETRY_CAP_SECONDS),
			'maxRetries' => (int)($policy['maxRetries'] ?? self::DEFAULT_MAX_RETRIES),
		];

	}//end resolveRetryPolicy()

	/**
	 * Hold a product channel's push delivery the product subscription does not allow now.
	 *
	 * A revoked product subscription abandons the delivery at once. A spent
	 * tier budget defers it to the end of the window without spending a retry,
	 * so the event is delivered later rather than dropped.
	 *
	 * @param ObjectEntity $message          The message under delivery.
	 * @param array        $subscriptionData The owning push subscription.
	 *
	 * @return bool True when the delivery was held.
	 *
	 * @spec openspec/changes/archive/2026-11-20-events-async-api-products/specs/api-product-gateway/spec.md#requirement-push-deliveries-follow-the-product-subscription-req-aapi-003
	 */
	private function holdForProduct(ObjectEntity $message, array $subscriptionData): bool {
		$held = $this->productGate?->hold(subscriptionData: $subscriptionData);
		if ($held === null) {
			return false;
		}

		if ($held['abandon'] === true) {
			$this->recordFailure(message: $message, error: $held['reason'], statusCode: null, retryAfter: null, retryPolicy: ['maxRetries' => 0]);
			return true;
		}

		$this->deferForQuota(message: $message, held: $held);

		return true;
	}//end holdForProduct()

	/**
	 * Defer a delivery to the end of its product's quota window.
	 *
	 * Deferred, not failed: the retry count is left alone, so waiting for the
	 * quota window never spends the subscription's retry budget.
	 *
	 * @param ObjectEntity                                $message The message under delivery.
	 * @param array{reason: string, retryAfter: int|null} $held    The hold: why, and how many seconds to wait.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-20-events-async-api-products/specs/api-product-gateway/spec.md#requirement-push-deliveries-follow-the-product-subscription-req-aapi-003
	 */
	private function deferForQuota(ObjectEntity $message, array $held): void {
		$messageData = $message->getObject();
		$messageData['status'] = 'failed';
		$messageData['error'] = $held['reason'];
		$messageData['retryAfter'] = (int)$held['retryAfter'];
		$messageData['nextAttempt'] = (new DateTime())->modify('+' . (int)$held['retryAfter'] . ' seconds')->format('c');
		$this->saveMessage(messageData: $messageData, uuid: $message->getUuid());
	}//end deferForQuota()

	/**
	 * Abandon a push delivery whose sink the egress guard refuses.
	 *
	 * Records the refusal on the message through {@see recordFailure()} with a
	 * retry budget of zero, so the message is abandoned on this attempt and shows
	 * on the dead-letter page with the guard's reason. After the sink is fixed it
	 * can be replayed from there.
	 *
	 * @param ObjectEntity $message The message under delivery.
	 * @param array $subscriptionData The owning push subscription.
	 *
	 * @return string|null The refusal reason, or null when the sink may be called.
	 *
	 * @spec openspec/changes/archive/2026-11-20-events-async-api-products/design.md
	 */
	private function refuseUnsafeSink(ObjectEntity $message, array $subscriptionData): ?string {
		try {
			$this->egressGuard->assertAllowed(url: (string)($subscriptionData['sink'] ?? ''));
		} catch (EgressRefusedException $exception) {
			$reason = 'Sink refused by the egress guard: ' . $exception->getMessage();
			$this->logger->warning('[EventService] ' . $reason, ['subscription' => ($message->getObject()['subscription'] ?? null)]);
			$this->recordFailure(message: $message, error: $reason, statusCode: null, retryAfter: null, retryPolicy: ['maxRetries' => 0]);

			return $reason;
		}

		return null;
	}//end refuseUnsafeSink()

	/**
	 * Record a failed delivery attempt: increment retryCount, append an audit
	 * entry, schedule the next backoff (or transition to terminal abandoned).
	 *
	 * @param ObjectEntity $message The message being delivered.
	 * @param string $error The human-readable failure reason.
	 * @param integer|null $statusCode The HTTP status code, or null on a transport exception.
	 * @param integer|null $retryAfter A Retry-After delay in seconds, or null when absent.
	 * @param array $retryPolicy Resolved {baseSeconds,factor,capSeconds,maxRetries}; empty uses
	 *                           the class defaults (see {@see resolveRetryPolicy}).
	 * @param bool|null $signed Whether the attempt carried a signature; null when not a signed kind of delivery.
	 *
	 * @return void
	 *
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/changes/archive/2026-06-14-openconnector-event-retry-hardening/tasks.md#task-2
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-retry-backoff-policy-must-be-independently-configurable-req-009
	 * @spec openspec/specs/webhook-signing/spec.md#requirement-an-unsigned-subscription-and-an-unsigned-attempt-are-marked-req-sow-003
	 */
	private function recordFailure(
		ObjectEntity $message,
		string $error,
		?int $statusCode,
		?int $retryAfter,
		array $retryPolicy = [],
		?bool $signed = null,
	): void {
		$messageData = $message->getObject();
		$retryCount = ((int)($messageData['retryCount'] ?? 0) + 1);
		$priorAttempts = (array)($messageData['attempts'] ?? []);
		$now = new DateTime();
		$nowIso = $now->format('c');
		$maxRetries = (int)($retryPolicy['maxRetries'] ?? self::DEFAULT_MAX_RETRIES);

		// Transport exceptions (no statusCode) record the error on the attempt;
		// HTTP-level failures record only the statusCode.
		$attemptError = null;
		if ($statusCode === null) {
			$attemptError = $error;
		}

		$messageData['retryCount'] = $retryCount;
		$messageData['lastAttempt'] = $nowIso;
		$messageData['error'] = $error;
		$messageData['attempts'] = $this->appendAttempt(
			attempts: $priorAttempts,
			at: $nowIso,
			statusCode: $statusCode,
			error: $attemptError,
			signed: $signed
		);
		// The last attempt schedules no further retry.
		$nextPolicy = null;
		if ($retryCount < $maxRetries) {
			$nextPolicy = $retryPolicy;
		}

		$messageData = array_merge($messageData, $this->failureSchedule(
			now: $now,
			retryCount: $retryCount,
			retryAfter: $retryAfter,
			retryPolicy: $nextPolicy
		));

		$this->saveMessage(messageData: $messageData, uuid: $message->getUuid());

		if ($messageData['status'] === 'abandoned') {
			$this->dispatchDeliveryConcluded(
				message: $message,
				messageData: $messageData,
				status: DeliveryConcludedEvent::STATUS_ABANDONED,
				concludedAt: $nowIso
			);
		}

	}//end recordFailure()

	/**
	 * The status and next attempt a failed delivery ends up with.
	 *
	 * Terminal once the retries are used up: no further attempt is scheduled.
	 *
	 * @param DateTime $now         The attempt timestamp.
	 * @param int      $retryCount  The retries used, this one included.
	 * @param int|null $retryAfter  The Retry-After hint in seconds, if any.
	 * @param array|null $retryPolicy The resolved retry policy; null once the retries are used up.
	 *
	 * @return array `status` and `nextAttempt`.
	 */
	private function failureSchedule(DateTime $now, int $retryCount, ?int $retryAfter, ?array $retryPolicy): array {
		if ($retryPolicy === null) {
			return ['status' => 'abandoned', 'nextAttempt' => null];
		}

		return [
			'status' => 'failed',
			'nextAttempt' => $this->computeNextAttempt(
				base: $now,
				retryCount: $retryCount,
				retryAfter: $retryAfter,
				retryPolicy: $retryPolicy
			),
		];
	}//end failureSchedule()

	/**
	 * Compute the next-attempt timestamp from the exponential backoff schedule,
	 * never earlier than a Retry-After hint when one is present.
	 *
	 * @param DateTime $base The attempt timestamp the backoff is measured from.
	 * @param integer $retryCount The (already incremented) retry count.
	 * @param integer|null $retryAfter A Retry-After delay in seconds, or null.
	 * @param array $retryPolicy Resolved {baseSeconds,factor,capSeconds}; empty uses the class defaults.
	 *
	 * @return string ISO 8601 timestamp of the next scheduled attempt.
	 *
	 * @spec openspec/changes/archive/2026-06-14-openconnector-event-retry-hardening/tasks.md#task-2
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-retry-backoff-policy-must-be-independently-configurable-req-009
	 */
	private function computeNextAttempt(DateTime $base, int $retryCount, ?int $retryAfter, array $retryPolicy = []): string {
		$baseSeconds = (int)($retryPolicy['baseSeconds'] ?? self::RETRY_BASE_SECONDS);
		$factor = (int)($retryPolicy['factor'] ?? self::RETRY_FACTOR);
		$capSeconds = (int)($retryPolicy['capSeconds'] ?? self::RETRY_CAP_SECONDS);

		$backoff = (int)min(
			($baseSeconds * ($factor ** ($retryCount - 1))),
			$capSeconds
		);

		// Retry-After may delay the retry but never hasten it.
		$delay = max($backoff, ($retryAfter ?? 0));

		$next = (clone $base);
		$next->modify('+' . $delay . ' seconds');
		return $next->format('c');
	}//end computeNextAttempt()

	/**
	 * Parse a Retry-After header (seconds form or HTTP-date form) into a
	 * non-negative number of seconds from now.
	 *
	 * @param string $header The raw Retry-After header value (may be empty).
	 *
	 * @return integer|null Seconds to wait, or null when the header is absent/unparseable.
	 *
	 * @spec openspec/changes/archive/2026-06-14-openconnector-event-retry-hardening/tasks.md#task-2
	 */
	private function parseRetryAfter(string $header): ?int {
		$header = trim($header);
		if ($header === '') {
			return null;
		}

		// Delta-seconds form.
		if (ctype_digit($header) === true) {
			return (int)$header;
		}

		// HTTP-date form.
		$timestamp = strtotime($header);
		if ($timestamp === false) {
			return null;
		}

		$seconds = ($timestamp - time());
		return max(0, $seconds);
	}//end parseRetryAfter()

	/**
	 * Append a single attempt entry to the audit trail.
	 *
	 * @param array $attempts The existing attempts array.
	 * @param string $at ISO 8601 timestamp of the attempt.
	 * @param integer|null $statusCode HTTP status code, or null on transport failure.
	 * @param string|null $error Transport/error message, or null on HTTP-level outcome.
	 * @param bool|null $signed Whether a push attempt carried a signature; null (omitted) for other kinds.
	 *
	 * @return array The attempts array with the new entry appended.
	 *
	 * @spec openspec/changes/archive/2026-06-14-openconnector-event-retry-hardening/tasks.md#task-2
	 * @spec openspec/specs/webhook-signing/spec.md#requirement-an-unsigned-subscription-and-an-unsigned-attempt-are-marked-req-sow-003
	 */
	private function appendAttempt(array $attempts, string $at, ?int $statusCode, ?string $error, ?bool $signed = null): array {
		// OMIT a null rather than writing it. `attempts[].statusCode` is typed
		// `integer` and `attempts[].error` `string` in the schema, and
		// OpenRegister refuses BOTH `null` and `{}` for a nested array-item
		// property — the only accepted way to say "absent" is to leave the key
		// out entirely.
		//
		// Writing `statusCode => null` made every TRANSPORT-level failure
		// (connection refused, DNS, timeout — the common case, where there is
		// no HTTP status by definition) throw a ValidationException from inside
		// recordFailure(). The attempt was never recorded, retryCount never
		// advanced, the message was never abandoned, and the exception unwound
		// through deliverMessage() and processRetries() to abort the entire
		// retry sweep. Delivery failures that DID return a status code were
		// recorded fine, which is why this survived: the failure mode only bit
		// the messages nobody could deliver at all.
		$attempt = ['at' => $at];
		if ($statusCode !== null) {
			$attempt['statusCode'] = $statusCode;
		}

		if ($error !== null) {
			$attempt['error'] = $error;
		}

		if ($signed !== null) {
			$attempt['signed'] = $signed;
		}

		$attempts[] = $attempt;
		return $attempts;
	}//end appendAttempt()

	/**
	 * Resolve a message's subscription (when not already known) and dispatch
	 * the delivery attempt through the subscription's effective `action.kind`
	 * — `webhook` (default, unchanged `deliverMessage` behaviour),
	 * `synchronization`, or `job`. The single dispatch point used by
	 * {@see processEvent}, {@see processRetries}, and {@see replayMessage} so
	 * the sweep and a replay re-attempt the SAME kind of action that
	 * originally ran/failed (`dead-letter-replay` REQ-DLR-003).
	 *
	 * Every caller is a publish, retry-sweep or replay entry point, so this
	 * method mints a fresh `event`-entryPoint trace context and owns its
	 * persistence (execution-trace REQ-001/REQ-004).
	 *
	 * @param ObjectEntity $message The message to attempt delivery for.
	 * @param ObjectEntity|null $subscription The already-resolved subscription, when the
	 *                                        caller has it in hand (avoids a redundant
	 *                                        find()); resolved from
	 *                                        `message.subscriptionId` when null.
	 *
	 * @return boolean True when the attempt succeeded.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-must-support-webhook-synchronization-or-job-kinds-req-008
	 * @spec openspec/specs/execution-trace/spec.md#requirement-execution-id-minted-at-every-entry-point-and-propagated-through-the-pipeline-req-001
	 */
	private function attemptDelivery(ObjectEntity $message, ?ObjectEntity $subscription = null): bool {
		$trace  = new ExecutionTraceContext(entryPoint: 'event', entryPointId: $message->getUuid(), triggeredBy: 'http');
		$result = $this->attemptDeliveryDispatch(message: $message, subscription: $subscription, trace: $trace);
		$this->persistDeliveryTrace(trace: $trace, succeeded: $result);

		return $result;
	}//end attemptDelivery()

	/**
	 * Persist the event trace of one delivery attempt; a trace that cannot be
	 * stored is logged and never changes the attempt's outcome.
	 *
	 * @param ExecutionTraceContext $trace     The attempt's trace context.
	 * @param bool                  $succeeded Whether the attempt succeeded.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/execution-trace/spec.md#requirement-execution-id-minted-at-every-entry-point-and-propagated-through-the-pipeline-req-001
	 */
	private function persistDeliveryTrace(ExecutionTraceContext $trace, bool $succeeded): void {
		$status = 'failed';
		if ($succeeded === true) {
			$status = 'success';
		}

		try {
			$this->executionTraceService?->persist(trace: $trace, status: $status);
		} catch (\Throwable $exception) {
			$this->logger->warning(
				'EventService: failed to persist execution_trace.',
				['traceId' => $trace->getTraceId(), 'exception' => $exception->getMessage()]
			);
		}

	}//end persistDeliveryTrace()

	/**
	 * The action.kind switch extracted from {@see attemptDelivery()} so the
	 * trace mint/persist wrapper stays a single, uncluttered choke point.
	 *
	 * @param ObjectEntity $message The message to attempt delivery for.
	 * @param ObjectEntity|null $subscription The already-resolved subscription, when known.
	 * @param ExecutionTraceContext $trace The active execution trace context.
	 *
	 * @return boolean True when the attempt succeeded.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-must-support-webhook-synchronization-or-job-kinds-req-008
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-may-additionally-support-a-mapping-kind-req-012
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-must-support-a-broker-kind-req-013
	 */
	private function attemptDeliveryDispatch(ObjectEntity $message, ?ObjectEntity $subscription, ExecutionTraceContext $trace): bool {
		$subscription = ($subscription ?? $this->resolveDispatchSubscription(message: $message));
		if ($subscription === null) {
			return false;
		}

		$subscriptionData = $subscription->getObject();
		$actionArray = self::subscriptionAction(subscriptionData: $subscriptionData);
		$delivery = new ActionDelivery(message: $message, subscriptionData: $subscriptionData, action: $actionArray, trace: $trace);

		return $this->dispatchByKind(kind: self::actionKind(action: $actionArray), delivery: $delivery);

	}//end attemptDeliveryDispatch()

	/**
	 * Run the dispatch branch of an action kind.
	 *
	 * @param string         $kind     The action kind, `webhook` when the subscription names none.
	 * @param ActionDelivery $delivery The message, its subscription, its action and the active trace.
	 *
	 * @return boolean True when the attempt succeeded.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-must-support-webhook-synchronization-or-job-kinds-req-008
	 */
	private function dispatchByKind(string $kind, ActionDelivery $delivery): bool {
		$message = $delivery->message;
		$trace = $delivery->trace;

		switch ($kind) {
			case 'webhook':
				// Unchanged REQ-002 behaviour: deliverMessage resolves the
				// subscription itself (accepted minor redundant find()).
				return $this->deliverMessage(message: $message, trace: $trace);
			case 'synchronization':
				return $this->dispatchSynchronizationAction(delivery: $delivery);

			case 'job':
				return $this->dispatchJobAction(delivery: $delivery);

			case 'notificaties':
				return $this->dispatchNotificationsAction(delivery: $delivery);

			case 'flow':
				return $this->dispatchFlowAction(delivery: $delivery);

			case 'mapping':
				return $this->dispatchMappingAction(delivery: $delivery);

			case 'broker':
				return $this->dispatchBrokerAction(delivery: $delivery);

			case 'requested-source':
				return $this->dispatchRequestedSourceAction(delivery: $delivery);

			default:
				// Unrecognised action.kind: a configuration error, not a
				// transient failure — fails once without entering the retry loop.
				$this->recordConfigurationError(
					message: $message,
					error: sprintf("Unrecognised action.kind '%s'", $kind)
				);
				return false;
		}//end switch

	}//end dispatchByKind()

	/**
	 * A subscription's `action` block, or an empty one when it holds none.
	 *
	 * @param array<string, mixed> $subscriptionData The subscription.
	 *
	 * @return array<string, mixed> The action.
	 */
	private static function subscriptionAction(array $subscriptionData): array {
		$action = ($subscriptionData['action'] ?? null);
		if (is_array($action) === false) {
			return [];
		}

		return $action;
	}//end subscriptionAction()

	/**
	 * The kind an action names, `webhook` when it names none.
	 *
	 * @param array<string, mixed> $action The action.
	 *
	 * @return string The kind.
	 */
	private static function actionKind(array $action): string {
		$kind = (string)($action['kind'] ?? '');
		if ($kind === '') {
			return 'webhook';
		}

		return $kind;
	}//end actionKind()

	/**
	 * Resolve the subscription a message belongs to, in system context.
	 *
	 * System context (ocon#147): see deliverMessage(). The engine dispatches
	 * this subscription's action; it must see the whole subscription, and
	 * `protocolSettings` is stripped from EVERY rendered read, including an
	 * `_rbac: false` one (ocon#215, openregister#389/#429). `_render: false`
	 * is what actually preserves it; see the note on deliverMessage().
	 *
	 * `$subscriptionId` holds the message's `subscription` uuid FK; the `(string)` cast is
	 * defensive (find() signs for a string $id).
	 *
	 * @param ObjectEntity $message The message being dispatched.
	 *
	 * @return ObjectEntity|null The subscription, or null when the message names none that exists.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-must-support-webhook-synchronization-or-job-kinds-req-008
	 */
	private function resolveDispatchSubscription(ObjectEntity $message): ?ObjectEntity {
		$subscriptionId = ($message->getObject()['subscription'] ?? null);
		if ($subscriptionId === null) {
			return null;
		}

		return $this->objectService->find(
			id: (string)$subscriptionId,
			options: new ObjectFindOptions(register: 'integriq', schema: 'event_subscription', render: false),
			_rbac: false,
			_multitenancy: false
		);

	}//end resolveDispatchSubscription()

	/**
	 * Dispatch an `action.kind = 'synchronization'` message: resolve the
	 * target synchronization and run it in place of an HTTP POST. Success/
	 * failure bookkeeping is identical to {@see deliverMessage}'s (REQ-002),
	 * so the message is subject to the same retry/backoff/dead-letter/replay
	 * machinery as a webhook delivery.
	 *
	 * @param ActionDelivery $delivery The message being dispatched, the owning subscription's OR object array,
	 *                                 the resolved `action` block (`{kind, synchronizationId}`) and the active trace.
	 *
	 * @return boolean True when the synchronization ran successfully.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-must-support-webhook-synchronization-or-job-kinds-req-008
	 */
	private function dispatchSynchronizationAction(ActionDelivery $delivery): bool {
		$synchronization = $this->findActionTarget(id: (string)($delivery->action['synchronizationId'] ?? ''), schema: 'synchronization');
		if ($synchronization === null) {
			return $this->failAction(delivery: $delivery, error: 'synchronization not found');
		}

		try {
			$this->synchronizationService->synchronize(synchronization: $synchronization, trace: $delivery->trace);
		} catch (\Throwable $e) {
			return $this->failActionRun(delivery: $delivery, exception: $e);
		}

		$this->recordDeliverySuccess(message: $delivery->message);
		return true;
	}//end dispatchSynchronizationAction()

	/**
	 * Dispatch an `action.kind = 'job'` message: resolve the target job and
	 * run it (`forceRun: true`) in place of an HTTP POST. `JobService::executeJob`
	 * does not throw on a job-action failure; it persists a `job_log` entry
	 * and returns it, so success/failure here is read from that log entry's
	 * `level` field (`SUCCESS` vs anything else).
	 *
	 * @param ActionDelivery $delivery The message being dispatched, the owning subscription's OR object array,
	 *                                 the resolved `action` block (`{kind, jobId}`) and the active trace.
	 *
	 * @return boolean True when the job ran successfully.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-must-support-webhook-synchronization-or-job-kinds-req-008
	 */
	private function dispatchJobAction(ActionDelivery $delivery): bool {
		$job = $this->findActionTarget(id: (string)($delivery->action['jobId'] ?? ''), schema: 'job');
		if ($job === null) {
			return $this->failAction(delivery: $delivery, error: 'job not found');
		}

		try {
			$log = $this->jobService->executeJob(job: $job, forceRun: true, trace: $delivery->trace);
		} catch (\Throwable $e) {
			return $this->failActionRun(delivery: $delivery, exception: $e);
		}

		$level = 'SUCCESS';
		if ($log !== null) {
			$level = (string)($log->getObject()['level'] ?? 'SUCCESS');
		}

		if ($level !== 'SUCCESS') {
			return $this->failAction(delivery: $delivery, error: 'job execution reported level ' . $level);
		}

		$this->recordDeliverySuccess(message: $delivery->message);
		return true;
	}//end dispatchJobAction()

	/**
	 * Dispatch an `action.kind = 'flow'` message: run the flow `action.flowId`
	 * names on OpenRegister's flow engine, with the event's payload as its
	 * subject, as the user `action.runAs` names.
	 *
	 * An event has no session user of its own, so the subscription names one,
	 * set by an administrator (decision 30 Nov 2026, retire-integriq-flow-schema
	 * 3.2, option (b)); without it the run is refused, never run in a system
	 * context. This is the event-triggered surface of the flow-orchestration
	 * triggers (REQ-007c). Success/failure bookkeeping mirrors
	 * {@see dispatchSynchronizationAction}/{@see dispatchJobAction}, so an
	 * event-triggered flow is subject to the same retry/backoff/dead-letter/
	 * replay machinery as a webhook delivery, and the refusal reason is what
	 * the dead letter shows.
	 *
	 * @param ActionDelivery $delivery The message being dispatched, the owning subscription's OR object array,
	 *                                 the resolved `action` block (`{kind, flowId, runAs}`) and the active trace.
	 *
	 * @return boolean True when the flow run ended in a non-error terminal status.
	 *
	 * @spec openspec/specs/flow-orchestration/spec.md#requirement-a-flow-runs-via-cron-endpoint-rule-event-or-manual-trigger-req-007
	 * @spec openspec/changes/archive/2026-12-07-retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	private function dispatchFlowAction(ActionDelivery $delivery): bool {
		$flowId = trim((string)($delivery->action['flowId'] ?? ''));
		if ($flowId === '') {
			return $this->failAction(delivery: $delivery, error: 'flow not found');
		}

		try {
			$answer = $this->engineFlowRunner->runAsUser(
				flowId: $flowId,
				triggerSource: 'event',
				runAs: (string)($delivery->action['runAs'] ?? ''),
				subject: (array)($delivery->message->getObject()['payload'] ?? [])
			);
		} catch (\Throwable $e) {
			return $this->failActionRun(delivery: $delivery, exception: $e);
		}

		$status = (int)($answer['status'] ?? 0);
		if ($status === 404) {
			return $this->failAction(delivery: $delivery, error: 'flow not found');
		}

		if ($status !== 200) {
			$data = (array)($answer['data'] ?? []);
			$reason = (string)($answer['reason'] ?? ($data['error'] ?? ''));
			if ($reason === '') {
				$reason = 'flow run ended with status ' . (string)($data['status'] ?? $status);
			}

			return $this->failAction(delivery: $delivery, error: $reason);
		}

		$this->recordDeliverySuccess(message: $delivery->message);
		return true;
	}//end dispatchFlowAction()

	/**
	 * Record a retryable failure of an action delivery under the
	 * subscription's retry policy.
	 *
	 * @param ActionDelivery $delivery The action delivery that failed.
	 * @param string $error The human-readable failure reason.
	 *
	 * @return false Always, so a dispatcher can return it.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-must-support-webhook-synchronization-or-job-kinds-req-008
	 */
	private function failAction(ActionDelivery $delivery, string $error): bool {
		$this->recordFailure(
			message: $delivery->message,
			error: $error,
			statusCode: null,
			retryAfter: null,
			retryPolicy: $this->resolveRetryPolicy(subscriptionData: $delivery->subscriptionData)
		);
		return false;
	}//end failAction()

	/**
	 * Log an action run that threw and record it as a retryable failure.
	 *
	 * @param ActionDelivery $delivery The action delivery whose run threw.
	 * @param \Throwable $exception What the run threw.
	 *
	 * @return false Always, so a dispatcher can return it.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-must-support-webhook-synchronization-or-job-kinds-req-008
	 */
	private function failActionRun(ActionDelivery $delivery, \Throwable $exception): bool {
		$prefix = (self::ACTION_RUN_FAILURES[(string)($delivery->action['kind'] ?? '')] ?? 'Failed to run action for event message: ');
		$this->logger->error(
			$prefix . $exception->getMessage(),
			[
				'exception' => $exception,
				// NOT 'message': Nextcloud's logger treats a `message` key in
				// the CONTEXT as the log message itself, so an array here makes
				// OC\Log::getLogLevel() receive an array and throw.
				'eventMessage' => $delivery->message->jsonSerialize(),
			]
		);
		return $this->failAction(delivery: $delivery, error: $exception->getMessage());
	}//end failActionRun()

	/**
	 * Resolve the synchronization or job an action names, tolerating a
	 * missing or unresolvable id.
	 *
	 * @param string $id The OR object id named by the action.
	 * @param string $schema The OpenRegister schema slug (`'synchronization'` or `'job'`).
	 *
	 * @return ObjectEntity|null The resolved object, or null when not found.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-must-support-webhook-synchronization-or-job-kinds-req-008
	 */
	private function findActionTarget(string $id, string $schema): ?ObjectEntity {
		if ($id === '') {
			return null;
		}

		try {
			return $this->objectService->find(
				id: $id,
				options: new ObjectFindOptions(register: 'integriq', schema: $schema),
				// Engine read: a cron run or an anonymous caller has no user (99-engine-config-lockdown).
				_rbac: false
			);
		} catch (\Throwable $e) {
			return null;
		}

	}//end findActionTarget()

	/**
	 * Dispatch an `action.kind = 'notificaties'` message: resolve the target
	 * Source and the matched `event`, build the ZGW notification body via
	 * {@see NotificatiesSubscriberService::buildNotificationBody()}, and POST
	 * it via {@see CallService::call()} in place of an HTTP webhook —
	 * inheriting REQ-002's exact success/failure/retry/backoff/dead-letter
	 * bookkeeping, the same way {@see dispatchSynchronizationAction} and
	 * {@see dispatchJobAction} do. `deliverMessage`/`webhook-signing` are NOT
	 * invoked for this kind (no direct webhook POST — the notification body
	 * IS the request).
	 *
	 * @param ActionDelivery $delivery The message being dispatched, the owning subscription's OR object array,
	 *                                 the resolved `action` block
	 *                                 (`{kind, sourceId, kanaal, hoofdObjectField?, resourceField?, actieMap?, kenmerken?}`)
	 *                                 and the active trace.
	 *
	 * @return boolean True when the notification was published successfully.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-must-support-a-notificaties-kind-for-zgw-notificaties-api-publishing-req-010
	 * @spec openspec/specs/notificaties-api-connector/spec.md#requirement-a-publish-action-missing-kanaal-is-a-configuration-error-not-a-transient-failure-req-006
	 */
	private function dispatchNotificationsAction(ActionDelivery $delivery): bool {
		$channel = (string)($delivery->action['channel'] ?? '');

		if ($channel === '') {
			// Configuration error (REQ-006), NOT a transient failure — fails
			// once without entering the retry loop, mirroring the
			// "unrecognised action.kind" treatment above.
			$this->recordConfigurationError(
				message: $delivery->message,
				error: "action.kanaal is required for action.kind='notificaties'"
			);
			return false;
		}

		$source = $this->findNotificationsSource(sourceId: (string)($delivery->action['sourceId'] ?? ''));
		if ($source === null) {
			// Unresolvable sourceId is retryable (the Source may be created
			// or corrected later) — same treatment as an unresolvable
			// synchronizationId/jobId above.
			return $this->failAction(delivery: $delivery, error: 'source not found');
		}

		$messageData = $delivery->message->getObject();
		// Read the UUID FK `event`; `eventId` is the legacy integer column and is
		// no longer written (see createEventMessage()). Falls back to it so any
		// pre-existing row still resolves.
		$event = $this->findNotificationsEvent(
			eventId: ($messageData['event'] ?? $messageData['eventId'] ?? null)
		);
		if ($event === null) {
			return $this->failAction(delivery: $delivery, error: 'event not found');
		}

		$body = NotificatiesSubscriberService::buildNotificationBody(event: $event, action: $delivery->action);

		try {
			$callLog = $this->callService->call(
				source: $source,
				endpoint: '/notificaties',
				method: 'POST',
				config: ActionDelivery::callConfig(message: $delivery->message, config: ['json' => $body])
			);
		} catch (\Throwable $e) {
			return $this->failActionRun(delivery: $delivery, exception: $e);
		}

		$callLogData = $callLog->getObject();
		$statusCode = (int)($callLogData['statusCode'] ?? 0);

		if ($statusCode >= 200 && $statusCode < 300) {
			$this->recordDeliverySuccess(message: $delivery->message);
			return true;
		}

		$this->recordFailure(
			message: $delivery->message,
			error: 'Notificaties publish failed with status code: ' . $statusCode,
			statusCode: $statusCode,
			retryAfter: null,
			retryPolicy: $this->resolveRetryPolicy(subscriptionData: $delivery->subscriptionData)
		);
		return false;
	}//end dispatchNotificatiesAction()

	/**
	 * Dispatch an `action.kind = 'requested-source'` message: post the stored
	 * delivery's body to the Source of its own it names. The Source carries the
	 * address and the Authorization; the payload carries neither. A target the
	 * requesting app does not own is a configuration error that fails once.
	 *
	 * @param ActionDelivery $delivery The message being dispatched, its subscription and the active trace.
	 *
	 * @return boolean True when the Source answered 2xx.
	 *
	 * @spec openspec/specs/source-requested-event/spec.md
	 */
	private function dispatchRequestedSourceAction(ActionDelivery $delivery): bool {
		$messageData = $delivery->message->getObject();
		$event = $this->findNotificationsEvent(eventId: ($messageData['event'] ?? $messageData['eventId'] ?? null));
		if ($event === null) {
			return $this->failAction(delivery: $delivery, error: 'event not found');
		}

		try {
			$target = $this->requestedSources()->target(eventData: $event->getObject());
		} catch (\InvalidArgumentException $e) {
			$this->recordConfigurationError(message: $delivery->message, error: $e->getMessage());
			return false;
		}

		try {
			$callLog = $this->callService->call(
				source: $target['source'],
				endpoint: '',
				method: 'POST',
				config: ActionDelivery::callConfig(message: $delivery->message, config: ['json' => $target['body']])
			);
		} catch (\Throwable $e) {
			return $this->failActionRun(delivery: $delivery, exception: $e);
		}

		$statusCode = (int)($callLog->getObject()['statusCode'] ?? 0);
		if ($statusCode >= 200 && $statusCode < 300) {
			$this->recordDeliverySuccess(message: $delivery->message);
			return true;
		}

		$this->recordFailure(
			message: $delivery->message,
			error: 'Delivery to the requested Source failed with status code: ' . $statusCode,
			statusCode: $statusCode,
			retryAfter: null,
			retryPolicy: $this->resolveRetryPolicy(subscriptionData: $delivery->subscriptionData)
		);
		return false;
	}//end dispatchRequestedSourceAction()

	/**
	 * The route to Sources of their own, over this service's object store.
	 *
	 * @return RequestedSourceRoute The route.
	 *
	 * @spec openspec/specs/source-requested-event/spec.md
	 */
	private function requestedSources(): RequestedSourceRoute {
		return new RequestedSourceRoute(objectService: $this->objectService);
	}//end requestedSources()

	/**
	 * Resolve a `notificaties` action's target `Source`, tolerating a
	 * missing/invalid/unresolvable id.
	 *
	 * @param string $sourceId The `action.sourceId`.
	 *
	 * @return ObjectEntity|null The resolved Source, or null when not found.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-must-support-a-notificaties-kind-for-zgw-notificaties-api-publishing-req-010
	 */
	private function findNotificationsSource(string $sourceId): ?ObjectEntity {
		if ($sourceId === '') {
			return null;
		}

		try {
			// System context (ocon#147): the resolved Source is handed straight to
			// CallService::call(), which authenticates from the entity it is GIVEN
			// ($source->getObject()) and never re-reads it. A rendered read strips
			// the `writeOnly` credential fields (apikey/secret/password/jwt/
			// authenticationConfig), so a rendered Source would publish to the
			// notificaties API with NO credentials at all.
			return $this->objectService->find(
				id: $sourceId,
				options: new ObjectFindOptions(register: 'integriq', schema: 'source'),
				_rbac: false,
				_multitenancy: false
			);
		} catch (\Throwable $e) {
			return null;
		}

	}//end findNotificatiesSource()

	/**
	 * Resolve the `event` OR-object a message was created for, tolerating a
	 * missing/invalid/unresolvable id.
	 *
	 * @param string|null $eventId The message's `eventId`.
	 *
	 * @return ObjectEntity|null The resolved event, or null when not found.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-must-support-a-notificaties-kind-for-zgw-notificaties-api-publishing-req-010
	 */
	private function findNotificationsEvent(?string $eventId): ?ObjectEntity {
		if ($eventId === null) {
			return null;
		}

		try {
			return $this->objectService->find(id: $eventId, options: new ObjectFindOptions(register: 'integriq', schema: 'event'));
		} catch (\Throwable $e) {
			return null;
		}

	}//end findNotificatiesEvent()

	/**
	 * Dispatch an `action.kind = 'mapping'` message: resolve the target
	 * `Mapping` + `Source`, fetch the full Forms submission independently
	 * (the merged trigger's event payload alone does not carry `answers` —
	 * design.md Decision 2, discovery.md Finding 3), resolve every answer
	 * reference via {@see FormsAnswerResolver} (REQ-003), run
	 * `MappingService::executeMapping()`, and call `CallService::call()`
	 * against the resolved `Source`/`action.endpoint`. Success/failure
	 * bookkeeping is identical to the sibling `synchronization`/`job`/
	 * `notificaties` branches, so retry/backoff/dead-letter/replay all apply
	 * unchanged. Never invokes `deliverMessage`/webhook-signing.
	 *
	 * @param ActionDelivery $delivery The message being dispatched, the owning subscription's OR object array,
	 *                                 the resolved `action` block (`{kind, mappingId, sourceId, endpoint, method?}`) and the active trace.
	 *
	 * @return boolean True when the mapped call succeeded.
	 *
	 * @spec openspec/specs/nextcloud-forms-connector/spec.md#requirement-outbound-submission-to-call-mapping-dispatch-req-004
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-may-additionally-support-a-mapping-kind-req-012
	 */
	private function dispatchMappingAction(ActionDelivery $delivery): bool {
		$run = new MappingActionDispatch(message: $delivery->message, action: $delivery->action);
		$run->retryPolicy = $this->resolveRetryPolicy(subscriptionData: $delivery->subscriptionData);

		if ($this->resolveMappingTargets(run: $run) === false
			|| $this->mappingDispatchAvailable(message: $delivery->message) === false
			|| $this->resolveMappingSubmission(run: $run) === false
		) {
			return false;
		}

		$callLog = $this->callMappedSubmission(run: $run);
		if ($callLog === null) {
			return false;
		}

		$statusCode = (int)($callLog->getObject()['statusCode'] ?? 0);
		if ($statusCode >= 200 && $statusCode < 300) {
			$this->recordDeliverySuccess(message: $delivery->message);
			return true;
		}

		$this->recordFailure(
			message: $delivery->message,
			error: 'Mapping action call failed with status code: ' . $statusCode,
			statusCode: $statusCode,
			retryAfter: null,
			retryPolicy: $run->retryPolicy
		);
		return false;
	}//end dispatchMappingAction()

	/**
	 * Resolve the mapping and the source a mapping action names.
	 *
	 * An unresolvable mappingId or sourceId is retryable: the Mapping or Source
	 * may be created or corrected later, the same treatment as an unresolvable
	 * synchronizationId, jobId or notificaties sourceId (design.md Decision 4).
	 *
	 * @param MappingActionDispatch $run The dispatch; its mapping and source are set.
	 *
	 * @return bool True when both resolved, false after recording a failure.
	 *
	 * @spec openspec/specs/nextcloud-forms-connector/spec.md#requirement-outbound-submission-to-call-mapping-dispatch-req-004
	 */
	private function resolveMappingTargets(MappingActionDispatch $run): bool {
		$mappingId = (string)($run->action['mappingId'] ?? '');
		$sourceId = (string)($run->action['sourceId'] ?? '');

		if ($mappingId !== '') {
			$run->mapping = $this->findMappingActionObject(id: $mappingId, schema: 'mapping');
		}

		if ($sourceId !== '') {
			$run->source = $this->findMappingActionObject(id: $sourceId, schema: 'source');
		}

		if ($run->mapping !== null && $run->source !== null) {
			return true;
		}

		$this->recordFailure(
			message: $run->message,
			error: 'mapping or source not found',
			statusCode: null,
			retryAfter: null,
			retryPolicy: $run->retryPolicy
		);
		return false;
	}//end resolveMappingTargets()

	/**
	 * Whether a mapping action can run in this deployment.
	 *
	 * Without the Forms adapter, the answer resolver or the mapping service, or
	 * with Forms disabled (REQ-001 scenario 3), this is a configuration error
	 * (retryCount stays 0), never a Forms HTTP call.
	 *
	 * @param ObjectEntity $message The message being dispatched.
	 *
	 * @return bool True when it can run, false after recording a configuration error.
	 *
	 * @spec openspec/specs/nextcloud-forms-connector/spec.md#requirement-outbound-submission-to-call-mapping-dispatch-req-004
	 */
	private function mappingDispatchAvailable(ObjectEntity $message): bool {
		if ($this->formsSyncAdapter === null || $this->formsAnswerResolver === null || $this->mappingService === null) {
			$this->recordConfigurationError(
				message: $message,
				error: "The Nextcloud Forms adapter is not available for action.kind='mapping' dispatch."
			);
			return false;
		}

		try {
			$this->formsSyncAdapter->assertEnabled();
		} catch (FormsFeatureDisabledException $exception) {
			$this->recordConfigurationError(message: $message, error: $exception->getMessage());
			return false;
		}

		return true;
	}//end mappingDispatchAvailable()

	/**
	 * Read the Forms form and submission ids from the message's event.
	 *
	 * The UUID FK `event` is read, falling back to the legacy integer `eventId`
	 * column so a pre-existing row still resolves. A missing event is retryable;
	 * an event without a formId or submission id (a non-Forms event type, design.md
	 * Decision 4) is a configuration error, since it will never succeed.
	 *
	 * @param MappingActionDispatch $run The dispatch; its form and submission ids are set.
	 *
	 * @return bool True when both ids are known, false after recording the failure.
	 *
	 * @spec openspec/specs/nextcloud-forms-connector/spec.md#requirement-outbound-submission-to-call-mapping-dispatch-req-004
	 */
	private function resolveMappingSubmission(MappingActionDispatch $run): bool {
		$messageData = $run->message->getObject();
		$event = $this->findNotificationsEvent(
			eventId: ($messageData['event'] ?? $messageData['eventId'] ?? null)
		);
		if ($event === null) {
			$this->recordFailure(
				message: $run->message,
				error: 'event not found',
				statusCode: null,
				retryAfter: null,
				retryPolicy: $run->retryPolicy
			);
			return false;
		}

		$eventData = (array)(($event->getObject()['data'] ?? []));
		$run->formId = (int)($eventData['formId'] ?? 0);
		$run->submissionId = (int)($eventData['submission']['id'] ?? 0);

		if ($run->formId <= 0 || $run->submissionId <= 0) {
			$this->recordConfigurationError(
				message: $run->message,
				error: "action.kind='mapping' requires event.data.formId and event.data.submission.id (non-Forms event?)"
			);
			return false;
		}

		return true;
	}//end resolveMappingSubmission()

	/**
	 * Fetch the submission and its form, resolve the answers, map them and send the result.
	 *
	 * Any resolution, mapping or call failure (including an ambiguous question-text
	 * FormsConfigException, REQ-004 scenario 2) is a standard retryable failure: a
	 * data-shape problem in one submission does not misconfigure the subscription.
	 *
	 * @param MappingActionDispatch $run The resolved dispatch.
	 *
	 * @return ObjectEntity|null The call log, or null after recording a failure.
	 *
	 * @spec openspec/specs/nextcloud-forms-connector/spec.md#requirement-outbound-submission-to-call-mapping-dispatch-req-004
	 */
	private function callMappedSubmission(MappingActionDispatch $run): ?ObjectEntity {
		try {
			$submission = $this->formsSyncAdapter->fetchSubmission(source: $run->source, formId: $run->formId, submissionId: $run->submissionId);
			$form = $this->formsSyncAdapter->fetchForm(source: $run->source, formId: $run->formId);

			$resolvedAnswers = $this->resolveMappingAnswers(
				questions: $form['questions'],
				answers: $submission['answers']
			);

			$mappedResult = $this->mappingService->executeMapping(mapping: $run->mapping, input: $resolvedAnswers);

			return $this->callService->call(
				source: $run->source,
				endpoint: (string)($run->action['endpoint'] ?? ''),
				method: (string)($run->action['method'] ?? 'POST'),
				config: ActionDelivery::callConfig(message: $run->message, config: ['json' => $mappedResult])
			);
		} catch (\Throwable $exception) {
			$this->logger->error(
				'Failed to dispatch mapping action for event message: ' . $exception->getMessage(),
				[
					'exception' => $exception,
					// NOT 'message': Nextcloud's logger treats a `message`
					// key in the CONTEXT as the log message itself, so an
					// array here makes OC\Log::getLogLevel() receive an
					// array and throw — the error handler fatals, turning a
					// handled delivery failure into an uncaught TypeError.
					'eventMessage' => $run->message->jsonSerialize(),
				]
			);
			$this->recordFailure(
				message: $run->message,
				error: $exception->getMessage(),
				statusCode: null,
				retryAfter: null,
				retryPolicy: $run->retryPolicy
			);
			return null;
		}//end try
	}//end callMappedSubmission()

	/**
	 * Dispatch an `action.kind = 'broker'` message: hand the CloudEvent to
	 * the named broker transport in place of an HTTP POST.
	 *
	 * Success and failure bookkeeping is identical to {@see deliverMessage}'s
	 * (REQ-002), so a broker publish is subject to the same retry, backoff,
	 * dead-letter and replay machinery as a webhook delivery.
	 *
	 * The connection settings come off `protocolSettings.broker` rather than
	 * off the action, because `protocolSettings` is the block already stripped
	 * from every rendered read. A broker password on the action would be
	 * returned by the subscriptions API to anyone who can list them.
	 *
	 * @param ActionDelivery $delivery The message being dispatched, the owning subscription's OR object array,
	 *                                 the resolved `action` block and the active trace.
	 *
	 * @return boolean True when the broker took the message and routed it.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-must-support-a-broker-kind-req-013
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-broker-that-accepted-a-message-it-delivered-to-nobody-is-a-failure-req-014
	 */
	private function dispatchBrokerAction(ActionDelivery $delivery): bool {
		$brokerId = trim((string)($delivery->action['brokerId'] ?? ''));
		if ($brokerId === '') {
			$this->recordConfigurationError(
				message: $delivery->message,
				error: "action.brokerId is required for action.kind='broker'"
			);
			return false;
		}

		$resolved = $this->resolveBrokerTransport(delivery: $delivery, brokerId: $brokerId);
		if ($resolved === null) {
			return false;
		}

		[$transport, $configuration] = $resolved;

		return $this->publishToBroker(delivery: $delivery, brokerId: $brokerId, transport: $transport, configuration: $configuration);
	}//end dispatchBrokerAction()

	/**
	 * The CloudEvent payload of a broker delivery's message.
	 *
	 * @param ActionDelivery $delivery The delivery.
	 *
	 * @return array The CloudEvent, empty when the payload is not an array.
	 */
	private function brokerCloudEvent(ActionDelivery $delivery): array {
		$messageData = $delivery->message->getObject();
		$cloudEvent = ($messageData['payload'] ?? []);
		if (is_array($cloudEvent) === false) {
			return [];
		}

		return $cloudEvent;
	}//end brokerCloudEvent()

	/**
	 * Publish a delivery's CloudEvent through a resolved broker transport and settle the outcome.
	 *
	 * @param ActionDelivery $delivery The delivery.
	 * @param string $brokerId The broker id.
	 * @param mixed $transport The broker transport.
	 * @param mixed $configuration The transport configuration.
	 *
	 * @return bool True when the broker accepted the publication.
	 */
	private function publishToBroker(ActionDelivery $delivery, string $brokerId, mixed $transport, mixed $configuration): bool {
		$publication = $this->brokerPublication(
			cloudEvent: $this->brokerCloudEvent(delivery: $delivery),
			subscriptionData: $delivery->subscriptionData,
			action: $delivery->action
		);
		$startedAt = microtime(true);
		try {
			$result = $transport->publish(publication: $publication, configuration: $configuration);
		} catch (\Throwable $exception) {
			$this->traceBrokerPublish(
				delivery: $delivery,
				brokerId: $brokerId,
				publication: $publication,
				status: 'error',
				output: ['error' => $exception->getMessage()],
				startedAt: $startedAt
			);
			return $this->failActionRun(delivery: $delivery, exception: $exception);
		}

		$this->traceBrokerPublish(
			delivery: $delivery,
			brokerId: $brokerId,
			publication: $publication,
			status: $this->publishTraceStatus(result: $result),
			output: [
				'status' => $result->getStatus(),
				'statusCode' => $result->getStatusCode(),
				'reference' => $result->getReference(),
				'detail' => $result->getDetail(),
			],
			startedAt: $startedAt
		);

		if ($result->isPublished() === true) {
			$this->recordDeliverySuccess(message: $delivery->message);
			return true;
		}

		// REQ-014. A refusal here includes the two answers that look like a
		// success: RabbitMQ routing to no queue under a 200, and a Kafka
		// per-record error_code under a 200. Both retry.
		$this->recordFailure(
			message: $delivery->message,
			error: 'Broker publish refused: ' . (string)$result->getDetail(),
			statusCode: $result->getStatusCode(),
			retryAfter: null,
			retryPolicy: $this->resolveRetryPolicy(subscriptionData: $delivery->subscriptionData)
		);
		return false;
	}//end publishToBroker()

	/**
	 * Load the broker transport and its connection settings, recording a configuration error when either cannot be had.
	 *
	 * @param ActionDelivery $delivery The message being dispatched.
	 * @param string         $brokerId The broker id of the action.
	 *
	 * @return array|null The transport and the configuration, or null after a configuration error was recorded.
	 */
	private function resolveBrokerTransport(ActionDelivery $delivery, string $brokerId): ?array {
		if ($this->brokerRegistry === null) {
			// No registry wired at all: this dispatch kind cannot run in this
			// deployment. A configuration problem, not a transient one.
			$this->recordConfigurationError(
				message: $delivery->message,
				error: "No broker transport registry is available for action.kind='broker' dispatch."
			);
			return null;
		}

		try {
			$transport = $this->brokerRegistry->get($brokerId);
		} catch (BrokerTransportException $exception) {
			// A brokerId nothing answers to will not start answering on a
			// retry, so it fails once outside the retry loop, the same
			// treatment an unrecognised action.kind gets.
			$this->recordConfigurationError(message: $delivery->message, error: $exception->getMessage());
			return null;
		}

		try {
			$configuration = $this->brokerSettings(brokerId: $brokerId, subscriptionData: $delivery->subscriptionData);
		} catch (BrokeredCallConfigurationException $exception) {
			// A credential reference that does not resolve will not resolve on a
			// retry either (REQ-EBSC-003): it fails once, like an unknown broker id.
			$this->recordConfigurationError(message: $delivery->message, error: $exception->getMessage());
			return null;
		}

		return [$transport, $configuration];
	}//end resolveBrokerTransport()

	/**
	 * The trace status of a broker publication.
	 *
	 * @param BrokerResult $result The publication result.
	 *
	 * @return string `success` when published, otherwise `error`.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-broker-dispatch-leaves-a-redacted-trace-step-req-ebsc-005
	 */
	private function publishTraceStatus(BrokerResult $result): string {
		if ($result->isPublished() === true) {
			return 'success';
		}

		return 'error';
	}//end publishTraceStatus()

	/**
	 * Records a broker publish as a redacted `call` step on the delivery's trace, if it has one.
	 *
	 * The broker is a trusted processor (Ruben, 8 Dec 2026, #2141): it gets the
	 * CloudEvent as is. The trace keeps where it went and how it was answered,
	 * never the event's `data`, so the step can be answered for without copying
	 * personal data into the trace.
	 *
	 * @param ActionDelivery    $delivery    The message being dispatched and its trace.
	 * @param string            $brokerId    The broker the message was handed to.
	 * @param BrokerPublication $publication The publication that was sent.
	 * @param string            $status      success or error.
	 * @param array             $output      The broker's answer, or the error.
	 * @param float             $startedAt   microtime(true) before the publish.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-broker-dispatch-leaves-a-redacted-trace-step-req-ebsc-005
	 */
	private function traceBrokerPublish(
		ActionDelivery $delivery,
		string $brokerId,
		BrokerPublication $publication,
		string $status,
		array $output,
		float $startedAt
	): void {
		if ($delivery->trace === null) {
			return;
		}

		$cloudEvent = $publication->getCloudEvent();
		$registry = new SensitiveFieldRegistry();
		$delivery->trace->addStep(
			type: 'call',
			name: ($delivery->subscriptionData['name'] ?? $brokerId),
			status: $status,
			detail: [
				'timing' => null,
				// The routing key is an address, not a secret; the registry masks
				// every name ending in "key", so it joins after the redaction.
				'input' => $registry->redactArray(
					data: [
						'brokerId' => $brokerId,
						'topic' => $publication->getTopic(),
						'contentMode' => $publication->getContentMode(),
						'eventId' => $publication->getEventId(),
						'eventType' => ($cloudEvent['type'] ?? null),
						'eventSource' => ($cloudEvent['source'] ?? null),
						'headers' => $publication->getHeaders(),
					]
				) + ['routingKey' => $publication->getRoutingKey()],
				'output' => $registry->redactArray(data: $output),
				'startedAtMicrotime' => $startedAt,
				'finishedAtMicrotime' => microtime(true),
			],
		);
	}//end traceBrokerPublish()

	/**
	 * Build the publication one broker dispatch sends.
	 *
	 * @param array $cloudEvent The message's CloudEvent payload.
	 * @param array $subscriptionData The owning subscription's OR object array.
	 * @param array $action The resolved `action` block.
	 *
	 * @return BrokerPublication The publication.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-must-support-a-broker-kind-req-013
	 */
	private function brokerPublication(array $cloudEvent, array $subscriptionData, array $action): BrokerPublication {
		$contentMode = trim((string)($action['contentMode'] ?? ''));
		if ($contentMode === '') {
			$contentMode = CloudEventHttpBindingInterface::MODE_STRUCTURED;
		}

		$orderingKey = trim((string)($action['orderingKey'] ?? ''));
		if ($orderingKey === '') {
			$orderingKey = null;
		}

		$headers = ($subscriptionData['protocolSettings']['headers'] ?? []);
		if (is_array($headers) === false) {
			$headers = [];
		}

		return new BrokerPublication(
			cloudEvent: $cloudEvent,
			topic: trim((string)($action['topic'] ?? '')),
			routingKey: trim((string)($action['routingKey'] ?? '')),
			contentMode: $contentMode,
			orderingKey: $orderingKey,
			headers: $headers
		);

	}//end brokerPublication()

	/**
	 * The broker connection settings off a subscription, its credential reference resolved.
	 *
	 * @param string $brokerId The broker the subscription publishes through.
	 * @param array $subscriptionData The owning subscription's OR object array.
	 *
	 * @return array The settings, empty when the subscription configures none.
	 *
	 * @throws BrokeredCallConfigurationException When the credential reference cannot be resolved.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-an-unconfigured-broker-refuses-rather-than-reporting-success-req-016
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-broker-credentials-are-a-credential-reference-resolved-at-publish-req-ebsc-003
	 */
	private function brokerSettings(string $brokerId, array $subscriptionData): array {
		$settings = ($subscriptionData['protocolSettings']['broker'] ?? []);
		if (is_array($settings) === false) {
			return [];
		}

		if ($this->brokerCredentials === null) {
			return $settings;
		}

		return $this->brokerCredentials->resolve(brokerId: $brokerId, settings: $settings);

	}//end brokerSettings()

	/**
	 * Resolve every answer in a form's `questions` list, keyed BOTH by
	 * numeric question id (string-cast) and by question TEXT, so a `Mapping`
	 * can reference either style. Text keys are resolved via
	 * {@see FormsAnswerResolver}'s own text-resolution path, which throws
	 * `FormsConfigException` when two-or-more questions share that exact
	 * text (REQ-003) — surfaced to the caller as a standard dispatch failure
	 * (REQ-004 scenario 2), never silently picking one.
	 *
	 * @param array $questions The form's fetched `questions` (FormsClientInterface::getForm()).
	 * @param array $answers The submission's fetched `answers` (FormsClientInterface::getSubmission()).
	 *
	 * @return array<string, mixed> `{"<id>": value, "<text>": value, ...}`, the `$input`
	 *                              passed to `MappingService::executeMapping()`.
	 *
	 * @throws \OCA\Integriq\Exception\FormsConfigException When a question text is ambiguous.
	 *
	 * @spec openspec/specs/nextcloud-forms-connector/spec.md#requirement-answer-by-question-resolution-and-type-coercion-req-003
	 * @spec openspec/specs/nextcloud-forms-connector/spec.md#requirement-outbound-submission-to-call-mapping-dispatch-req-004
	 */
	private function resolveMappingAnswers(array $questions, array $answers): array {
		$resolved = [];

		foreach ($questions as $question) {
			if (is_array($question) === false) {
				continue;
			}

			$id = (int)($question['id'] ?? 0);
			if ($id <= 0) {
				continue;
			}

			$resolved[(string)$id] = $this->formsAnswerResolver->resolve(
				questions: $questions,
				answers: $answers,
				questionRef: $id
			);
		}

		$seenTexts = [];
		foreach ($questions as $question) {
			if (is_array($question) === false) {
				continue;
			}

			$text = (string)($question['text'] ?? '');
			if ($text === '' || in_array($text, $seenTexts, true) === true) {
				continue;
			}

			$seenTexts[] = $text;
			$resolved[$text] = $this->formsAnswerResolver->resolve(
				questions: $questions,
				answers: $answers,
				questionRef: $text
			);
		}

		return $resolved;
	}//end resolveMappingAnswers()

	/**
	 * Resolve a `mapping`/`source` action reference by id, tolerating a
	 * missing/invalid/unresolvable id — the generic counterpart to
	 * {@see findNotificatiesSource} for `action.kind = 'mapping'`'s two id
	 * references.
	 *
	 * @param string $id The OR object id/uuid to resolve.
	 * @param string $schema The OpenRegister schema slug (`'mapping'` or `'source'`).
	 *
	 * @return ObjectEntity|null The resolved object, or null when not found.
	 *
	 * @spec openspec/specs/nextcloud-forms-connector/spec.md#requirement-outbound-submission-to-call-mapping-dispatch-req-004
	 */
	private function findMappingActionObject(string $id, string $schema): ?ObjectEntity {
		if ($id === '') {
			return null;
		}

		try {
			// System context (ocon#147): with `$schema = 'source'` the resolved
			// object is handed to FormsOcsClient and CallService::call(), both of
			// which authenticate from the entity they are given. See
			// findNotificatiesSource() — a rendered read would strip the Source's
			// `writeOnly` credential fields and the outbound call would go out
			// unauthenticated.
			return $this->objectService->find(
				id: $id,
				options: new ObjectFindOptions(register: 'integriq', schema: $schema),
				_rbac: false,
				_multitenancy: false
			);
		} catch (\Throwable $exception) {
			return null;
		}

	}//end findMappingActionObject()

	/**
	 * Persist a non-webhook delivery success (`action.kind = 'synchronization'`
	 * or `'job'`) using the same success-path fields {@see deliverMessage} sets
	 * on a 2xx HTTP response, minus the HTTP-specific `deliveryResponse` block.
	 *
	 * @param ObjectEntity $message The message that was successfully dispatched.
	 *
	 * @return void
	 *
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-must-support-webhook-synchronization-or-job-kinds-req-008
	 */
	private function recordDeliverySuccess(ObjectEntity $message): void {
		$now = (new DateTime())->format('c');
		$messageData = $this->concludeAttempt(message: $message, now: $now, fields: ['status' => 'delivered', 'deliveredAt' => $now], error: null);

		$this->dispatchDeliveryConcluded(
			message: $message,
			messageData: $messageData,
			status: DeliveryConcludedEvent::STATUS_DELIVERED,
			concludedAt: $now
		);

	}//end recordDeliverySuccess()

	/**
	 * Dispatch the terminal {@see DeliveryConcludedEvent} for a
	 * provenance-carrying delivery message (ADR-041 seam).
	 *
	 * Gated to messages whose originating event was ingested through
	 * {@see ingestDeliveryRequest} — the `data.delivery.sourceApp` +
	 * `correlationId` provenance block is the gate, so ordinary CloudEvent
	 * traffic never produces a concluded event. Dispatch failures are logged
	 * and swallowed: the message's own status record is the source of truth
	 * and must not be rolled back by a consumer-side listener error.
	 *
	 * @param ObjectEntity $message The event_message row that reached a terminal state.
	 * @param array<string, mixed> $messageData The message's persisted data (post-transition).
	 * @param string $status Terminal status: {@see DeliveryConcludedEvent::STATUS_DELIVERED}
	 *                       or {@see DeliveryConcludedEvent::STATUS_ABANDONED}.
	 * @param string $concludedAt ISO 8601 timestamp of the terminal transition.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-12-absorb-dossiq-deliveries/specs/delivery-intake/spec.md
	 */
	private function dispatchDeliveryConcluded(
		ObjectEntity $message,
		array $messageData,
		string $status,
		string $concludedAt,
	): void {
		if ($this->eventDispatcher === null) {
			return;
		}

		$payload = (array)($messageData['payload'] ?? []);
		$data = (array)($payload['data'] ?? []);
		$delivery = (array)($data['delivery'] ?? []);
		$sourceApp = (string)($delivery['sourceApp'] ?? '');
		$correlationId = (string)($delivery['correlationId'] ?? '');
		if ($sourceApp === '' || $correlationId === '') {
			// Not an ADR-041 delivery request — nothing to conclude.
			return;
		}

		$error = null;
		if (isset($messageData['error']) === true && (string)$messageData['error'] !== '') {
			$error = (string)$messageData['error'];
		}

		try {
			$this->eventDispatcher->dispatchTyped(
				new DeliveryConcludedEvent(
					sourceApp: $sourceApp,
					correlationId: $correlationId,
					subjectId: (string)($delivery['subjectId'] ?? ''),
					channel: (string)($delivery['channel'] ?? ''),
					status: $status,
					eventId: (string)($messageData['event'] ?? ''),
					messageId: (string)$message->getUuid(),
					attempts: count((array)($messageData['attempts'] ?? [])),
					error: $error,
					concludedAt: $concludedAt,
				)
			);
		} catch (\Throwable $e) {
			$this->logger->error(
				'DeliveryConcludedEvent dispatch failed: ' . $e->getMessage(),
				[
					'exception' => $e,
					'messageId' => $message->getUuid(),
					'sourceApp' => $sourceApp,
				]
			);
		}//end try
	}//end dispatchDeliveryConcluded()

	/**
	 * Persist a configuration-error failure (e.g. an unrecognised
	 * `action.kind`): `status='failed'` with a descriptive error, WITHOUT
	 * incrementing `retryCount` — a config error will not self-resolve on
	 * retry, so it must not count toward the subscription's retry budget,
	 * yet still surfaces in the dead-letter view for an operator to fix.
	 *
	 * @param ObjectEntity $message The message that failed configuration resolution.
	 * @param string $error The human-readable failure reason.
	 *
	 * @return void
	 *
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-must-support-webhook-synchronization-or-job-kinds-req-008
	 */
	private function recordConfigurationError(ObjectEntity $message, string $error): void {
		$now = (new DateTime())->format('c');
		$this->concludeAttempt(message: $message, now: $now, fields: ['status' => 'failed', 'error' => $error], error: $error);

	}//end recordConfigurationError()

	/**
	 * Replay a dead-lettered message back into the delivery machine.
	 *
	 * Resets a `failed`/`abandoned` message to `pending`, clears its retry
	 * counter, schedules an immediate next attempt, preserves the existing
	 * `attempts[]` history, stamps the acting operator, and triggers one
	 * immediate delivery attempt using the message's resolved `action.kind`
	 * (webhook/synchronization/job — REQ-008). The message then re-enters the
	 * standard retry/backoff/abandon machine.
	 *
	 * @param string $id The message UUID.
	 * @param string $actorUid The acting operator's user id.
	 *
	 * @return ObjectEntity The updated message.
	 *
	 * @throws \OCP\AppFramework\Db\DoesNotExistException When the message does not exist.
	 * @throws InvalidMessageStateException When the message is not in a replayable state.
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/changes/archive/2026-06-14-openconnector-dead-letter-replay/tasks.md#task-2
	 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-audited-replay-returning-the-message-to-the-delivery-machine-req-dlr-003
	 */
	public function replayMessage(string $id, string $actorUid): ObjectEntity {
		$message = $this->objectService->find(
			id: $id,
			options: new ObjectFindOptions(register: 'integriq', schema: 'event_message'),
			_rbac: false
		);
		$messageData = $message->getObject();
		$status = ($messageData['status'] ?? '');

		if (in_array($status, ['failed', 'abandoned'], true) === false) {
			throw new InvalidMessageStateException(
				message: 'Cannot replay a message in state "' . $status . '"; only failed or abandoned messages are replayable.'
			);
		}

		$now = (new DateTime())->format('c');

		$messageData['status'] = 'pending';
		$messageData['retryCount'] = 0;
		$messageData['nextAttempt'] = $now;
		$messageData['replayedBy'] = $actorUid;
		$messageData['replayedAt'] = $now;
		// Attempts[] is deliberately preserved across the replay campaign.
		$saved = $this->objectService->saveObject(
			object: $messageData,
			options: RegisterSave::options(register: 'integriq', schema: 'event_message', uuid: $message->getUuid()),
			_rbac: false
		);

		// Re-enter the delivery machine immediately, through the SAME action
		// kind that originally ran/failed (dead-letter-replay REQ-DLR-003) —
		// deliverMessage for webhook (unchanged), synchronize()/executeJob()
		// for synchronization/job.
		$this->attemptDelivery(message: $saved);

		return $this->objectService->find(
			id: $message->getUuid(),
			options: new ObjectFindOptions(register: 'integriq', schema: 'event_message'),
			_rbac: false
		);

	}//end replayMessage()

	/**
	 * Dry-run preview for an `execution-trace` replay of a `webhook`-kind
	 * message: resolve the outbound request (URL, method, headers) that
	 * WOULD be dispatched, WITHOUT invoking the network call. Used only by
	 * `ExecutionTraceService::replay()` — never by the normal delivery
	 * machine, which always dispatches for real (`deliverMessage()`).
	 *
	 * @param ObjectEntity $message The message that would be (re)delivered.
	 *
	 * @return array{url: string, method: string, headers: array} The resolved, redacted request.
	 *
	 * @spec openspec/specs/execution-trace/spec.md#requirement-dry-run-replay-performs-no-writes-req-005
	 */
	public function previewWebhookDelivery(ObjectEntity $message): array {
		$messageData = $message->getObject();
		$subscriptionId = ($messageData['subscription'] ?? null);

		$headers = ['Content-Type' => 'application/cloudevents+json'];
		$sink = '';

		if ($subscriptionId !== null) {
			$subscription = $this->objectService->find(
				id: $subscriptionId,
				options: new ObjectFindOptions(register: 'integriq', schema: 'event_subscription')
			);

			if ($subscription !== null) {
				$subscriptionData = $subscription->getObject();
				$sink = (string)($subscriptionData['sink'] ?? '');
				$headers = [
					'Content-Type' => 'application/cloudevents+json',
					...($subscriptionData['protocolSettings']['headers'] ?? []),
				];

				$signingSecret = ($subscriptionData['protocolSettings']['signingSecret'] ?? null);
				if ($signingSecret !== null && $signingSecret !== '') {
					// Signature presence is meaningful for a preview even
					// though the value itself is never resolvable without
					// dispatching for real; redacted below regardless.
					$headers['X-OpenConnector-Signature'] = '***REDACTED***';
					$headers['X-OpenConnector-Event-Id'] = $message->getUuid();
				}
			}
		}//end if

		$sensitiveFieldRegistry = new SensitiveFieldRegistry();

		return [
			'url' => $sink,
			'method' => 'POST',
			'headers' => $sensitiveFieldRegistry->redactHeaders(headers: $headers),
		];

	}//end previewWebhookDelivery()

	/**
	 * Discard a dead-lettered message into the terminal `discarded` state.
	 *
	 * Marks a `failed`/`abandoned` message `discarded` with an operator audit
	 * stamp. Discarded messages are never swept and never hard-deleted; they
	 * remain queryable for audit.
	 *
	 * @param string $id The message UUID.
	 * @param string $actorUid The acting operator's user id.
	 *
	 * @return ObjectEntity The updated message.
	 *
	 * @throws \OCP\AppFramework\Db\DoesNotExistException When the message does not exist.
	 * @throws InvalidMessageStateException When the message is not in a discardable state.
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/changes/archive/2026-06-14-openconnector-dead-letter-replay/tasks.md#task-2
	 */
	public function discardMessage(string $id, string $actorUid): ObjectEntity {
		$message = $this->objectService->find(
			id: $id,
			options: new ObjectFindOptions(register: 'integriq', schema: 'event_message'),
			_rbac: false
		);
		$messageData = $message->getObject();
		$status = ($messageData['status'] ?? '');

		if (in_array($status, ['failed', 'abandoned'], true) === false) {
			throw new InvalidMessageStateException(
				message: 'Cannot discard a message in state "' . $status . '"; only failed or abandoned messages are discardable.'
			);
		}

		$now = (new DateTime())->format('c');

		$messageData['status'] = 'discarded';
		$messageData['nextAttempt'] = null;
		$messageData['discardedBy'] = $actorUid;
		$messageData['discardedAt'] = $now;

		return $this->objectService->saveObject(
			object: $messageData,
			options: RegisterSave::options(register: 'integriq', schema: 'event_message', uuid: $message->getUuid()),
			_rbac: false
		);

	}//end discardMessage()

	/**
	 * The retry ceiling that actually applies to one message.
	 *
	 * Resolved from the message's own subscription, so this sweep agrees with
	 * {@see recordFailure()} about when a message is exhausted. A subscription
	 * that cannot be resolved (deleted, or the message carries no
	 * `subscriptionId`) yields the class default rather than zero — refusing to
	 * retry a message merely because its subscription is gone would strand it.
	 *
	 * @param array<string,mixed> $messageData The message's stored object.
	 *
	 * @return int The applicable maxRetries.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-retry-backoff-policy-must-be-independently-configurable-req-009
	 */
	private function maxRetriesForMessage(array $messageData): int {
		$subscriptionId = ($messageData['subscription'] ?? null);
		if ($subscriptionId === null) {
			return self::DEFAULT_MAX_RETRIES;
		}

		try {
			// `$subscriptionId` holds the message's `subscription` uuid FK; the
			// `(string)` cast is defensive (find() signs for a string $id).
			$subscription = $this->objectService->find(
				id: (string)$subscriptionId,
				options: new ObjectFindOptions(register: 'integriq', schema: 'event_subscription', render: false),
				_rbac: false,
				_multitenancy: false
			);
		} catch (\Throwable $e) {
			return self::DEFAULT_MAX_RETRIES;
		}

		if (($subscription instanceof ObjectEntity) === false) {
			return self::DEFAULT_MAX_RETRIES;
		}

		return (int)$this->resolveRetryPolicy(subscriptionData: $subscription->getObject())['maxRetries'];
	}//end maxRetriesForMessage()

	/**
	 * Dead-letter a message this sweep will never retry again.
	 *
	 * Without this an exhausted message stayed `failed` for ever: the sweep's
	 * query selects `pending` and `failed`, so every pass re-loaded it, skipped
	 * it, and moved on — work that grows with the number of dead messages and
	 * achieves nothing, while the message never reaches a terminal state an
	 * operator can filter on.
	 *
	 * @param ObjectEntity $message The message to abandon.
	 * @param array<string,mixed> $messageData Its stored object.
	 * @param int $limit The ceiling it exhausted.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md
	 */
	private function abandonExhausted(ObjectEntity $message, array $messageData, int $limit): void {
		$messageData['status'] = 'abandoned';
		$messageData['nextAttempt'] = null;

		try {
			$message->setObject($messageData);
			$this->objectService->saveObject(
				object: $messageData,
				options: RegisterSave::options(register: 'integriq', schema: 'event_message', uuid: $message->getUuid()),
				_rbac: false
			);
			$this->logger->warning(
				'Abandoned event message "' . $message->getUuid() . '" after exhausting ' . $limit
				. ' delivery attempts; it is now dead-lettered and can be replayed.'
			);
		} catch (\Throwable $e) {
			// Never let a bookkeeping failure abort the sweep — the remaining
			// messages still deserve their attempt.
			$this->logger->error(
				'Could not abandon exhausted event message "' . $message->getUuid() . '": ' . $e->getMessage()
			);
		}

	}//end abandonExhausted()

	/**
	 * Process pending message retries.
	 *
	 * `$maxRetries` is a FLOOR, not a ceiling. The terminal `abandoned` decision
	 * belongs to {@see recordFailure}, which uses the subscription's own
	 * `retryPolicy.maxRetries`; this sweep takes whichever of the two is higher
	 * so it can never stop retrying a message its own policy still considers
	 * live.
	 *
	 * The previous behaviour treated it as a hard cap, which was right for a
	 * subscription setting `maxRetries=3` (recordFailure abandons first, at 3)
	 * and wrong for one setting `maxRetries=10`: at 5 this sweep stopped
	 * retrying, while recordFailure never abandoned because 10 was not reached.
	 * Such a message sat in `failed` permanently — never retried, never
	 * dead-lettered — and was re-loaded and re-skipped on every pass, so the
	 * sweep's cost grew with the number of dead messages while achieving
	 * nothing. A message that genuinely exhausts its ceiling here is now
	 * abandoned rather than skipped.
	 *
	 * @param integer $maxRetries Lower bound on the per-message retry ceiling.
	 *
	 * @return integer Number of successfully delivered messages.
	 *
	 * @spec openspec/changes/archive/2026-06-14-openconnector-event-retry-hardening/tasks.md#task-3
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-push-delivery-with-status-tracking-and-retry-sweep-req-002
	 */
	public function processRetries(int $maxRetries = self::DEFAULT_MAX_RETRIES): int {
		// Terminal states (delivered, abandoned, discarded) are never selected.
		// Both 'pending' (crash-stranded or never-attempted) and 'failed'
		// messages are eligible.
		$matches = $this->objectService->findAll(
			config: [
				'filters' => [
					'register' => 'integriq',
					'schema' => 'event_message',
					'status' => ['pending', 'failed'],
				],
			],
			_rbac: false
		);
		$messages = ($matches['results'] ?? $matches);
		$successCount = 0;
		$now = time();

		foreach ($messages as $message) {
			$messageData = $message->getObject();
			$status = ($messageData['status'] ?? '');
			if (in_array($status, ['pending', 'failed'], true) === false) {
				continue;
			}

			// The abandon decision belongs to recordFailure(), which resolves the
			// SUBSCRIPTION's retryPolicy.maxRetries. Second-guessing it here with
			// a caller-supplied cap strands messages: a subscription allowing 10
			// retries produces a message that this sweep stops retrying at the
			// default 5, while recordFailure never abandons it because its own
			// policy is not exhausted. The message then sits in `failed` for
			// good — never retried, never dead-lettered — and is re-loaded and
			// re-skipped on every pass of this cron, forever.
			//
			// So the cap here is only a backstop against a message whose policy
			// cannot be resolved at all, and it uses the same constant the rest
			// of the class does rather than a second, different literal.
			$retryCount = (int)($messageData['retryCount'] ?? 0);
			$limit = max($maxRetries, $this->maxRetriesForMessage(messageData: $messageData));
			if ($retryCount >= $limit) {
				$this->abandonExhausted(message: $message, messageData: $messageData, limit: $limit);
				continue;
			}

			// Honour the scheduled backoff: skip messages not yet due.
			$nextAttempt = ($messageData['nextAttempt'] ?? null);
			if ($nextAttempt !== null && $nextAttempt !== '') {
				$due = strtotime((string)$nextAttempt);
				if ($due !== false && $due > $now) {
					continue;
				}
			}

			// Action-aware: deliverMessage for webhook (unchanged), or the
			// REQ-008 synchronization/job handler for non-webhook messages.
			if ($this->attemptDelivery(message: $message) === true) {
				$successCount++;
			}
		}//end foreach

		return $successCount;
	}//end processRetries()

	/**
	 * Get events for a pull-based subscription, oldest first, one page per call.
	 *
	 * The cursor is opaque. It holds the `created` time of the last message
	 * handed out and the ids handed out at that same second, so the next page
	 * reads from that second on and skips what was already sent (#1276: a
	 * random v4 uuid compared with `>` orders nothing, and `filters.id` is a
	 * property filter that matched no row at all). A cursor this method did not
	 * write reads from the start: the consumer sees pending messages again
	 * rather than none.
	 *
	 * @param ObjectEntity $subscription The owning subscription.
	 * @param integer|null $limit Maximum number of messages to return.
	 * @param string|null $cursor Pagination cursor from the previous call.
	 *
	 * @return array{messages: ObjectEntity[], cursor: string|null}
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-pull-subscription-cursor-pagination-req-003
	 */
	public function pullEvents(ObjectEntity $subscription, ?int $limit = 100, ?string $cursor = null): array {
		$limit = max(1, ($limit ?? 100));
		$filters = [
			'register' => 'integriq',
			'schema' => 'event_message',
			'subscription' => $subscription->getUuid(),
			'status' => 'pending',
		];

		$position = self::decodePullCursor(cursor: $cursor);
		if ($position !== null) {
			$filters['created'] = ['gte' => $position['created']];
		}

		// System context: the messages were written in system context (see
		// processEvent()), so the caller's tenant scope need not include them.
		// Access is decided before this runs: EventsController::pull() requires
		// the `event.pull` action and reads only the named subscription's messages.
		$matches = $this->objectService->findAll(
			config: [
				'filters' => $filters,
				'sort' => ['created' => 'ASC'],
				'limit' => ($limit + count($position['sent'] ?? [])),
			],
			_rbac: false,
			_multitenancy: false
		);

		$sent = ($position['sent'] ?? []);
		$messages = [];
		foreach (($matches['results'] ?? $matches) as $message) {
			if (in_array($message->getUuid(), $sent, true) === true) {
				continue;
			}

			$messages[] = $message;
			if (count($messages) === $limit) {
				break;
			}
		}

		return [
			'messages' => $messages,
			'cursor' => self::encodePullCursor(messages: $messages, previous: $position),
		];

	}//end pullEvents()

	/**
	 * The cursor after a page: the last message's `created` and every id sent at that second.
	 *
	 * @param ObjectEntity[] $messages The page just handed out.
	 * @param array|null     $previous The position the page was read from.
	 *
	 * @return string|null The cursor, or null for an empty page.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-pull-subscription-cursor-pagination-req-003
	 */
	private static function encodePullCursor(array $messages, ?array $previous): ?string {
		if ($messages === []) {
			return null;
		}

		$created = (string)(end($messages)->getObject()['created'] ?? '');
		$sent = [];
		if ($previous !== null && $previous['created'] === $created) {
			$sent = $previous['sent'];
		}

		foreach ($messages as $message) {
			if ((string)($message->getObject()['created'] ?? '') === $created) {
				$sent[] = $message->getUuid();
			}
		}

		$json = (string)json_encode(['c' => $created, 's' => array_values(array_unique($sent))]);

		return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
	}//end encodePullCursor()

	/**
	 * The position a cursor names, or null for no cursor or one this app did not write.
	 *
	 * @param string|null $cursor The cursor the consumer sent back.
	 *
	 * @return array{created: string, sent: string[]}|null The position.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-pull-subscription-cursor-pagination-req-003
	 */
	private static function decodePullCursor(?string $cursor): ?array {
		if ($cursor === null || $cursor === '') {
			return null;
		}

		$encoded = strtr($cursor, '-_', '+/');
		$json = base64_decode(str_pad($encoded, (int)(ceil(strlen($encoded) / 4) * 4), '='), true);
		$data = json_decode((string)$json, true);
		if (is_array($data) === false || is_string($data['c'] ?? null) === false || $data['c'] === '' || is_array($data['s'] ?? null) === false) {
			return null;
		}

		return ['created' => $data['c'], 'sent' => array_values(array_filter($data['s'], 'is_string'))];
	}//end decodePullCursor()

	/**
	 * Construct and process an arbitrary CloudEvent.
	 *
	 * Generalises the `handleObjectCreated`/`Updated`/`Deleted` shape (build a
	 * CloudEvents-shaped `event` OR object, then fan it out via
	 * {@see processEvent}) for connectors that need to emit a domain-specific
	 * event `type` — e.g. `nl.conduction.peppol.delivery.status` — rather than
	 * one of the fixed `com.nextcloud.openregister.object.*` types.
	 *
	 * @param string $type The CloudEvents `type` attribute (e.g. `nl.conduction.peppol.delivery.status`).
	 * @param string $source The CloudEvents `source` attribute (the producing component identity).
	 * @param string|null $subject The CloudEvents `subject` attribute, or null when not applicable.
	 * @param array $data The CloudEvents `data` payload.
	 * @param string|null $userId The Nextcloud user id that produced this event, or null for system-produced.
	 *
	 * @return ObjectEntity[] The created CloudEvent messages.
	 *
	 * @throws Exception On event processing failure.
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/specs/peppol-access-point-connector/spec.md#requirement-delivery-status-cloudevents-on-every-state-change-req-004
	 */
	public function emitCloudEvent(string $type, string $source, ?string $subject, array $data, ?string $userId = null): array {
		$event = $this->objectService->saveObject(
			object: [
				'source' => $source,
				'type' => $type,
				'time' => (new DateTime())->format('c'),
				'subject' => $subject,
				'data' => $data,
				'userId' => $userId,
				// Marks this row as our own output so CloudEventListener drops it
				// even when the schema ids cannot identify it (a renamed register, or
				// the schema copied elsewhere).
				EventLoopGuard::MARKER_KEY => EventLoopGuard::MARKER_VALUE,
			],
			options: RegisterSave::options(register: 'integriq', schema: 'event'),
			_rbac: false,
			_multitenancy: false
		);

		return $this->processEvent(event: $event);
	}//end emitCloudEvent()

	/**
	 * Ingest an ADR-041 cross-app delivery request into the CloudEvents
	 * pipeline.
	 *
	 * Persists a {@see self::DELIVERY_REQUESTED_TYPE} `event` OR object whose
	 * `data.delivery` block carries the request's provenance (sourceApp,
	 * subject, channel, correlationId) and whose `data.payload` carries the
	 * caller-composed delivery payload, then fans it out via
	 * {@see processEvent} so admin-configured `event_subscription`s route it
	 * to a webhook / flow / synchronization / notificaties action with the
	 * pipeline's retry, dead-letter and replay semantics.
	 *
	 * The provenance block is what later gates the terminal
	 * {@see DeliveryConcludedEvent} dispatch in
	 * {@see dispatchDeliveryConcluded} — ordinary CloudEvent traffic carries
	 * no `data.delivery` and never produces one.
	 *
	 * The route to a Source of its own is integriq's own subscription, made the first time it is
	 * needed.
	 *
	 * @param DeliveryRequestedEvent $request The typed cross-app delivery request.
	 *
	 * A payload that names a personal `recipient` (a string, or `{address,
	 * channel}`) is asked of the opt-out list first, with the payload's
	 * `category` (default `service`). A refused delivery is stored with the
	 * decision under `data.delivery.optOut` and is not routed; the outbound
	 * log row says why. An allowed one carries the unsubscribe material in
	 * `data.payload.unsubscribe`, and in `data.payload.body` when that is text.
	 *
	 * @return array{event: ObjectEntity, messages: ObjectEntity[], refusal: array{code:string,reason:string}|null} The
	 *         persisted event, its created delivery messages, and the opt-out refusal when there was one.
	 *
	 * @throws Exception On event processing failure.
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/changes/archive/2026-11-12-absorb-dossiq-deliveries/specs/delivery-intake/spec.md
	 * @spec openspec/changes/archive/2026-10-07-opt-out-before-send/specs/outbound-opt-out-authority/spec.md#requirement-every-integriq-sender-asks-the-opt-out-list-before-it-sends-req-ooa-001
	 */
	public function ingestDeliveryRequest(DeliveryRequestedEvent $request): array {
		$run = $this->startDeliveryIngest(request: $request);
		if ($run->isRefused() === true) {
			return $this->deliveryAnswer(run: $run, refusal: $this->refuseDelivery(request: $request, optOut: $run->optOut));
		}

		if (RequestedSourceRoute::namesTarget(payload: $run->payload) === true) {
			$this->requestedSources()->ensureSubscription();
		}

		$run->messages = $this->processEvent(event: $run->event);
		$this->recordDelivery(run: $run);

		return $this->deliveryAnswer(run: $run, refusal: null);
	}//end ingestDeliveryRequest()

	/**
	 * Ask the opt-out list about a delivery request and store its CloudEvent.
	 *
	 * @param DeliveryRequestedEvent $request The typed cross-app delivery request.
	 *
	 * @return DeliveryIngestRun The run, with the decision, the stored payload and the event.
	 *
	 * @throws Exception On persistence failure.
	 */
	private function startDeliveryIngest(DeliveryRequestedEvent $request): DeliveryIngestRun {
		$run = new DeliveryIngestRun(request: $request);
		$run->payload = $request->getPayload();
		$selection = $this->resolvedRecipients(request: $request);
		if ($selection !== null) {
			// The transport receives the resolved list: standing minus suppressed plus added.
			$run->payload['recipients'] = $selection['resolved'];
		}

		$run->optOut = $this->decideDelivery(request: $request, payload: $run->payload);
		if ($run->optOut !== null && $run->optOut['decision']['send'] === true) {
			$run->payload = $run->optOut['payload'];
		}

		$run->event = $this->saveDeliveryEvent(
			request: $request,
			data: ['delivery' => $this->deliveryRecord(request: $request, optOut: $run->optOut), 'payload' => $run->payload]
		);

		return $run;

	}//end startDeliveryIngest()

	/**
	 * What ingestDeliveryRequest() answers.
	 *
	 * @param DeliveryIngestRun $run The run.
	 * @param array{code:string,reason:string}|null $refusal The opt-out refusal, or null when routed.
	 *
	 * @return array{event: ObjectEntity, messages: ObjectEntity[], refusal: array{code:string,reason:string}|null} The answer.
	 */
	private function deliveryAnswer(DeliveryIngestRun $run, ?array $refusal): array {
		return [
			'event' => $run->event,
			'messages' => $run->messages,
			'refusal' => $refusal,
		];

	}//end deliveryAnswer()

	/**
	 * The `data.delivery` block of a delivery request's CloudEvent.
	 *
	 * @param DeliveryRequestedEvent $request The request.
	 * @param array<string,mixed>|null $optOut The opt-out decision, or null when no person was named.
	 *
	 * @return array<string,mixed> The subject and routing fields, plus the opt-out decision when there was one.
	 */
	private function deliveryRecord(DeliveryRequestedEvent $request, ?array $optOut): array {
		$delivery = [
			'sourceApp' => $request->getSourceApp(),
			'subjectRegister' => $request->getSubjectRegister(),
			'subjectSchema' => $request->getSubjectSchema(),
			'subjectId' => $request->getSubjectId(),
			'subjectLabel' => $request->getSubjectLabel(),
			'deliveryKind' => $request->getDeliveryKind(),
			'channel' => $request->getChannel(),
			'correlationId' => $request->getCorrelationId(),
			'externalReference' => $request->getExternalReference(),
		];
		$selection = $request->getRecipientSelection();
		if ($selection !== null) {
			$delivery['recipientSelection'] = $this->recordedSelection(selection: $selection);
		}

		if ($optOut !== null) {
			$delivery['optOut'] = [
				'send' => $optOut['decision']['send'],
				'code' => (string)$optOut['decision']['code'],
				'reason' => (string)$optOut['decision']['reason'],
				'category' => (string)$optOut['decision']['category'],
				'recipient' => (string)$optOut['decision']['address'],
			];
		}

		return $delivery;

	}//end deliveryRecord()

	/**
	 * Store the CloudEvent of a delivery request, as integriq's own write.
	 *
	 * @param DeliveryRequestedEvent $request The request.
	 * @param array<string,mixed> $data The event's `data`: the delivery block and the payload.
	 *
	 * @return ObjectEntity The stored event.
	 *
	 * @throws Exception On persistence failure.
	 */
	private function saveDeliveryEvent(DeliveryRequestedEvent $request, array $data): ObjectEntity {
		return $this->objectService->saveObject(
			object: [
				'source' => ('/apps/' . $request->getSourceApp() . '/delivery'),
				'type' => self::DELIVERY_REQUESTED_TYPE,
				'time' => (new DateTime())->format('c'),
				'subject' => $request->getSubjectId(),
				'data' => $data,
				'userId' => $request->getUserId(),
				// Marks this row as our own output so CloudEventListener drops it
				// even when the schema ids cannot identify it (a renamed register, or
				// the schema copied elsewhere).
				EventLoopGuard::MARKER_KEY => EventLoopGuard::MARKER_VALUE,
			],
			options: RegisterSave::options(register: 'integriq', schema: 'event'),
			_rbac: false,
			_multitenancy: false
		);

	}//end saveDeliveryEvent()

	/**
	 * Keep the refusal of a delivery the opt-out list did not allow, or that no answer could be had for.
	 *
	 * @param DeliveryRequestedEvent $request The request.
	 * @param array<string,mixed> $optOut The refusing opt-out decision.
	 *
	 * @return array{code:string,reason:string} The refusal to hand back.
	 */
	private function refuseDelivery(DeliveryRequestedEvent $request, array $optOut): array {
		$this->sendGate?->recordRefusal(
			channel: $optOut['channel'],
			subjectRef: $request->getSubjectId(),
			decision: $optOut['decision'],
			options: ['sourceApp' => $request->getSourceApp(), 'correlationId' => $request->getCorrelationId()]
		);
		$this->logger->info(
			'[EventService] delivery not routed: the opt-out list refused it',
			['sourceApp' => $request->getSourceApp(), 'correlationId' => $request->getCorrelationId(), 'code' => $optOut['decision']['code']]
		);

		return ['code' => (string)$optOut['decision']['code'], 'reason' => (string)$optOut['decision']['reason']];

	}//end refuseDelivery()

	/**
	 * Keep the outbound log row of a personal delivery that was routed.
	 *
	 * @param DeliveryIngestRun $run The run, with its routed messages.
	 *
	 * @return void
	 */
	private function recordDelivery(DeliveryIngestRun $run): void {
		if ($run->optOut === null || $this->sendGate === null) {
			return;
		}

		$address = (string)$run->optOut['decision']['address'];
		$logRow  = $this->openDeliveryLogRow(run: $run, address: $address);
		if ($run->messages === []) {
			$this->sendGate->failed(uuid: $logRow, address: $address, step: 'route', reason: 'No event subscription matched this delivery.');
			return;
		}

		$this->sendGate->handedOver(uuid: $logRow, address: $address, reference: (string)$run->event->getUuid());

	}//end recordDelivery()

	/**
	 * Open the outbound log row of a routed personal delivery.
	 *
	 * @param DeliveryIngestRun $run     The run.
	 * @param string            $address The recipient key.
	 *
	 * @return string|null The row uuid, or null when it could not be written.
	 */
	private function openDeliveryLogRow(DeliveryIngestRun $run, string $address): ?string {
		return $this->sendGate->open(
			channel: $run->optOut['channel'],
			subjectRef: $run->request->getSubjectId(),
			send: [
				'subject' => $run->request->getSubjectLabel(),
				'body' => (string)($run->payload['body'] ?? ''),
				'address' => $address,
				'decision' => $run->optOut['decision'],
			],
			options: $this->deliveryLogOptions(run: $run)
		);

	}//end openDeliveryLogRow()

	/**
	 * The log-row options of a routed personal delivery.
	 *
	 * @param DeliveryIngestRun $run The run.
	 *
	 * @return array<string,mixed> The source app, correlation id and case reference, and the
	 *                             recipient decision when the request carried one.
	 */
	private function deliveryLogOptions(DeliveryIngestRun $run): array {
		$options = [
			'sourceApp' => $run->request->getSourceApp(),
			'correlationId' => $run->request->getCorrelationId(),
			'caseRef' => (string)($run->payload['caseRef'] ?? ''),
		];
		$selection = $run->request->getRecipientSelection();
		if ($selection !== null) {
			$options['recipientSelection'] = $this->recordedSelection(selection: $selection);
		}

		return $options;

	}//end deliveryLogOptions()

	/**
	 * The resolved recipient decision of a request, or null when it carries none.
	 *
	 * The decision is resolved by integriq's own listener before ingest. A request
	 * that carries a decision nobody resolved fails closed rather than sending to
	 * a list nobody decided.
	 *
	 * @param DeliveryRequestedEvent $request The request.
	 *
	 * @return array<string,mixed>|null The standing, added, suppressed and resolved parts.
	 *
	 * @throws RuntimeException When a decision was handed over but not resolved.
	 *
	 * @spec openspec/specs/message-recipient-selection/spec.md#requirement-the-recipient-decision-travels-on-the-delivery-request-req-mrs-006
	 */
	private function resolvedRecipients(DeliveryRequestedEvent $request): ?array {
		$selection = $request->getRecipientSelection();
		if ($selection !== null) {
			return $selection;
		}

		$asked = array_filter($request->getRecipientDecision(), static fn (mixed $part): bool => (is_array($part) === true && $part !== []));
		if ($asked !== []) {
			throw new RuntimeException('The delivery request carries a recipient decision that was not resolved; nothing was sent.');
		}

		return null;

	}//end resolvedRecipients()

	/**
	 * The parts of a recipient decision the record keeps: standing, added and
	 * suppressed, each on its own, never the flattened list alone.
	 *
	 * @param array<string,mixed> $selection The resolved selection.
	 *
	 * @return array{standing: array<int,mixed>, added: array<int,mixed>, suppressed: array<int,mixed>}
	 *
	 * @spec openspec/specs/message-recipient-selection/spec.md#requirement-the-recipient-list-of-a-message-is-a-recorded-decision-req-mrs-001
	 */
	private function recordedSelection(array $selection): array {
		return [
			'standing' => (array)($selection['standing'] ?? []),
			'added' => (array)($selection['added'] ?? []),
			'suppressed' => (array)($selection['suppressed'] ?? []),
		];

	}//end recordedSelection()

	/**
	 * Ask the opt-out list about a delivery that names a personal recipient.
	 *
	 * @param DeliveryRequestedEvent $request The request.
	 * @param array<string,mixed> $payload The caller's payload.
	 *
	 * @return array{decision:array<string,mixed>,channel:string,payload:array<string,mixed>}|null The
	 *         decision and the payload with the unsubscribe material, or null when the payload names
	 *         no personal recipient.
	 */
	private function decideDelivery(DeliveryRequestedEvent $request, array $payload): ?array {
		$recipient = ($payload['recipient'] ?? null);
		$channel = (string)($payload['recipientChannel'] ?? '');
		if (is_array($recipient) === true) {
			$channel = (string)($recipient['channel'] ?? $channel);
			$recipient = ($recipient['address'] ?? null);
		}

		if (is_string($recipient) === false || trim($recipient) === '') {
			return null;
		}

		$category = (string)($payload['category'] ?? OptOutCategoriesInterface::SERVICE);
		$caseRef = (string)($payload['caseRef'] ?? '');

		if ($this->sendGate === null) {
			return ['decision' => $this->ungatedDecision(recipient: $recipient, category: $category), 'channel' => $channel, 'payload' => $payload];
		}

		$decision = $this->sendGate->check(
			channel: $channel,
			category: $category,
			address: $recipient,
			options: ['caseRef' => $caseRef, 'sourceApp' => $request->getSourceApp(), 'correlationId' => $request->getCorrelationId()]
		);

		if ($decision['send'] === true && $decision['unsubscribe'] !== null) {
			$payload['unsubscribe'] = $decision['unsubscribe'];
			if (is_string($payload['body'] ?? null) === true) {
				$payload['body'] = $this->sendGate->compose(body: $payload['body'], decision: $decision, channel: $channel, caseRef: $caseRef)['body'];
			}
		}

		return ['decision' => $decision, 'channel' => $channel, 'payload' => $payload];

	}//end decideDelivery()

	/**
	 * The decision for a personal delivery when no opt-out list is wired: only exempt categories go out.
	 *
	 * @param string $recipient The recipient address.
	 * @param string $category The category the payload named.
	 *
	 * @return array<string,mixed> A decision shaped like the send gate's.
	 */
	private function ungatedDecision(string $recipient, string $category): array {
		$send = in_array(strtolower(trim($category)), OptOutCategoriesInterface::FLOOR, true)
			|| isset(OptOutCategoriesInterface::DEFAULT_ALIASES[strtolower(trim($category))]) === true;
		$code = 'allowed';
		$reason = '';
		if ($send === false) {
			$code = 'authority-unavailable';
			$reason = 'The opt-out list is not available, so this delivery was not routed.';
		}

		return [
			'send' => $send,
			'overridden' => false,
			'code' => $code,
			'reason' => $reason,
			'unsubscribe' => null,
			'address' => $recipient,
			'category' => $category,
		];

	}//end ungatedDecision()

	/**
	 * Normalize a Nextcloud-native core event (files/calendar/Tables/Forms)
	 * into the same CloudEvents `event` OR-object shape
	 * {@see handleObjectCreated}/`Updated`/`Deleted` already write, then fan
	 * it out via {@see processEvent} unchanged.
	 *
	 * Called by the `nextcloud-event-triggers` capability's `IEventListener`
	 * classes (`NextcloudFileEventListener`, `NextcloudFileTagEventListener`,
	 * `NextcloudCalendarEventListener`, `NextcloudTablesEventListener`,
	 * `NextcloudFormsEventListener`) — never by the pre-existing OR-object
	 * pipeline, so this is purely additive.
	 *
	 * @param string $type The CloudEvents `type`, e.g. `com.nextcloud.files.node.created`.
	 * @param array $payload The normalized event fields: `source` (e.g. `/nextcloud/files`),
	 *                       `subject` (string|null — the node/object id), `data` (array — the
	 *                       normalized payload), and optional `userId` (the acting NC user, or
	 *                       null for system-produced events).
	 *
	 * @return ObjectEntity[] The created CloudEvent messages.
	 *
	 * @throws Exception On event processing failure.
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/specs/nextcloud-event-triggers/spec.md#requirement-file-events-must-be-normalized-to-cloudevents-req-001
	 */
	public function handleNextcloudEvent(string $type, array $payload): array {
		$event = $this->objectService->saveObject(
			object: [
				'source' => (string)($payload['source'] ?? ''),
				'type' => $type,
				'time' => (new DateTime())->format('c'),
				'subject' => ($payload['subject'] ?? null),
				'data' => ($payload['data'] ?? []),
				'userId' => ($payload['userId'] ?? null),
				// Marks this row as our own output so CloudEventListener drops it
				// even when the schema ids cannot identify it (a renamed register, or
				// the schema copied elsewhere).
				EventLoopGuard::MARKER_KEY => EventLoopGuard::MARKER_VALUE,
			],
			options: RegisterSave::options(register: 'integriq', schema: 'event'),
			_rbac: false,
			_multitenancy: false
		);

		return $this->processEvent(event: $event);
	}//end handleNextcloudEvent()

	/**
	 * Handle object creation by creating and processing a CloudEvent.
	 *
	 * @param ObjectEntity $object The created object.
	 *
	 * @return ObjectEntity[] Empty: the fan-out is queued ({@see queueFanOut}).
	 *
	 * @throws Exception On event processing failure.
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md
	 * @spec openspec/changes/archive/2026-11-29-stop-cloudevent-recursion/specs/events/spec.md#requirement-event-fan-out-shall-not-run-inside-the-originating-write-request
	 * @spec openspec/changes/archive/2026-11-17-integriq-tenant-scoping/specs/tenant-scoping/spec.md#requirement-a-user-only-reaches-their-own-organisations-integriq-objects-req-ten-001
	 */
	public function handleObjectCreated(ObjectEntity $object): array {
		$objectData = $object->getObject();
		$event = $this->objectService->saveObject(
			object: [
				'source' => ('/objects/' . ($objectData['type'] ?? '')),
				'type' => 'com.nextcloud.openregister.object.created',
				'time' => (new DateTime())->format('c'),
				'subject' => $object->getUuid(),
				'data' => [
					'type' => ($objectData['type'] ?? null),
					'id' => $object->getUuid(),
					'attributes' => $objectData,
				],
				'userId' => ($objectData['userId'] ?? null),
				// Marks this row as our own output so CloudEventListener drops it
				// even when the schema ids cannot identify it (a renamed register, or
				// the schema copied elsewhere).
				EventLoopGuard::MARKER_KEY => EventLoopGuard::MARKER_VALUE,
			] + $this->organisationAttribute(object: $object),
			options: RegisterSave::options(register: 'integriq', schema: 'event'),
			_rbac: false,
			_multitenancy: false
		);

		return $this->queueFanOut(event: $event);
	}//end handleObjectCreated()

	/**
	 * Handle object update by creating and processing a CloudEvent.
	 *
	 * @param ObjectEntity $oldObject The previous state of the object.
	 * @param ObjectEntity $newObject The new state of the object.
	 *
	 * @return ObjectEntity[] Empty: the fan-out is queued ({@see queueFanOut}).
	 *
	 * @throws Exception On event processing failure.
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md
	 * @spec openspec/changes/archive/2026-11-29-stop-cloudevent-recursion/specs/events/spec.md#requirement-event-fan-out-shall-not-run-inside-the-originating-write-request
	 * @spec openspec/changes/archive/2026-11-17-integriq-tenant-scoping/specs/tenant-scoping/spec.md#requirement-a-user-only-reaches-their-own-organisations-integriq-objects-req-ten-001
	 */
	public function handleObjectUpdated(ObjectEntity $oldObject, ObjectEntity $newObject): array {
		$oldData = $oldObject->getObject();
		$newData = $newObject->getObject();

		$event = $this->objectService->saveObject(
			object: [
				'source' => ('/objects/' . ($newData['type'] ?? '')),
				'type' => 'com.nextcloud.openregister.object.updated',
				'time' => (new DateTime())->format('c'),
				'subject' => $newObject->getUuid(),
				'data' => [
					'type' => ($newData['type'] ?? null),
					'id' => $newObject->getUuid(),
					'attributes' => $newData,
					'previous' => [
						'attributes' => $oldData,
					],
				],
				'userId' => ($newData['userId'] ?? null),
				// Marks this row as our own output so CloudEventListener drops it
				// even when the schema ids cannot identify it (a renamed register, or
				// the schema copied elsewhere).
				EventLoopGuard::MARKER_KEY => EventLoopGuard::MARKER_VALUE,
			] + $this->organisationAttribute(object: $newObject),
			options: RegisterSave::options(register: 'integriq', schema: 'event'),
			_rbac: false,
			_multitenancy: false
		);

		return $this->queueFanOut(event: $event);
	}//end handleObjectUpdated()

	/**
	 * Handle object deletion by creating and processing a CloudEvent.
	 *
	 * @param ObjectEntity $object The deleted object.
	 *
	 * @return ObjectEntity[] Empty: the fan-out is queued ({@see queueFanOut}).
	 *
	 * @throws Exception On event processing failure.
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md
	 * @spec openspec/changes/archive/2026-11-29-stop-cloudevent-recursion/specs/events/spec.md#requirement-event-fan-out-shall-not-run-inside-the-originating-write-request
	 * @spec openspec/changes/archive/2026-11-17-integriq-tenant-scoping/specs/tenant-scoping/spec.md#requirement-a-user-only-reaches-their-own-organisations-integriq-objects-req-ten-001
	 */
	public function handleObjectDeleted(ObjectEntity $object): array {
		$objectData = $object->getObject();

		$event = $this->objectService->saveObject(
			object: [
				'source' => ('/objects/' . ($objectData['type'] ?? '')),
				'type' => 'com.nextcloud.openregister.object.deleted',
				'time' => (new DateTime())->format('c'),
				'subject' => $object->getUuid(),
				'data' => [
					'type' => ($objectData['type'] ?? null),
					'id' => $object->getUuid(),
				],
				'userId' => ($objectData['userId'] ?? null),
				// Marks this row as our own output so CloudEventListener drops it
				// even when the schema ids cannot identify it (a renamed register, or
				// the schema copied elsewhere).
				EventLoopGuard::MARKER_KEY => EventLoopGuard::MARKER_VALUE,
			] + $this->organisationAttribute(object: $object),
			options: RegisterSave::options(register: 'integriq', schema: 'event'),
			_rbac: false,
			_multitenancy: false
		);

		return $this->queueFanOut(event: $event);
	}//end handleObjectDeleted()

	/**
	 * Save an event message as the system, without RBAC or multitenancy.
	 *
	 * @param array<string, mixed> $messageData The message data.
	 * @param string|null          $uuid        The message's uuid.
	 *
	 * @return void
	 */
	private function saveMessage(array $messageData, ?string $uuid): void {
		$this->objectService->saveObject(
			object: $messageData,
			options: RegisterSave::options(register: 'integriq', schema: 'event_message', uuid: $uuid),
			_rbac: false,
			_multitenancy: false
		);

	}//end saveMessage()

	/**
	 * Record a final attempt without a status code on the message, with no
	 * next attempt, and save it.
	 *
	 * @param ObjectEntity         $message The message.
	 * @param string               $now     The attempt's time (ISO 8601).
	 * @param array<string, mixed> $fields  The fields the outcome sets (status, deliveredAt or error).
	 * @param string|null          $error   The attempt's error, or null.
	 *
	 * @return array<string, mixed> The saved message data.
	 */
	private function concludeAttempt(ObjectEntity $message, string $now, array $fields, ?string $error): array {
		$messageData = array_merge($message->getObject(), $fields);
		$messageData['lastAttempt'] = $now;
		$messageData['nextAttempt'] = null;
		$messageData['attempts'] = $this->appendAttempt(
			attempts: (array)($messageData['attempts'] ?? []),
			at: $now,
			statusCode: null,
			error: $error
		);
		$this->saveMessage(messageData: $messageData, uuid: $message->getUuid());

		return $messageData;

	}//end concludeAttempt()

}//end class

<?php

/**
 * Unit tests for EventService's nextcloud-event-hub additions:
 * `handleNextcloudEvent`, the `action.kind` dispatch (webhook/synchronization/
 * job), and per-subscription `retryPolicy` overrides.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-07-15-nextcloud-event-hub/specs/events-cloudevents/spec.md#requirement-a-subscriptions-action-dispatch-must-support-webhook-synchronization-or-job-kinds-req-008
 * @spec openspec/changes/archive/2026-07-15-nextcloud-event-hub/specs/events-cloudevents/spec.md#requirement-a-subscriptions-retrybackoff-policy-must-be-independently-configurable-req-009
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\EventService;
use OCA\Integriq\Service\EngineFlowRunnerInterface;
use OCA\Integriq\Service\JobService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Service\WebhookSignatureService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use OCA\Integriq\Tests\Support\LegacyObjectArgs;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;

/**
 * @spec openspec/changes/archive/2026-07-15-nextcloud-event-hub/specs/nextcloud-event-triggers/spec.md#requirement-file-events-must-be-normalized-to-cloudevents-req-001
 */
class EventServiceNextcloudEventTest extends TestCase {

	/**
	 * @var EventService
	 */
	private EventService $service;

	/**
	 * @var ObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $objectService;

	/**
	 * @var IClientService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $clientService;

	/**
	 * @var SynchronizationService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $synchronizationService;

	/**
	 * @var JobService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $jobService;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->objectService = ObjectServiceMockBuilder::make($this);
		$logger = $this->createMock(LoggerInterface::class);
		$this->clientService = $this->createMock(IClientService::class);
		$this->synchronizationService = $this->createMock(SynchronizationService::class);
		$this->jobService = $this->createMock(JobService::class);

		$this->service = new EventService(
			$this->objectService,
			$this->clientService,
			$logger,
			new WebhookSignatureService($logger),
			$this->synchronizationService,
			$this->jobService,
			$this->createMock(CallService::class),
			$this->createMock(EngineFlowRunnerInterface::class),
		);
	}//end setUp()

	/**
	 * REQ-001: handleNextcloudEvent persists an `event` OR-object with the
	 * expected CloudEvents shape and fans it out via processEvent.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-07-15-nextcloud-event-hub/specs/nextcloud-event-triggers/spec.md#requirement-file-events-must-be-normalized-to-cloudevents-req-001
	 * @spec openspec/specs/nextcloud-event-triggers/spec.md#scenario-a-calendar-event-creation-is-captured
	 * @spec openspec/specs/nextcloud-event-triggers/spec.md#scenario-a-file-tag-change-produces-a-distinctly-typed-event
	 */
	public function testHandleNextcloudEventPersistsAndProcesses(): void {
		$captured = null;
		$eventEntity = ObjectServiceMockBuilder::objectEntity(
			$this,
			['type' => 'com.nextcloud.files.node.created', 'source' => '/nextcloud/files'],
			'event-uuid-1'
		);

		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object, ...$rest) use (&$captured, $eventEntity) {
				$rest = array_slice(LegacyObjectArgs::positional(method: 'saveObject', args: [$object, ...$rest]), 1);
				if ($captured === null) {
					$captured = $object;
				}

				return $eventEntity;
			}
		);
		$this->objectService->method('findAll')->willReturn(['results' => [], 'total' => 0]);

		$messages = $this->service->handleNextcloudEvent(
			'com.nextcloud.files.node.created',
			[
				'source' => '/nextcloud/files',
				'subject' => '42',
				'data' => ['fileid' => 42, 'path' => '/foo.pdf'],
				'userId' => 'alice',
			]
		);

		$this->assertIsArray($messages);
		$this->assertSame('com.nextcloud.files.node.created', $captured['type']);
		$this->assertSame('/nextcloud/files', $captured['source']);
		$this->assertSame('42', $captured['subject']);
		$this->assertSame(42, $captured['data']['fileid']);
		$this->assertSame('alice', $captured['userId']);
	}//end testHandleNextcloudEventPersistsAndProcesses()

	/**
	 * A file upload, with a subscription on its type, persists the event and
	 * writes one event_message for it; a subscription on another type gets none.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/nextcloud-event-triggers/spec.md#scenario-a-file-upload-produces-a-matching-event
	 */
	public function testAFileUploadPersistsTheEventAndWritesAMatchingMessage(): void {
		$wanted = ObjectServiceMockBuilder::objectEntity(
			$this,
			['status' => 'active', 'style' => 'pull', 'types' => ['com.nextcloud.files.node.created']],
			'sub-created'
		);
		$other  = ObjectServiceMockBuilder::objectEntity(
			$this,
			['status' => 'active', 'style' => 'pull', 'types' => ['com.nextcloud.files.node.deleted']],
			'sub-deleted'
		);
		$this->objectService->method('findAll')->willReturn(['results' => [$wanted, $other], 'total' => 2]);

		$saved = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object) use (&$saved) {
				$saved[] = $object;
				$uuid    = 'event-uuid-1';
				if (count($saved) > 1) {
					$uuid = 'msg-uuid-' . count($saved);
				}

				return ObjectServiceMockBuilder::objectEntity($this, $object, $uuid);
			}
		);

		$this->service->handleNextcloudEvent(
			'com.nextcloud.files.node.created',
			[
				'source' => '/nextcloud/files',
				'subject' => '42',
				'data' => ['fileid' => 42, 'path' => '/alice/files/upload.pdf'],
				'userId' => 'alice',
			]
		);

		$this->assertCount(2, $saved, 'one event and one event_message');
		$this->assertSame('com.nextcloud.files.node.created', $saved[0]['type']);
		$this->assertSame('/nextcloud/files', $saved[0]['source']);
		$this->assertSame(42, $saved[0]['data']['fileid']);
		$this->assertSame('/alice/files/upload.pdf', $saved[0]['data']['path']);
		$this->assertSame('event-uuid-1', $saved[1]['event']);
		$this->assertSame('sub-created', $saved[1]['subscription']);
		$this->assertSame('pending', $saved[1]['status']);
	}//end testAFileUploadPersistsTheEventAndWritesAMatchingMessage()

	/**
	 * TC-15 / REQ-008: a subscription with no `action` field dispatches via
	 * `deliverMessage` unchanged (default kind='webhook').
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-07-15-nextcloud-event-hub/specs/events-cloudevents/spec.md#requirement-a-subscriptions-action-dispatch-must-support-webhook-synchronization-or-job-kinds-req-008
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#scenario-a-matching-push-subscription-with-no-configured-action-triggers-immediate-webhook-delivery
	 */
	public function testDefaultActionDispatchesWebhook(): void {
		$subscription = ObjectServiceMockBuilder::objectEntity(
			$this,
			['status' => 'active', 'style' => 'push', 'sink' => 'https://sink.example/hook'],
			'sub-uuid'
		);
		$this->objectService->method('findAll')->willReturn(['results' => [$subscription], 'total' => 1]);
		$this->objectService->method('find')->willReturn($subscription);
		$this->objectService->method('saveObject')->willReturnCallback(
			fn (array $object, ...$rest) => ObjectServiceMockBuilder::objectEntity($this, $object, 'msg-uuid')
		);

		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn('ok');
		$client = $this->createMock(IClient::class);
		$client->expects($this->once())->method('post')->willReturn($response);
		$this->clientService->method('newClient')->willReturn($client);

		$this->synchronizationService->expects($this->never())->method('synchronize');
		$this->jobService->expects($this->never())->method('executeJob');

		$event = ObjectServiceMockBuilder::objectEntity($this, ['type' => 'com.example.created'], 'event-uuid');
		$this->service->processEvent($event);
	}//end testDefaultActionDispatchesWebhook()

	/**
	 * TC-16 / REQ-008: action.kind=synchronization invokes
	 * SynchronizationService::synchronize, not deliverMessage (no HTTP call).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-07-15-nextcloud-event-hub/specs/events-cloudevents/spec.md#requirement-a-subscriptions-action-dispatch-must-support-webhook-synchronization-or-job-kinds-req-008
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#scenario-actionkindsynchronization-runs-the-synchronization-instead-of-an-http-call
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#scenario-action-kind-synchronization-runs-the-synchronization-instead-of-an-http-call
	 */
	public function testActionKindSynchronizationRunsSynchronization(): void {
		$synchronization = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'sync-1'], 'sync-uuid');
		$subscription = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'status' => 'active',
				'style' => 'push',
				'action' => ['kind' => 'synchronization', 'synchronizationId' => 'sync-uuid'],
			],
			'sub-uuid'
		);

		$this->objectService->method('findAll')->willReturn(['results' => [$subscription], 'total' => 1]);
		$this->objectService->method('find')->willReturnCallback(
			function (string $id, ?ObjectFindOptions $options = null) use ($synchronization) {
				$register = $options?->register;
				$schema = $options?->schema;
				if ($schema === 'synchronization') {
					return $synchronization;
				}

				return null;
			}
		);

		$captured = null;
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object, ...$rest) use (&$captured) {
				$rest = array_slice(LegacyObjectArgs::positional(method: 'saveObject', args: [$object, ...$rest]), 1);
				$captured = $object;
				return ObjectServiceMockBuilder::objectEntity($this, $object, 'msg-uuid');
			}
		);

		$this->synchronizationService->expects($this->once())
			->method('synchronize')
			->with($this->identicalTo($synchronization));
		$this->clientService->expects($this->never())->method('newClient');

		$event = ObjectServiceMockBuilder::objectEntity($this, ['type' => 'com.example.created'], 'event-uuid');
		$this->service->processEvent($event);

		$this->assertSame('delivered', $captured['status']);
	}//end testActionKindSynchronizationRunsSynchronization()

	/**
	 * cloud-event-management REQ-CE-001: only an event whose `type` is one of
	 * the subscription's `types` runs the subscribed synchronization; an event
	 * of another type runs nothing and writes no message.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/cloud-event-management/spec.md#scenario-matching-type-invokes-the-synchronization
	 */
	public function testOnlyAMatchingEventTypeRunsTheSubscribedSynchronization(): void {
		$synchronization = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'orders'], 'sync-uuid');
		$subscription = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'status' => 'active',
				'style' => 'push',
				'types' => ['nl.example.order.created'],
				'action' => ['kind' => 'synchronization', 'synchronizationId' => 'sync-uuid'],
			],
			'sub-uuid'
		);

		$this->objectService->method('findAll')->willReturn(['results' => [$subscription], 'total' => 1]);
		$this->objectService->method('find')->willReturnCallback(
			function (string $id, ?ObjectFindOptions $options = null) use ($synchronization) {
				if ($options?->schema === 'synchronization' && $id === 'sync-uuid') {
					return $synchronization;
				}

				return null;
			}
		);

		$saved = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object, ...$rest) use (&$saved) {
				$saved[] = $object;
				return ObjectServiceMockBuilder::objectEntity($this, $object, 'msg-uuid');
			}
		);

		$this->synchronizationService->expects($this->once())
			->method('synchronize')
			->with($this->identicalTo($synchronization));
		$this->clientService->expects($this->never())->method('newClient');

		$other = ObjectServiceMockBuilder::objectEntity($this, ['type' => 'nl.example.order.cancelled'], 'event-other');
		$this->assertSame([], $this->service->processEvent($other));
		$this->assertSame([], $saved, 'a non-matching event writes no message');

		$matching = ObjectServiceMockBuilder::objectEntity($this, ['type' => 'nl.example.order.created'], 'event-match');
		$this->assertCount(1, $this->service->processEvent($matching));
		$this->assertSame('event-match', $saved[0]['event']);
		$this->assertSame('delivered', $saved[array_key_last($saved)]['status']);
	}//end testOnlyAMatchingEventTypeRunsTheSubscribedSynchronization()

	/**
	 * Regression: createEventMessage() must write the event/subscription
	 * references to their `event`/`subscription` uuid FK properties, NOT the
	 * legacy INTEGER `eventId`/`subscriptionId` columns. Writing a UUID into an
	 * integer property fails OpenRegister validation ("should be type 'integer
	 * or null' but is 'string'"), which rejected EVERY event_message write
	 * fleet-wide — the `event`/`eventId` half was fixed but the
	 * `subscription`/`subscriptionId` half was missed, so delivery stayed 100%
	 * broken (empty event_message table). Guards both halves.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-push-delivery-with-status-tracking-and-retry-sweep-req-002
	 */
	public function testCreateEventMessageWritesUuidForeignKeysNotLegacyIntegerColumns(): void {
		// A subscription with no types/source/filters matches any event; a
		// non-push style means no immediate delivery, so the only saveObject
		// call is the createEventMessage() write we want to inspect.
		$subscription = ObjectServiceMockBuilder::objectEntity(
			$this,
			['status' => 'active', 'style' => 'pull'],
			'sub-uuid'
		);

		$this->objectService->method('findAll')->willReturn(['results' => [$subscription], 'total' => 1]);

		$captured = null;
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object, ...$rest) use (&$captured) {
				$rest = array_slice(LegacyObjectArgs::positional(method: 'saveObject', args: [$object, ...$rest]), 1);
				$captured = $object;
				return ObjectServiceMockBuilder::objectEntity($this, $object, 'msg-uuid');
			}
		);

		$event = ObjectServiceMockBuilder::objectEntity($this, ['type' => 'com.example.created'], 'event-uuid');
		$this->service->processEvent($event);

		$this->assertIsArray($captured, 'createEventMessage() must persist an event_message');
		$this->assertSame('event-uuid', $captured['event'], 'event reference must use the `event` uuid FK');
		$this->assertSame('sub-uuid', $captured['subscription'], 'subscription reference must use the `subscription` uuid FK');
		$this->assertArrayNotHasKey('eventId', $captured, 'legacy integer `eventId` must be omitted');
		$this->assertArrayNotHasKey('subscriptionId', $captured, 'legacy integer `subscriptionId` must be omitted');
		$this->assertSame('pending', $captured['status']);
	}//end testCreateEventMessageWritesUuidForeignKeysNotLegacyIntegerColumns()

	/**
	 * TC-17 / REQ-008: a synchronization-action failure enters the standard
	 * retry/backoff machine (status=failed, retryCount incremented).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-07-15-nextcloud-event-hub/specs/events-cloudevents/spec.md#requirement-a-subscriptions-action-dispatch-must-support-webhook-synchronization-or-job-kinds-req-008
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#scenario-actionkindsynchronization-failure-follows-the-standard-retrybackoffabandon-machine
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#scenario-action-kind-synchronization-failure-follows-the-standard-retry-backoff-abandon-machine
	 */
	public function testActionKindSynchronizationFailureEntersRetryMachine(): void {
		$synchronization = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'sync-1'], 'sync-uuid');
		$subscription = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'status' => 'active',
				'style' => 'push',
				'action' => ['kind' => 'synchronization', 'synchronizationId' => 'sync-uuid'],
			],
			'sub-uuid'
		);

		$this->objectService->method('findAll')->willReturn(['results' => [$subscription], 'total' => 1]);
		$this->objectService->method('find')->willReturnCallback(
			function (string $id, ?ObjectFindOptions $options = null) use ($synchronization) {
				$register = $options?->register;
				$schema = $options?->schema;
				if ($schema === 'synchronization') {
					return $synchronization;
				}

				return null;
			}
		);

		$captured = null;
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object, ...$rest) use (&$captured) {
				$rest = array_slice(LegacyObjectArgs::positional(method: 'saveObject', args: [$object, ...$rest]), 1);
				$captured = $object;
				return ObjectServiceMockBuilder::objectEntity($this, $object, 'msg-uuid');
			}
		);

		$this->synchronizationService->method('synchronize')->willThrowException(new \RuntimeException('sync failed'));

		$event = ObjectServiceMockBuilder::objectEntity($this, ['type' => 'com.example.created'], 'event-uuid');
		$this->service->processEvent($event);

		$this->assertSame('failed', $captured['status']);
		$this->assertSame(1, $captured['retryCount']);
	}//end testActionKindSynchronizationFailureEntersRetryMachine()

	/**
	 * TC-18 / REQ-008: action.kind=job invokes JobService::executeJob
	 * (forceRun: true), not deliverMessage.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-07-15-nextcloud-event-hub/specs/events-cloudevents/spec.md#requirement-a-subscriptions-action-dispatch-must-support-webhook-synchronization-or-job-kinds-req-008
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#scenario-actionkindjob-runs-the-job-instead-of-an-http-call
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#scenario-action-kind-job-runs-the-job-instead-of-an-http-call
	 */
	public function testActionKindJobRunsJob(): void {
		$job = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'job-1'], 'job-uuid');
		$jobLog = ObjectServiceMockBuilder::objectEntity($this, ['level' => 'SUCCESS'], 'log-uuid');
		$subscription = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'status' => 'active',
				'style' => 'push',
				'action' => ['kind' => 'job', 'jobId' => 'job-uuid'],
			],
			'sub-uuid'
		);

		$this->objectService->method('findAll')->willReturn(['results' => [$subscription], 'total' => 1]);
		$this->objectService->method('find')->willReturnCallback(
			function (string $id, ?ObjectFindOptions $options = null) use ($job) {
				$register = $options?->register;
				$schema = $options?->schema;
				if ($schema === 'job') {
					return $job;
				}

				return null;
			}
		);

		$captured = null;
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object, ...$rest) use (&$captured) {
				$rest = array_slice(LegacyObjectArgs::positional(method: 'saveObject', args: [$object, ...$rest]), 1);
				$captured = $object;
				return ObjectServiceMockBuilder::objectEntity($this, $object, 'msg-uuid');
			}
		);

		$this->jobService->expects($this->once())
			->method('executeJob')
			->with($this->identicalTo($job), true)
			->willReturn($jobLog);
		$this->clientService->expects($this->never())->method('newClient');

		$event = ObjectServiceMockBuilder::objectEntity($this, ['type' => 'com.example.created'], 'event-uuid');
		$this->service->processEvent($event);

		$this->assertSame('delivered', $captured['status']);
	}//end testActionKindJobRunsJob()

	/**
	 * TC-19 / REQ-008: an unrecognised action.kind fails once WITHOUT
	 * incrementing retryCount (a configuration error, not a transient one).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-07-15-nextcloud-event-hub/specs/events-cloudevents/spec.md#requirement-a-subscriptions-action-dispatch-must-support-webhook-synchronization-or-job-kinds-req-008
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#scenario-an-unrecognised-actionkind-fails-once-without-entering-the-retry-loop
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#scenario-an-unrecognised-action-kind-fails-once-without-entering-the-retry-loop
	 */
	public function testUnrecognisedActionKindFailsOnceWithoutRetryIncrement(): void {
		$subscription = ObjectServiceMockBuilder::objectEntity(
			$this,
			['status' => 'active', 'style' => 'push', 'action' => ['kind' => 'carrier-pigeon']],
			'sub-uuid'
		);

		$this->objectService->method('findAll')->willReturn(['results' => [$subscription], 'total' => 1]);
		$this->objectService->method('find')->willReturn($subscription);

		$captured = null;
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object, ...$rest) use (&$captured) {
				$rest = array_slice(LegacyObjectArgs::positional(method: 'saveObject', args: [$object, ...$rest]), 1);
				$captured = $object;
				return ObjectServiceMockBuilder::objectEntity($this, $object, 'msg-uuid');
			}
		);

		$this->clientService->expects($this->never())->method('newClient');
		$this->synchronizationService->expects($this->never())->method('synchronize');
		$this->jobService->expects($this->never())->method('executeJob');

		$event = ObjectServiceMockBuilder::objectEntity($this, ['type' => 'com.example.created'], 'event-uuid');
		$this->service->processEvent($event);

		$this->assertSame('failed', $captured['status']);
		$this->assertSame(0, ($captured['retryCount'] ?? 0));
		$this->assertNotEmpty($captured['error']);
	}//end testUnrecognisedActionKindFailsOnceWithoutRetryIncrement()

	/**
	 * TC-20 / REQ-002 / REQ-009: a custom retryPolicy overrides the default
	 * backoff schedule and abandon threshold.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-07-15-nextcloud-event-hub/specs/events-cloudevents/spec.md#requirement-push-delivery-with-status-tracking-and-retry-sweep-req-002
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#scenario-a-subscription-declared-retrypolicy-overrides-the-default-backoff-schedule
	 */
	public function testCustomRetryPolicyOverridesBackoffAndAbandonThreshold(): void {
		$subscription = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'style' => 'push',
				'sink' => 'https://sink.example/hook',
				'retryPolicy' => ['baseSeconds' => 30, 'factor' => 2, 'capSeconds' => 1800, 'maxRetries' => 3],
			],
			'sub-uuid'
		);
		$this->objectService->method('find')->willReturn($subscription);

		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(500);
		$response->method('getBody')->willReturn('boom');
		$response->method('getHeader')->willReturn('');
		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturn($response);
		$this->clientService->method('newClient')->willReturn($client);

		$captured = null;
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object) use (&$captured) {
				$captured = $object;
				return ObjectServiceMockBuilder::objectEntity($this, $object, 'msg-uuid');
			}
		);

		// retryCount 0 -> 1: nextAttempt should be ~30s (custom baseSeconds), not 60s.
		$message = ObjectServiceMockBuilder::objectEntity($this, ['subscription' => 'sub-uuid', 'retryCount' => 0], 'msg-uuid');
		$this->service->deliverMessage($message);

		$last = strtotime($captured['lastAttempt']);
		$next = strtotime($captured['nextAttempt']);
		$this->assertEqualsWithDelta(30, ($next - $last), 5);
		$this->assertSame('failed', $captured['status']);

		// retryCount 2 -> 3 == custom maxRetries: abandons (not the default 5th).
		$message2 = ObjectServiceMockBuilder::objectEntity($this, ['subscription' => 'sub-uuid', 'retryCount' => 2], 'msg-uuid');
		$this->service->deliverMessage($message2);

		$this->assertSame('abandoned', $captured['status']);
		$this->assertSame(3, $captured['retryCount']);
		$this->assertNull($captured['nextAttempt']);
	}//end testCustomRetryPolicyOverridesBackoffAndAbandonThreshold()

	/**
	 * TC-21 / REQ-009: a partial retryPolicy (only maxRetries) only
	 * overrides that key — baseSeconds/factor/capSeconds stay default.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-07-15-nextcloud-event-hub/specs/events-cloudevents/spec.md#requirement-a-subscriptions-retrybackoff-policy-must-be-independently-configurable-req-009
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#scenario-a-partial-retrypolicy-only-overrides-the-keys-it-sets
	 */
	public function testPartialRetryPolicyOnlyOverridesSetKeys(): void {
		$subscription = ObjectServiceMockBuilder::objectEntity(
			$this,
			['style' => 'push', 'sink' => 'https://sink.example/hook', 'retryPolicy' => ['maxRetries' => 8]],
			'sub-uuid'
		);
		$this->objectService->method('find')->willReturn($subscription);

		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(500);
		$response->method('getBody')->willReturn('boom');
		$response->method('getHeader')->willReturn('');
		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturn($response);
		$this->clientService->method('newClient')->willReturn($client);

		$captured = null;
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object) use (&$captured) {
				$captured = $object;
				return ObjectServiceMockBuilder::objectEntity($this, $object, 'msg-uuid');
			}
		);

		$message = ObjectServiceMockBuilder::objectEntity($this, ['subscription' => 'sub-uuid', 'retryCount' => 0], 'msg-uuid');
		$this->service->deliverMessage($message);

		// Default baseSeconds=60/factor=4 still apply.
		$last = strtotime($captured['lastAttempt']);
		$next = strtotime($captured['nextAttempt']);
		$this->assertEqualsWithDelta(60, ($next - $last), 5);

		// retryCount 6 -> 7 < custom maxRetries=8: still failed, not abandoned.
		$message2 = ObjectServiceMockBuilder::objectEntity($this, ['subscription' => 'sub-uuid', 'retryCount' => 6], 'msg-uuid');
		$this->service->deliverMessage($message2);
		$this->assertSame('failed', $captured['status']);
		$this->assertSame(7, $captured['retryCount']);

		// retryCount 7 -> 8 == custom maxRetries=8: abandons (not the default 5th).
		$message3 = ObjectServiceMockBuilder::objectEntity($this, ['subscription' => 'sub-uuid', 'retryCount' => 7], 'msg-uuid');
		$this->service->deliverMessage($message3);
		$this->assertSame('abandoned', $captured['status']);
		$this->assertSame(8, $captured['retryCount']);
	}//end testPartialRetryPolicyOnlyOverridesSetKeys()

	/**
	 * TC-22 / REQ-009 regression: a subscription without retryPolicy is
	 * byte-for-byte unchanged from pre-change behaviour (60s / x4 / 5 retries).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-07-15-nextcloud-event-hub/specs/events-cloudevents/spec.md#requirement-a-subscriptions-retrybackoff-policy-must-be-independently-configurable-req-009
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#scenario-a-subscription-without-retrypolicy-uses-the-unchanged-global-defaults
	 */
	public function testNoRetryPolicyIsByteForByteUnchanged(): void {
		$subscription = ObjectServiceMockBuilder::objectEntity(
			$this,
			['style' => 'push', 'sink' => 'https://sink.example/hook'],
			'sub-uuid'
		);
		$this->objectService->method('find')->willReturn($subscription);

		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(503);
		$response->method('getBody')->willReturn('down');
		$response->method('getHeader')->willReturn('');
		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturn($response);
		$this->clientService->method('newClient')->willReturn($client);

		$captured = null;
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object) use (&$captured) {
				$captured = $object;
				return ObjectServiceMockBuilder::objectEntity($this, $object, 'msg-uuid');
			}
		);

		// retryCount 4 -> 5 == default maxRetries: abandons.
		$message = ObjectServiceMockBuilder::objectEntity($this, ['subscription' => 'sub-uuid', 'retryCount' => 4], 'msg-uuid');
		$this->service->deliverMessage($message);

		$this->assertSame('abandoned', $captured['status']);
		$this->assertSame(5, $captured['retryCount']);
		$this->assertNull($captured['nextAttempt']);
	}//end testNoRetryPolicyIsByteForByteUnchanged()

	/**
	 * TC-23 / dead-letter-replay REQ-DLR-003: replaying an abandoned
	 * synchronization-action message re-runs the synchronization, not an
	 * HTTP call.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-07-15-nextcloud-event-hub/specs/dead-letter-replay/spec.md#requirement-audited-replay-returning-the-message-to-the-delivery-machine-req-dlr-003
	 * @spec openspec/specs/dead-letter-replay/spec.md#scenario-replaying-an-abandoned-synchronization-action-message-re-runs-the-synchronization-not-an-http-call
	 */
	public function testReplayActionAwareRerunsSynchronization(): void {
		$synchronization = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'sync-1'], 'sync-uuid');
		$subscription = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'style' => 'push',
				'action' => ['kind' => 'synchronization', 'synchronizationId' => 'sync-uuid'],
			],
			'sub-uuid'
		);
		$abandoned = ObjectServiceMockBuilder::objectEntity(
			$this,
			['status' => 'abandoned', 'retryCount' => 5, 'subscription' => 'sub-uuid'],
			'msg-uuid'
		);

		$this->objectService->method('find')->willReturnCallback(
			function (string $id, ?ObjectFindOptions $options = null) use ($subscription, $synchronization, $abandoned) {
				$register = $options?->register;
				$schema = $options?->schema;
				if ($schema === 'event_subscription') {
					return $subscription;
				}

				if ($schema === 'synchronization') {
					return $synchronization;
				}

				return $abandoned;
			}
		);

		$this->synchronizationService->expects($this->once())
			->method('synchronize')
			->with($this->identicalTo($synchronization));
		$this->clientService->expects($this->never())->method('newClient');

		$saved = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object) use (&$saved, $abandoned) {
				$saved[] = $object;
				return $abandoned;
			}
		);

		$this->service->replayMessage('msg-uuid', 'alice');

		$this->assertSame('pending', $saved[0]['status']);
		$this->assertSame('alice', $saved[0]['replayedBy']);
		// The synchronization ran, so the delivery ends delivered.
		$this->assertSame('delivered', end($saved)['status']);
	}//end testReplayActionAwareRerunsSynchronization()
}//end class

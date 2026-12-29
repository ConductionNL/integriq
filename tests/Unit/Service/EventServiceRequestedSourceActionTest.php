<?php

/**
 * Unit tests for EventService's `action.kind = 'requested-source'` dispatch and its route.
 *
 * A delivery request that names a Source of its own is posted to that Source,
 * with the Source's own Authorization; one that names a Source the requesting
 * app does not own fails once as a configuration error.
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
 * @spec openspec/specs/source-requested-event/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\Event\RequestedSourceRoute;
use OCA\Integriq\Service\EventService;
use OCA\Integriq\Service\EngineFlowRunnerInterface;
use OCA\Integriq\Service\JobService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Service\WebhookSignatureService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCP\Http\Client\IClientService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests the requested-source dispatch.
 *
 *
 * @spec openspec/specs/source-requested-event/spec.md
 */
#[CoversClass(\OCA\Integriq\Service\Event\RequestedSourceRoute::class)]
#[CoversClass(\OCA\Integriq\Service\EventService::class)]
class EventServiceRequestedSourceActionTest extends TestCase {

	/**
	 * @var MockObject
	 */
	private $objectService;

	/**
	 * @var CallService&MockObject
	 */
	private $callService;

	/**
	 * The `object` payload of the most recent `saveObject()` call.
	 *
	 * @var array
	 */
	private array $capturedMessage = [];

	/**
	 * What the call service was asked to call, when it was.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $capturedCall = null;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->objectService = ObjectServiceMockBuilder::make($this);
		$this->callService = $this->createMock(originalClassName: CallService::class);
		$this->capturedMessage = [];
		$this->capturedCall = null;
	}//end setUp()

	/**
	 * A delivery naming a Source dossiq owns posts the body to it, and the message is delivered.
	 *
	 * @return void
	 */
	public function testPostsTheBodyToTheSourceItNames(): void {
		$event = $this->wire(owner: 'dossiq', statusCode: 204);

		$this->service()->processEvent($event);

		$this->assertSame(expected: 'delivered', actual: $this->capturedMessage['status']);
		[$source, $endpoint, $method, $config] = $this->capturedCall;
		$this->assertSame(expected: 'src-own', actual: $source->getUuid());
		$this->assertSame(expected: '', actual: $endpoint);
		$this->assertSame(expected: 'POST', actual: $method);
		// The delivery request's correlation id is the call log's traceId (delivery-intake).
		$this->assertSame(expected: ['json' => ['kanaal' => 'zaken', 'actie' => 'create'], 'logFields' => ['traceId' => 'c-1']], actual: $config);
	}//end testPostsTheBodyToTheSourceItNames()

	/**
	 * A Source another app owns is never called: a configuration error, no retry.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-requested-event/spec.md#scenario-a-source-owned-by-another-app-is-not-called
	 */
	public function testRefusesASourceTheRequestingAppDoesNotOwn(): void {
		$event = $this->wire(owner: 'pipelinq', statusCode: 204);
		$this->callService->expects($this->never())->method('call');

		$this->service()->processEvent($event);

		$this->assertSame(expected: 'failed', actual: $this->capturedMessage['status']);
		$this->assertSame(expected: 0, actual: ($this->capturedMessage['retryCount'] ?? 0));
		$this->assertStringContainsString(needle: 'not a Source of its own of dossiq', haystack: (string)$this->capturedMessage['error']);
	}//end testRefusesASourceTheRequestingAppDoesNotOwn()

	/**
	 * A refused post retries like any failed delivery.
	 *
	 * @return void
	 */
	public function testAFailedPostRetries(): void {
		$event = $this->wire(owner: 'dossiq', statusCode: 503);

		$this->service()->processEvent($event);

		$this->assertSame(expected: 'failed', actual: $this->capturedMessage['status']);
		$this->assertSame(expected: 1, actual: $this->capturedMessage['retryCount']);
		$this->assertStringContainsString(needle: '503', haystack: (string)$this->capturedMessage['error']);
	}//end testAFailedPostRetries()

	/**
	 * A post that throws is a failed run: the message fails with the exception's message and retries.
	 *
	 * @return void
	 */
	public function testAPostThatThrowsFailsTheRunAndRetries(): void {
		$event = $this->wire(owner: 'dossiq', statusCode: 204, callFailure: new \RuntimeException('connection refused'));

		$this->service()->processEvent($event);

		$this->assertSame(expected: 'failed', actual: $this->capturedMessage['status']);
		$this->assertSame(expected: 1, actual: $this->capturedMessage['retryCount']);
		$this->assertSame(expected: 'connection refused', actual: $this->capturedMessage['error']);
	}//end testAPostThatThrowsFailsTheRunAndRetries()

	/**
	 * A message whose stored event is gone fails without calling any Source.
	 *
	 * @return void
	 */
	public function testAMessageWhoseEventIsGoneFailsWithoutACall(): void {
		$event = $this->wire(owner: 'dossiq', statusCode: 204, eventStored: false);
		$this->callService->expects($this->never())->method('call');

		$this->service()->processEvent($event);

		$this->assertSame(expected: 'failed', actual: $this->capturedMessage['status']);
		$this->assertSame(expected: 'event not found', actual: $this->capturedMessage['error']);
	}//end testAMessageWhoseEventIsGoneFailsWithoutACall()

	/**
	 * The route's subscription matches exactly the delivery requests that name a target Source.
	 *
	 * @return void
	 */
	public function testTheRouteSubscriptionShape(): void {
		$subscription = RequestedSourceRoute::subscription();

		$this->assertSame(expected: 'requested-source', actual: $subscription['action']['kind']);
		$this->assertSame(expected: 'push', actual: $subscription['style']);
		$this->assertSame(expected: ['nl.conduction.delivery.requested'], actual: $subscription['types']);
		$this->assertSame(expected: EventService::DELIVERY_REQUESTED_TYPE, actual: $subscription['types'][0]);
		$this->assertTrue(condition: RequestedSourceRoute::namesTarget(payload: ['targetSource' => 'src-own']));
		$this->assertFalse(condition: RequestedSourceRoute::namesTarget(payload: ['targetSource' => ' ']));
		$this->assertFalse(condition: RequestedSourceRoute::namesTarget(payload: []));
	}//end testTheRouteSubscriptionShape()

	/**
	 * The subscription is created once, when it is missing, and left alone when it exists.
	 *
	 * @return void
	 */
	public function testEnsureSubscriptionCreatesItOnlyWhenMissing(): void {
		$objectService = ObjectServiceMockBuilder::make($this);
		$objectService->method('findAll')->willReturnOnConsecutiveCalls(
			['results' => []],
			['results' => [ObjectServiceMockBuilder::objectEntity($this, RequestedSourceRoute::subscription(), 'sub-1')]]
		);
		$saved = [];
		$objectService->method('saveObject')->willReturnCallback(
			function (array $object) use (&$saved) {
				$saved[] = $object;
				return ObjectServiceMockBuilder::objectEntity($this, $object, 'sub-1');
			}
		);
		$route = new RequestedSourceRoute(objectService: $objectService);

		$route->ensureSubscription();
		$route->ensureSubscription();

		$this->assertCount(expectedCount: 1, haystack: $saved);
		$this->assertSame(expected: RequestedSourceRoute::SUBSCRIPTION_REFERENCE, actual: $saved[0]['reference']);
	}//end testEnsureSubscriptionCreatesItOnlyWhenMissing()

	/**
	 * The service, with the route.
	 *
	 * @return EventService
	 */
	private function service(): EventService {
		$logger = $this->createMock(originalClassName: LoggerInterface::class);

		return new EventService(
			objectService: $this->objectService,
			clientService: $this->createMock(originalClassName: IClientService::class),
			logger: $logger,
			signatureService: new WebhookSignatureService(logger: $logger),
			synchronizationService: $this->createMock(originalClassName: SynchronizationService::class),
			jobService: $this->createMock(originalClassName: JobService::class),
			callService: $this->callService,
			engineFlowRunner: $this->createMock(originalClassName: EngineFlowRunnerInterface::class),
		);
	}//end service()

	/**
	 * One route subscription, one stored delivery request naming `src-own`, and that Source owned by `$owner`.
	 *
	 * @param string $owner      The app the Source belongs to.
	 * @param int    $statusCode What the Source answers.
	 * @param \Throwable|null $callFailure What the call throws, if anything.
	 * @param bool   $eventStored Whether the stored event can still be read.
	 *
	 * @return ObjectEntity The event to pass to `processEvent()`.
	 */
	private function wire(string $owner, int $statusCode, ?\Throwable $callFailure = null, bool $eventStored = true): ObjectEntity {
		$subscription = ObjectServiceMockBuilder::objectEntity($this, RequestedSourceRoute::subscription(), 'sub-uuid');
		$event = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'type' => EventService::DELIVERY_REQUESTED_TYPE,
				'source' => '/apps/dossiq/delivery',
				'data' => [
					'delivery' => ['sourceApp' => 'dossiq', 'deliveryKind' => 'zgw-notificatie', 'correlationId' => 'c-1'],
					'payload' => ['targetSource' => 'src-own', 'body' => ['kanaal' => 'zaken', 'actie' => 'create']],
				],
			],
			'event-uuid'
		);
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['location' => 'https://hooks.example.org/cb', 'configuration' => ['requestedBy' => ['app' => $owner]]],
			'src-own'
		);

		$this->objectService->method('findAll')->willReturn(['results' => [$subscription], 'total' => 1]);
		$this->objectService->method('find')->willReturnCallback(
			static function (string $id, ?ObjectFindOptions $options = null) use ($subscription, $event, $source, $eventStored) {
				return match ($options?->schema) {
					'event' => ($eventStored === true ? $event : null),
					'event_subscription' => $subscription,
					'source' => $source,
					default => null,
				};
			}
		);
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object) {
				$this->capturedMessage = $object;
				return ObjectServiceMockBuilder::objectEntity($this, $object, 'msg-uuid');
			}
		);
		$this->callService->method('call')->willReturnCallback(
			function (...$args) use ($statusCode, $callFailure) {
				$this->capturedCall = $args;
				if ($callFailure !== null) {
					throw $callFailure;
				}

				return ObjectServiceMockBuilder::objectEntity($this, ['statusCode' => $statusCode], 'log-1');
			}
		);

		return $event;
	}//end wire()
}//end class

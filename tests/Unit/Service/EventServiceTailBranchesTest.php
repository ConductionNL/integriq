<?php

/**
 * Unit tests: the remaining small branches of EventService — a notificaties
 * Source lookup that throws, broker dispatch over non-array payload, headers
 * and broker settings, and the requested-source route subscription made on
 * delivery ingest.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/events-cloudevents/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Broker\BrokerPublication;
use OCA\Integriq\Broker\BrokerResult;
use OCA\Integriq\Broker\BrokerTransportInterface;
use OCA\Integriq\Broker\BrokerTransportRegistry;
use OCA\Integriq\Event\DeliveryRequestedEvent;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\EngineFlowRunnerInterface;
use OCA\Integriq\Service\Event\ActionDelivery;
use OCA\Integriq\Service\Event\RequestedSourceRoute;
use OCA\Integriq\Service\EventService;
use OCA\Integriq\Service\JobService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Service\WebhookSignatureService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\Http\Client\IClientService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * Small EventService branches, each pinned to the behaviour it guards.
 */
#[CoversClass(\OCA\Integriq\Service\EventService::class)]
#[UsesClass(\OCA\Integriq\Service\Event\ActionDelivery::class)]
#[UsesClass(\OCA\Integriq\Service\Event\RequestedSourceRoute::class)]
#[UsesClass(\OCA\Integriq\Broker\BrokerPublication::class)]
#[UsesClass(\OCA\Integriq\Broker\BrokerResult::class)]
#[UsesClass(\OCA\Integriq\Broker\BrokerTransportRegistry::class)]
#[UsesClass(\OCA\Integriq\Event\DeliveryRequestedEvent::class)]
#[UsesClass(\OCA\Integriq\Service\WebhookSignatureService::class)]
class EventServiceTailBranchesTest extends TestCase {

	/**
	 * The OpenRegister object service double.
	 *
	 * @var ORObjectService&MockObject
	 */
	private $objectService;

	/**
	 * What the broker transport was handed.
	 *
	 * @var array{publication: BrokerPublication, configuration: array}|null
	 */
	private ?array $published = null;

	/**
	 * Set up.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->objectService = $this->createMock(originalClassName: ORObjectService::class);
		$this->published = null;
	}//end setUp()

	/**
	 * Constructor arguments for EventService, with an optional broker registry.
	 *
	 * @param BrokerTransportRegistry|null $registry The broker registry.
	 *
	 * @return array<int, mixed>
	 */
	private function constructorArgs(?BrokerTransportRegistry $registry = null): array {
		$logger = $this->createMock(originalClassName: LoggerInterface::class);

		return [
			$this->objectService,
			$this->createMock(originalClassName: IClientService::class),
			$logger,
			new WebhookSignatureService(logger: $logger),
			$this->createMock(originalClassName: SynchronizationService::class),
			$this->createMock(originalClassName: JobService::class),
			$this->createMock(originalClassName: CallService::class),
			$this->createMock(originalClassName: EngineFlowRunnerInterface::class),
			null,
			null,
			null,
			null,
			null,
			$registry,
		];
	}//end constructorArgs()

	/**
	 * Invoke a private EventService method.
	 *
	 * @param EventService $service The service.
	 * @param string $method The method name.
	 * @param array $args Named arguments.
	 *
	 * @return mixed
	 */
	private function invoke(EventService $service, string $method, array $args): mixed {
		return (new ReflectionMethod(EventService::class, $method))->invokeArgs($service, $args);
	}//end invoke()

	/**
	 * A notificaties Source lookup that throws is answered as "not found", not propagated.
	 *
	 * @return void
	 */
	public function testNotificationsSourceLookupThatThrowsIsNotFound(): void {
		$this->objectService->expects($this->once())->method('find')
			->with('src-1', $this->callback(callback: static fn (ObjectFindOptions $o): bool => $o->schema === 'source'))
			->willThrowException(new RuntimeException('does not exist'));

		$service = new EventService(...$this->constructorArgs());

		$this->assertNull(actual: $this->invoke(service: $service, method: 'findNotificationsSource', args: ['sourceId' => 'src-1']));
	}//end testNotificationsSourceLookupThatThrowsIsNotFound()

	/**
	 * A broker dispatch over a non-array payload, headers and broker block publishes
	 * an empty CloudEvent with no headers and no settings, and records success.
	 *
	 * @return void
	 */
	public function testBrokerDispatchToleratesNonArrayShapes(): void {
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$transport = $this->createMock(originalClassName: BrokerTransportInterface::class);
		$transport->method('getId')->willReturn('kafka');
		$transport->method('describe')->willReturn(['id' => 'kafka']);
		$transport->expects($this->once())->method('publish')->willReturnCallback(
			function (BrokerPublication $publication, array $configuration): BrokerResult {
				$this->published = ['publication' => $publication, 'configuration' => $configuration];
				return BrokerResult::published('kafka');
			}
		);

		$saved = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function ($object, ObjectSaveOptions $options = new ObjectSaveOptions()) use (&$saved) {
				$saved[] = $object;
				return ObjectServiceMockBuilder::objectEntity($this, $object, 'msg-1');
			}
		);

		$service = new EventService(...$this->constructorArgs(registry: new BrokerTransportRegistry(logger: $logger, transports: [$transport])));

		$message = new ObjectEntity();
		$message->setUuid('msg-1');
		$message->setObject(['status' => 'pending', 'payload' => 'not-an-event', 'attempts' => 0]);

		$delivered = $this->invoke(
			service: $service,
			method: 'dispatchBrokerAction',
			args: [
				'delivery' => new ActionDelivery(
					message: $message,
					subscriptionData: ['protocolSettings' => ['headers' => 'X-A: b', 'broker' => 'kafka://bad']],
					action: ['kind' => 'broker', 'brokerId' => 'kafka', 'topic' => ' zaken ']
				),
			]
		);

		$this->assertTrue(condition: $delivered);
		$this->assertNotNull(actual: $this->published);
		$this->assertSame(expected: [], actual: $this->published['publication']->getCloudEvent());
		$this->assertSame(expected: [], actual: $this->published['publication']->getHeaders());
		$this->assertSame(expected: 'zaken', actual: $this->published['publication']->getTopic());
		$this->assertSame(expected: [], actual: $this->published['configuration']);
		$this->assertNotEmpty(actual: $saved, message: 'The delivery success is recorded on the message.');
		$this->assertSame(expected: 'delivered', actual: end($saved)['status']);
	}//end testBrokerDispatchToleratesNonArrayShapes()

	/**
	 * A delivery request naming a target Source makes the route's subscription before routing.
	 *
	 * @return void
	 */
	public function testIngestNamingATargetSourceEnsuresTheRouteSubscription(): void {
		$order = [];
		$this->objectService->method('findAll')->willReturnCallback(
			function (array $config = []) use (&$order) {
				$order[] = 'findAll:' . ($config['filters']['reference'] ?? '');
				return ['results' => [], 'total' => 0];
			}
		);
		$this->objectService->method('saveObject')->willReturnCallback(
			function ($object, ObjectSaveOptions $options = new ObjectSaveOptions()) use (&$order) {
				$order[] = 'save:' . $options->target->schema . ':' . ($object['reference'] ?? '');
				return ObjectServiceMockBuilder::objectEntity($this, $object, 'obj-' . count($order));
			}
		);

		$service = $this->getMockBuilder(className: EventService::class)
			->setConstructorArgs(arguments: $this->constructorArgs())
			->onlyMethods(['processEvent'])
			->getMock();
		$service->expects($this->once())->method('processEvent')->willReturnCallback(
			static function () use (&$order): array {
				$order[] = 'processEvent';
				return [];
			}
		);

		$answer = $service->ingestDeliveryRequest(
			new DeliveryRequestedEvent(
				sourceApp: 'dossiq',
				subjectRegister: 'dossiq',
				subjectSchema: 'case',
				subjectId: 'case-1',
				subjectLabel: 'Kapvergunning',
				deliveryKind: 'notice',
				channel: 'webhook',
				payload: [RequestedSourceRoute::TARGET_KEY => 'src-9', 'body' => ['a' => 1]],
				correlationId: 'corr-1',
			)
		);

		$this->assertNull(actual: $answer['refusal']);
		$this->assertContains(needle: 'findAll:' . RequestedSourceRoute::SUBSCRIPTION_REFERENCE, haystack: $order);
		$this->assertContains(needle: 'save:event_subscription:' . RequestedSourceRoute::SUBSCRIPTION_REFERENCE, haystack: $order);
		$this->assertLessThan(
			expected: array_search('processEvent', $order, true),
			actual: array_search('save:event_subscription:' . RequestedSourceRoute::SUBSCRIPTION_REFERENCE, $order, true),
			message: 'The subscription exists before the event is routed.'
		);
	}//end testIngestNamingATargetSourceEnsuresTheRouteSubscription()
}//end class

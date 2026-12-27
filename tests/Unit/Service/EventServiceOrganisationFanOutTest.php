<?php

/**
 * An object event reaches only the subscriptions of the object's organisation.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-17-integriq-tenant-scoping/specs/tenant-scoping/spec.md#requirement-a-user-only-reaches-their-own-organisations-integriq-objects-req-ten-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\Event\EventLoopGuard;
use OCA\Integriq\Service\EventService;
use OCA\Integriq\Service\EngineFlowRunnerInterface;
use OCA\Integriq\Service\JobService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Service\WebhookSignatureService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\Http\Client\IClientService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use OCA\Integriq\Tests\Support\LegacyObjectArgs;

/**
 * The fan-out reads the subscriptions of every organisation in system context,
 * so the organisation check sits in the match. Three pull subscriptions: one of
 * organisation A, one of B, one created before multitenancy (no organisation).
 */
class EventServiceOrganisationFanOutTest extends TestCase {

	/**
	 * Organisation A.
	 *
	 * @var string
	 */
	private const ORG_A = '0a0a0a0a-0000-4000-8000-00000000000a';

	/**
	 * Organisation B.
	 *
	 * @var string
	 */
	private const ORG_B = '0b0b0b0b-0000-4000-8000-00000000000b';

	/**
	 * Every saved object per schema.
	 *
	 * @var array<string, array<int, ObjectEntity>>
	 */
	private array $rows = [];

	/**
	 * The service under test.
	 *
	 * @var EventService
	 */
	private EventService $service;

	/**
	 * Build the service over a store that holds the three subscriptions.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->rows['event_subscription'] = [
			$this->subscription(uuid: 'sub-a', organisation: self::ORG_A),
			$this->subscription(uuid: 'sub-b', organisation: self::ORG_B),
			$this->subscription(uuid: 'sub-none', organisation: null),
		];

		$objectService = ObjectServiceMockBuilder::make($this);
		$objectService->method('findAll')->willReturnCallback(
			fn (array $config = []): array => ['results' => ($this->rows[(string)($config['filters']['schema'] ?? '')] ?? [])]
		);

		$names = array_map(
			static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
			LegacyObjectArgs::parameters(ObjectService::class, 'saveObject')
		);
		$objectService->method('saveObject')->willReturnCallback(
			function (...$args) use ($names): ObjectEntity {
				$args = LegacyObjectArgs::positional(method: 'saveObject', args: $args);
				$named = array_combine(array_slice($names, 0, count($args)), $args);
				$entity = new ObjectEntity();
				$entity->setUuid('saved-' . count($this->rows, COUNT_RECURSIVE));
				$body = [];
				if (is_array($args[0]) === true) {
					$body = $args[0];
				}

				$entity->setObject($body);
				$this->rows[(string)($named['schema'] ?? '')][] = $entity;

				return $entity;
			}
		);

		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$this->service = new EventService(
			objectService: $objectService,
			clientService: $this->createMock(originalClassName: IClientService::class),
			logger: $logger,
			signatureService: new WebhookSignatureService(logger: $logger),
			synchronizationService: $this->createMock(originalClassName: SynchronizationService::class),
			jobService: $this->createMock(originalClassName: JobService::class),
			callService: $this->createMock(originalClassName: CallService::class),
			engineFlowRunner: $this->createMock(originalClassName: EngineFlowRunnerInterface::class),
		);
	}//end setUp()

	/**
	 * A pull subscription that matches every event.
	 *
	 * @param string      $uuid         The subscription uuid.
	 * @param string|null $organisation The owning organisation, or null for none.
	 *
	 * @return ObjectEntity
	 */
	private function subscription(string $uuid, ?string $organisation): ObjectEntity {
		$subscription = new ObjectEntity();
		$subscription->setUuid($uuid);
		$subscription->setObject(['style' => 'pull', 'status' => 'active']);
		if ($organisation !== null) {
			$subscription->setOrganisation($organisation);
		}

		return $subscription;
	}//end subscription()

	/**
	 * The subscriptions that got a message.
	 *
	 * @param array<int, ObjectEntity> $messages The created messages.
	 *
	 * @return array<int, string>
	 */
	private function subscribers(array $messages): array {
		$subscribers = array_map(static fn (ObjectEntity $message): string => (string)$message->getObject()['subscription'], $messages);
		sort($subscribers);

		return $subscribers;
	}//end subscribers()

	/**
	 * Organisation A's object write reaches A's subscription and the one without an organisation, never B's.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/tenant-scoping/spec.md#scenario-logs-and-events-stay-within-the-organisation
	 */
	public function testAnObjectEventReachesOnlyItsOwnOrganisation(): void {
		$object = new ObjectEntity();
		$object->setUuid('case-1');
		$object->setObject(['type' => 'case', 'title' => 'Bezwaar 2026-17']);
		$object->setOrganisation(self::ORG_A);

		$this->service->handleObjectCreated($object);

		$event = $this->rows['event'][0];
		$this->assertSame(expected: self::ORG_A, actual: $event->getObject()[EventService::ORGANISATION_ATTRIBUTE]);
		$this->assertSame(expected: ['sub-a', 'sub-none'], actual: $this->subscribers(messages: $this->rows['event_message']));
	}//end testAnObjectEventReachesOnlyItsOwnOrganisation()

	/**
	 * An update and a delete are kept to the organisation the same way.
	 *
	 * @return void
	 */
	public function testUpdatesAndDeletesStayInTheirOrganisation(): void {
		$old = new ObjectEntity();
		$old->setUuid('case-2');
		$old->setObject(['type' => 'case']);
		$new = new ObjectEntity();
		$new->setUuid('case-2');
		$new->setObject(['type' => 'case', 'status' => 'closed']);
		$new->setOrganisation(self::ORG_B);

		$this->service->handleObjectUpdated($old, $new);
		$this->service->handleObjectDeleted($new);

		$this->assertSame(expected: ['sub-b', 'sub-b', 'sub-none', 'sub-none'], actual: $this->subscribers(messages: $this->rows['event_message']));
	}//end testUpdatesAndDeletesStayInTheirOrganisation()

	/**
	 * An event that names no organisation, such as a system event, still reaches every subscription.
	 *
	 * @return void
	 */
	public function testAnEventWithoutAnOrganisationReachesEverySubscription(): void {
		$messages = $this->service->emitCloudEvent(type: 'nl.conduction.test', source: 'integriq', subject: null, data: []);

		$this->assertSame(expected: ['sub-a', 'sub-b', 'sub-none'], actual: $this->subscribers(messages: $messages));
	}//end testAnEventWithoutAnOrganisationReachesEverySubscription()

	/**
	 * Every stored event and event message carries the loop marker.
	 *
	 * The first message on an instance has no sibling to resolve its schema id
	 * from, so the marker is the only thing that stops CloudEventListener
	 * turning it into two more CloudEvents (walked live on Nextcloud 34).
	 *
	 * @spec openspec/changes/archive/2026-11-29-stop-cloudevent-recursion/tasks.md
	 *
	 * @return void
	 */
	public function testEveryStoredEventAndMessageCarriesTheLoopMarker(): void {
		$object = new ObjectEntity();
		$object->setUuid('case-3');
		$object->setObject(['type' => 'case']);
		$object->setOrganisation(self::ORG_A);

		$this->service->handleObjectCreated($object);

		$this->assertNotEmpty(actual: $this->rows['event_message']);
		foreach (['event', 'event_message'] as $schema) {
			foreach ($this->rows[$schema] as $row) {
				$this->assertSame(
					expected: EventLoopGuard::MARKER_VALUE,
					actual: ($row->getObject()[EventLoopGuard::MARKER_KEY] ?? null),
					message: $schema . ' rows are this app\'s own output'
				);
			}
		}
	}//end testEveryStoredEventAndMessageCarriesTheLoopMarker()

}//end class

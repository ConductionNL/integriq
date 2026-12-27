<?php

/**
 * A delivery is routed once per channel and channel message id (#2140).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Intake
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Intake;

use OCA\Integriq\Intake\HeldMessageFiles;
use OCA\Integriq\Intake\InboundMessage;
use OCA\Integriq\Intake\IntakeRoutingService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests IntakeRoutingService::routeOnce().
 *
 * @spec openspec/specs/intake-channels/spec.md
 */
class IntakeRouteOnceTest extends TestCase {

	/**
	 * The stored messages findAll() answers with.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $stored = [];

	/**
	 * Whether reading the stored messages fails.
	 *
	 * @var boolean
	 */
	private bool $readFails = false;

	/**
	 * Every payload the service saved, in order.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $saved = [];

	/**
	 * Raw rows findAll() answers ahead of the stored entities.
	 *
	 * @var array<int,mixed>
	 */
	private array $rawRows = [];

	/**
	 * The filters of every findAll() call, in order.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $filters = [];

	/**
	 * The service under test.
	 *
	 * @var IntakeRoutingService
	 */
	private IntakeRoutingService $service;

	/**
	 * Set up the service with recording doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$objects = ObjectServiceMockBuilder::make(test: $this);
		$objects->method('findAll')->willReturnCallback(
			function (array $config = []): array {
				$this->filters[] = ($config['filters'] ?? []);
				if ($this->readFails === true) {
					throw new RuntimeException(message: 'store down');
				}

				if (($config['filters']['schema'] ?? '') !== IntakeRoutingService::SCHEMA_MESSAGE) {
					return ['results' => [], 'total' => 0];
				}

				$rows = [];
				foreach ($this->stored as $index => $message) {
					$rows[] = ObjectServiceMockBuilder::objectEntity(test: $this, body: $message, uuid: 'earlier-' . $index);
				}

				$rows = array_merge($this->rawRows, $rows);

				return ['results' => $rows, 'total' => count($rows)];
			}
		);
		$objects->method('saveObject')->willReturnCallback(
			function (array $object) {
				$this->saved[] = $object;
				return ObjectServiceMockBuilder::objectEntity(test: $this, body: $object, uuid: 'new-uuid');
			}
		);

		$heldFiles = $this->createMock(originalClassName: HeldMessageFiles::class);
		$heldFiles->method('keep')->willReturnArgument(2);

		$this->service = new IntakeRoutingService(
			objectService: $objects,
			eventDispatcher: $this->createMock(originalClassName: IEventDispatcher::class),
			schemaMapper: $this->createMock(originalClassName: SchemaMapper::class),
			logger: $this->createMock(originalClassName: LoggerInterface::class),
			heldFiles: $heldFiles,
		);

	}//end setUp()

	/**
	 * A Teams message with the given channel id.
	 *
	 * @param string $externalId The channel's id for the message.
	 * @param string $channel    The channel.
	 *
	 * @return InboundMessage The message.
	 */
	private static function message(string $externalId, string $channel='teams'): InboundMessage {
		return new InboundMessage(
			channelId: $channel,
			externalId: $externalId,
			correspondent: ['id' => 'aad-1', 'name' => 'Jan'],
			text: 'Graag een afspraak',
		);

	}//end message()

	/**
	 * A replayed delivery answers the first outcome and routes nothing.
	 *
	 * @return void
	 */
	public function testARepeatAnswersTheFirstOutcome(): void {
		$this->stored = [['channelId' => 'teams', 'externalId' => 'a1', 'status' => 'routed', 'targetRef' => 'case-7']];

		$answer = $this->service->routeOnce(message: self::message(externalId: 'a1'));

		$this->assertSame(expected: 'earlier-0', actual: $answer->getUuid());
		$this->assertSame(expected: [], actual: $this->saved);
		$this->assertSame(expected: 'teams', actual: $this->filters[0]['channelId']);
		$this->assertSame(expected: 'a1', actual: $this->filters[0]['externalId']);

	}//end testARepeatAnswersTheFirstOutcome()

	/**
	 * A held first delivery is an outcome too: the repeat is not routed again.
	 *
	 * @return void
	 */
	public function testAHeldFirstDeliveryAnswersTheRepeat(): void {
		$this->stored = [['channelId' => 'teams', 'externalId' => 'a1', 'status' => 'held', 'reason' => 'No routing rule matched']];

		$answer = $this->service->routeOnce(message: self::message(externalId: 'a1'));

		$this->assertSame(expected: 'earlier-0', actual: $answer->getUuid());
		$this->assertSame(expected: [], actual: $this->saved);

	}//end testAHeldFirstDeliveryAnswersTheRepeat()

	/**
	 * A row that is not an object entity is passed over, even when its data
	 * would match; the entity after it is the earlier delivery.
	 *
	 * @return void
	 */
	public function testARowThatIsNotAnEntityIsPassedOver(): void {
		$this->rawRows = [['channelId' => 'teams', 'externalId' => 'a1', 'status' => 'routed'], null];
		$this->stored  = [['channelId' => 'teams', 'externalId' => 'a1', 'status' => 'routed', 'targetRef' => 'case-7']];

		$answer = $this->service->routeOnce(message: self::message(externalId: 'a1'));

		$this->assertSame(expected: 'earlier-0', actual: $answer->getUuid());
		$this->assertSame(expected: [], actual: $this->saved);

	}//end testARowThatIsNotAnEntityIsPassedOver()

	/**
	 * What counts as a new message: another id, another channel, a message
	 * whose routing broke off, or one without an id.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/intake-channels/spec.md#scenario-the-same-id-on-another-channel-is-another-message
	 */
	public function testEverythingElseIsRoutedAsNew(): void {
		$this->stored = [
			['channelId' => 'teams', 'externalId' => 'a2', 'status' => 'routed'],
			['channelId' => 'messaging', 'externalId' => 'a1', 'status' => 'routed'],
			['channelId' => 'teams', 'externalId' => 'a1', 'status' => 'received'],
			['channelId' => 'teams', 'externalId' => 'a1', 'status' => 'failed'],
		];

		$this->service->routeOnce(message: self::message(externalId: 'a1'));
		$this->assertSame(expected: 'a1', actual: $this->saved[0]['externalId']);

		$this->saved   = [];
		$this->filters = [];
		$this->service->routeOnce(message: self::message(externalId: ''));
		$this->assertNotSame(expected: [], actual: $this->saved);
		foreach ($this->filters as $filter) {
			$this->assertNotSame(expected: IntakeRoutingService::SCHEMA_MESSAGE, actual: ($filter['schema'] ?? ''));
		}

	}//end testEverythingElseIsRoutedAsNew()

	/**
	 * A store that cannot be read routes the message as before, not refuses it.
	 *
	 * @return void
	 */
	public function testAnUnreadableStoreRoutesAsNew(): void {
		$this->readFails = true;

		try {
			$this->service->routeOnce(message: self::message(externalId: 'a1'));
		} catch (RuntimeException) {
			// The rules read fails too in this double; the message was stored first.
		}

		$this->assertSame(expected: 'a1', actual: ($this->saved[0]['externalId'] ?? null));

	}//end testAnUnreadableStoreRoutesAsNew()
}//end class

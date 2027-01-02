<?php

/**
 * Integriq — a letter sent through a mock-mode Berichtenbox source, end to end.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\DigitalPost
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\DigitalPost;

use OCA\Integriq\Adapters\Berichtenbox\BerichtenboxClientMock;
use OCA\Integriq\Adapters\Berichtenbox\BerichtenboxLetterBuilder;
use OCA\Integriq\Event\DigitalPostDeliveredEvent;
use OCA\Integriq\Event\DigitalPostSendRequestedEvent;
use OCA\Integriq\Service\ConnectionStore;
use OCA\Integriq\Service\DigitalPost\BerichtenboxProvider;
use OCA\Integriq\Service\DigitalPost\DigitalPostAccount;
use OCA\Integriq\Service\DigitalPost\DigitalPostProviderRegistry;
use OCA\Integriq\Service\DigitalPost\DigitalPostResult;
use OCA\Integriq\Service\DigitalPost\DigitalPostService;
use OCA\Integriq\Tests\Helpers\OptOutFixture;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\IUser;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * REQ-DPA-002 and REQ-DPA-005: the scenario "dossiq sends a letter from a case",
 * proven with the real Berichtenbox provider over the mock client instead of a
 * doubled provider.
 *
 * @spec openspec/specs/digital-post-adapter/spec.md#scenario-dossiq-sends-a-letter-from-a-case
 */
class DigitalPostMockRoundTripTest extends TestCase {
	/**
	 * Every object saved through the doubled object service.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $saved = [];

	/**
	 * Every event the doubled dispatcher saw.
	 *
	 * @var array<int,Event>
	 */
	private array $dispatched = [];

	/**
	 * Reset the recorders.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->saved = [];
		$this->dispatched = [];
	}//end setUp()

	/**
	 * The service over the real Berichtenbox provider on the mock client and a mock-mode source.
	 *
	 * @return DigitalPostService The service under test.
	 */
	private function service(): DigitalPostService {
		$provider = new BerichtenboxProvider(new BerichtenboxClientMock(), $this->createMock(LoggerInterface::class), new BerichtenboxLetterBuilder());

		$source = $this->createMock(ObjectEntity::class);
		$source->method('getObject')->willReturn(
			['configuration' => ['providerId' => 'berichtenbox', 'certificateRef' => 'pki', 'senderOin' => '00000001234567890000']]
		);
		$store = $this->getMockBuilder(ConnectionStore::class)
			->disableOriginalConstructor()
			->onlyMethods(['findSourceBySlug', 'readSourceRaw'])
			->getMock();
		$store->method('readSourceRaw')->willReturnArgument(0);
		$store->method('findSourceBySlug')->willReturn($source);

		$objectService = $this->createMock(OrObjectService::class);
		$objectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options = new ObjectSaveOptions()) {
				$this->saved[] = $object;
				$entity = $this->createMock(ObjectEntity::class);
				$entity->method('getUuid')->willReturn(($options->uuid ?? 'msg-1'));

				return $entity;
			}
		);

		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			function (Event $event): void {
				$this->dispatched[] = $event;
			}
		);

		$account = $this->getMockBuilder(DigitalPostAccount::class)
			->disableOriginalConstructor()
			->onlyMethods(['resolve', 'runAs'])
			->getMock();
		$account->method('resolve')->willReturn($this->createMock(IUser::class));
		$account->method('runAs')->willReturnCallback(static fn (IUser $user, callable $operation): mixed => $operation());

		return new DigitalPostService(
			new DigitalPostProviderRegistry([$provider]),
			$store,
			$objectService,
			$dispatcher,
			$this->createMock(LoggerInterface::class),
			(new OptOutFixture($this, $this->createMock(IDBConnection::class)))->gate(),
			$account
		);
	}//end service()

	/**
	 * A letter from a case app to a BSN recipient, with one PDF.
	 *
	 * @return DigitalPostSendRequestedEvent The request.
	 */
	private function request(): DigitalPostSendRequestedEvent {
		return new DigitalPostSendRequestedEvent(
			'dossiq',
			'berichtenbox-source',
			'999993653',
			'Uw aanvraag',
			'Beste heer De Vries,',
			[['name' => 'besluit.pdf', 'content' => "%PDF-1.4\n%%EOF"]],
			'behandelaar1',
			'corr-1'
		);
	}//end request()

	/**
	 * A mock-mode send stores the letter as `sent`, marked simulated, and answers with its id.
	 *
	 * @return void
	 */
	public function testAMockModeSendStoresASimulatedSentLetter(): void {
		$event = $this->request();

		$this->service()->handleSendRequest($event);

		$this->assertTrue($event->isHandled());
		$this->assertSame('msg-1', $event->getMessageId());
		$this->assertNull($event->getRefusal());
		$stored = end($this->saved);
		$this->assertSame(DigitalPostResult::STATUS_SENT, $stored['status']);
		$this->assertTrue($stored['simulated'], 'The mock never pretends the letter left the instance.');
		$this->assertNotSame('', (string)$stored['providerReference'], 'The letter keeps the id its status is polled by.');
		$this->assertCount(1, $stored['attachments']);
	}//end testAMockModeSendStoresASimulatedSentLetter()

	/**
	 * A later status poll leaves a mock-mode letter `sent`: no change, no second event.
	 *
	 * @return void
	 */
	public function testALaterStatusPollNeverDeliversASimulatedLetter(): void {
		$service = $this->service();
		$service->handleSendRequest($this->request());
		$stored = end($this->saved);
		$this->assertCount(1, $this->dispatched, 'The send itself announces the new status once.');

		$changed = $service->pollStatuses(
			[
				[
					'uuid' => 'msg-1',
					'providerId' => 'berichtenbox',
					'providerReference' => $stored['providerReference'],
					'status' => $stored['status'],
					'requestedBy' => 'behandelaar1',
					'sourceId' => 'berichtenbox-source',
				],
			]
		);

		$this->assertSame(0, $changed);
		$this->assertCount(1, $this->dispatched, 'No delivered event follows a poll of a simulated letter.');
		$this->assertInstanceOf(DigitalPostDeliveredEvent::class, $this->dispatched[0]);
		$this->assertSame(DigitalPostResult::STATUS_SENT, $this->dispatched[0]->getStatus());
	}//end testALaterStatusPollNeverDeliversASimulatedLetter()
}//end class

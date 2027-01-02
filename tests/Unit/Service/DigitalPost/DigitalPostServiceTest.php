<?php

/**
 * Integriq — digital post send, status and inbound tests.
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

use OCA\Integriq\BackgroundJob\DigitalPostInboundJob;
use OCA\Integriq\Event\DigitalPostDeliveredEvent;
use OCA\Integriq\Event\DigitalPostSendRequestedEvent;
use OCA\Integriq\Service\ConnectionStore;
use OCA\Integriq\Service\DigitalPost\DigitalPostAccount;
use OCA\Integriq\Service\DigitalPost\DigitalPostProviderInterface;
use OCA\Integriq\Service\DigitalPost\DigitalPostProviderRegistry;
use OCA\Integriq\Service\DigitalPost\DigitalPostResult;
use OCA\Integriq\Service\DigitalPost\DigitalPostService;
use OCA\Integriq\Service\Mail\IntakeDocumentDispatcher;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCA\Integriq\Tests\Helpers\OptOutFixture;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * REQ-DPA-002 and REQ-DPA-003.
 *
 * @spec openspec/specs/digital-post-adapter/spec.md#requirement-a-send-is-a-typed-command-with-a-tracked-message-req-dpa-002
 */
class DigitalPostServiceTest extends TestCase {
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
	 * Whether the doubled object service refuses every write.
	 *
	 * @var bool
	 */
	private bool $failSaves = false;

	/**
	 * The uuid the doubled object service gives a new object.
	 *
	 * @var string
	 */
	private string $newUuid = 'msg-1';

	/**
	 * The opt-out services, once built.
	 *
	 * @var OptOutFixture|null
	 */
	private ?OptOutFixture $optOuts = null;

	/**
	 * Reset the recorders.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->saved = [];
		$this->dispatched = [];
		$this->failSaves = false;
		$this->optOuts = null;
	}//end setUp()

	/**
	 * A provider double answering with one canned result.
	 *
	 * @param string $providerId The provider id.
	 * @param DigitalPostResult|null $result What send() answers.
	 *
	 * @return DigitalPostProviderInterface The double.
	 */
	private function provider(string $providerId, ?DigitalPostResult $result = null): DigitalPostProviderInterface {
		$provider = $this->createMock(DigitalPostProviderInterface::class);
		$provider->method('getProviderId')->willReturn($providerId);
		$provider->method('send')->willReturn(
			($result ?? DigitalPostResult::accepted(DigitalPostResult::STATUS_SENT, 'ref-1'))
		);

		return $provider;
	}//end provider()

	/**
	 * Build the service over a configured source.
	 *
	 * @param DigitalPostProviderInterface $provider The binding.
	 * @param array<string,mixed>|string|null $sourceConfig The source configuration (an array, or as stored JSON text), or null for no such source.
	 *
	 * @return DigitalPostService The service under test.
	 */
	private function service(DigitalPostProviderInterface $provider, array|string|null $sourceConfig): DigitalPostService {
		$store = $this->getMockBuilder(ConnectionStore::class)
			->disableOriginalConstructor()
			->onlyMethods(['findSourceBySlug', 'readSourceRaw'])
			->getMock();
		$store->method('readSourceRaw')->willReturnArgument(0);

		if ($sourceConfig === null) {
			$store->method('findSourceBySlug')->willReturn(null);
		} else {
			$source = $this->createMock(ObjectEntity::class);
			$source->method('getObject')->willReturn(['configuration' => $sourceConfig]);
			$store->method('findSourceBySlug')->willReturn($source);
		}

		$objectService = $this->createMock(OrObjectService::class);
		$objectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options = new ObjectSaveOptions()) {
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				if ($this->failSaves === true) {
					throw new \RuntimeException('OpenRegister refused the write');
				}

				$this->saved[] = $object;
				$entity = $this->createMock(ObjectEntity::class);
				$entity->method('getUuid')->willReturn(($uuid ?? $this->newUuid));

				return $entity;
			}
		);

		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			function (Event $event): void {
				$this->dispatched[] = $event;
			}
		);

		return new DigitalPostService(
			new DigitalPostProviderRegistry([$provider]),
			$store,
			$objectService,
			$dispatcher,
			$this->createMock(LoggerInterface::class),
			$this->optOuts()->gate(),
			$this->account()
		);
	}//end service()

	/**
	 * A digital post account that is always usable and runs the operation as given.
	 *
	 * The account itself is covered by DigitalPostServiceAccountTest.
	 *
	 * @return DigitalPostAccount
	 */
	private function account(): DigitalPostAccount {
		$account = $this->getMockBuilder(DigitalPostAccount::class)
			->disableOriginalConstructor()
			->onlyMethods(['resolve', 'runAs'])
			->getMock();
		$account->method('resolve')->willReturn($this->createMock(IUser::class));
		$account->method('runAs')->willReturnCallback(static fn (IUser $user, callable $operation): mixed => $operation());

		return $account;
	}//end account()

	/**
	 * The opt-out services over in-memory tables, one per test.
	 *
	 * @return OptOutFixture The fixture.
	 */
	private function optOuts(): OptOutFixture {
		if ($this->optOuts === null) {
			$this->optOuts = new OptOutFixture($this, $this->createMock(IDBConnection::class));
		}

		return $this->optOuts;
	}//end optOuts()

	/**
	 * A case update to an opted-out recipient on that case is refused before
	 * the provider is called; the event carries the refusal code.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-opt-out-authority/spec.md#scenario-a-digital-post-case-update-to-an-opted-out-recipient-is-refused
	 */
	public function testADigitalPostCaseUpdateToAnOptedOutRecipientIsRefused(): void {
		$provider = $this->provider('berichtenbox');
		$provider->expects($this->never())->method('send');
		$service = $this->service($provider, ['providerId' => 'berichtenbox']);
		$key = $this->optOuts()->recipientKey()->hashBsn('999993653');
		$this->optOuts()->registry()->record(['address' => $key, 'state' => 'opted-out', 'scope' => 'case', 'ref' => 'Z-2026-001']);
		$event = $this->request(category: 'case-update', caseRef: 'Z-2026-001');

		$service->handleSendRequest($event);

		$this->assertTrue($event->isHandled());
		$this->assertSame('opted-out', $event->getRefusal()['code']);
		$this->assertSame([], $this->saved, 'no letter is stored or sent');

	}//end testADigitalPostCaseUpdateToAnOptedOutRecipientIsRefused()

	/**
	 * A recipient opted out at instance scope is refused for a case update
	 * before the Berichtenbox provider (and so its subscription check) is reached.
	 *
	 * @spec openspec/specs/digital-post-adapter/spec.md#scenario-an-opted-out-case-update-is-refused-before-the-subscription-check
	 *
	 * @return void
	 */
	public function testAnInstanceWideOptOutRefusesACaseUpdateBeforeTheProvider(): void {
		$provider = $this->provider('berichtenbox');
		$provider->expects($this->never())->method('send');
		$service = $this->service($provider, ['providerId' => 'berichtenbox']);
		$key = $this->optOuts()->recipientKey()->hashBsn('999993653');
		$this->optOuts()->registry()->record(['address' => $key, 'state' => 'opted-out', 'scope' => 'instance', 'ref' => '']);
		$event = $this->request(category: 'case-update', caseRef: 'Z-2026-002');
		$service->handleSendRequest($event);
		$this->assertTrue($event->isHandled());
		$this->assertSame('opted-out', $event->getRefusal()['code']);
		$this->assertSame([], $this->saved, 'no letter is stored or sent');
	}//end testAnInstanceWideOptOutRefusesACaseUpdateBeforeTheProvider()

	/**
	 * A besluit to an opted-out recipient goes out without a link, and the
	 * log holds an override entry.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-opt-out-authority/spec.md#scenario-a-digital-post-besluit-goes-out-despite-an-opt-out
	 */
	public function testADigitalPostBesluitGoesOutDespiteAnOptOut(): void {
		$service = $this->service($this->provider('berichtenbox'), ['providerId' => 'berichtenbox']);
		$this->optOuts()->registry()->record(['address' => '999993653', 'channel' => 'digital-post', 'state' => 'opted-out', 'scope' => 'instance']);
		$event = $this->request(category: 'besluit', caseRef: 'Z-2026-001');

		$service->handleSendRequest($event);

		$this->assertNull($event->getRefusal());
		$this->assertSame('msg-1', $event->getMessageId());
		$this->assertSame('Beste heer De Vries,', $this->saved[0]['body'], 'no unsubscribe line on a besluit');
		$this->assertCount(1, $this->optOuts()->log->ofKind('override'));
		$row = array_values($this->optOuts()->table->rows)[0];
		$this->assertStringStartsWith('bsn:', $row->getAddress());

	}//end testADigitalPostBesluitGoesOutDespiteAnOptOut()

	/**
	 * A besluit overrides the opt-out, but the provider still refuses an
	 * unsubscribed citizen, and the override is logged.
	 *
	 * @spec openspec/specs/digital-post-adapter/spec.md#scenario-a-besluit-overrides-the-opt-out-and-still-needs-a-subscription
	 *
	 * @return void
	 */
	public function testABesluitOverridesTheOptOutAndStillNeedsASubscription(): void {
		$refused = DigitalPostResult::refused('The citizen is not subscribed', 'not_subscribed');
		$provider = $this->provider('berichtenbox', $refused);
		$service = $this->service($provider, ['providerId' => 'berichtenbox']);
		$this->optOuts()->registry()->record(['address' => '999993653', 'channel' => 'digital-post', 'state' => 'opted-out', 'scope' => 'instance']);
		$event = $this->request(category: 'besluit', caseRef: 'Z-2026-001');

		$service->handleSendRequest($event);

		$this->assertSame('not_subscribed', $event->getRefusal()['code']);
		$this->assertNotSame('opted-out', $event->getRefusal()['code']);
		$this->assertCount(1, $this->optOuts()->log->ofKind('override'));
	}//end testABesluitOverridesTheOptOutAndStillNeedsASubscription()

	/**
	 * A case update to someone with no opt-out carries the link in the body;
	 * an event built without a category (dossiq today) reads as service.
	 *
	 * @return void
	 */
	public function testADigitalPostWithoutACategoryCarriesTheLink(): void {
		$service = $this->service($this->provider('berichtenbox'), ['providerId' => 'berichtenbox']);
		$event = $this->request();
		$this->assertSame('service', $event->getCategory());

		$service->handleSendRequest($event);

		$this->assertStringContainsString('Geen berichten meer ontvangen: https://gem.nl/index.php/apps/integriq/unsubscribe/v3.', $this->saved[0]['body']);
		$this->assertStringNotContainsString('999993653', substr($this->saved[0]['body'], strlen('Beste heer De Vries,')));

	}//end testADigitalPostWithoutACategoryCarriesTheLink()

	/**
	 * A send request from another app.
	 *
	 * @return DigitalPostSendRequestedEvent The event.
	 */
	private function request(?string $category = null, string $caseRef = ''): DigitalPostSendRequestedEvent {
		if ($category === null) {
			// The shape dossiq dispatches today: no category, no case.
			return new DigitalPostSendRequestedEvent(
				'dossiq',
				'berichtenbox-source',
				'999993653',
				'Uw aanvraag',
				'Beste heer De Vries,',
				[['name' => 'besluit.pdf', 'url' => 'https://example.test/besluit.pdf']],
				'behandelaar1',
				'corr-1'
			);
		}

		return new DigitalPostSendRequestedEvent(
			'dossiq',
			'berichtenbox-source',
			'999993653',
			'Uw aanvraag',
			'Beste heer De Vries,',
			[['name' => 'besluit.pdf', 'url' => 'https://example.test/besluit.pdf']],
			'behandelaar1',
			'corr-1',
			$category,
			$caseRef
		);
	}//end request()

	/**
	 * A case app sends a letter: the message exists, the result slot carries
	 * its id, and the status change is announced.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/digital-post-adapter/spec.md#scenario-dossiq-sends-a-letter-from-a-case
	 */
	public function testACaseAppSendsALetterAndGetsTheMessageId(): void {
		$service = $this->service(
			$this->provider('berichtenbox'),
			['providerId' => 'berichtenbox', 'certificateRef' => 'pki', 'senderOin' => '000']
		);
		$event = $this->request();

		$service->handleSendRequest($event);

		$this->assertTrue($event->isHandled());
		$this->assertSame('msg-1', $event->getMessageId());
		$this->assertNull($event->getRefusal());

		$this->assertCount(2, $this->saved, 'The message is stored before the provider is called, and updated after.');
		$this->assertSame(DigitalPostResult::STATUS_QUEUED, $this->saved[0]['status']);
		$this->assertSame(DigitalPostResult::STATUS_SENT, $this->saved[1]['status']);

		$this->assertCount(1, $this->dispatched);
		$this->assertInstanceOf(DigitalPostDeliveredEvent::class, $this->dispatched[0]);
		$this->assertSame('behandelaar1', $this->dispatched[0]->getRequestedBy());
	}//end testACaseAppSendsALetterAndGetsTheMessageId()

	/**
	 * A failed send keeps the letter, with its attachments, and reports the
	 * provider's reason.
	 *
	 * @spec openspec/specs/digital-post-adapter/spec.md#scenario-a-failed-send-keeps-the-letter
	 *
	 * @return void
	 */
	public function testAFailedSendKeepsTheLetterAndItsAttachments(): void {
		$service = $this->service(
			$this->provider('berichtenbox', DigitalPostResult::refused('Ontvanger heeft geen Berichtenbox')),
			['providerId' => 'berichtenbox']
		);
		$event = $this->request();

		$service->handleSendRequest($event);

		$stored = end($this->saved);
		$this->assertSame(DigitalPostResult::STATUS_FAILED, $stored['status']);
		$this->assertSame('Ontvanger heeft geen Berichtenbox', $stored['lastError']);
		$this->assertCount(1, $stored['attachments'], 'The PDF is still attached, so the letter can be retried.');

		$this->assertNotNull($event->getRefusal());
		$this->assertSame('provider_refused', $event->getRefusal()['code']);
		$this->assertNull($event->getMessageId(), 'A refusal and a message id are never both returned.');
	}//end testAFailedSendKeepsTheLetterAndItsAttachments()

	/**
	 * A request naming a source nobody configured is refused, and nothing is
	 * stored.
	 *
	 * @return void
	 */
	public function testARequestForAnUnknownSourceIsRefused(): void {
		$service = $this->service($this->provider('berichtenbox'), null);
		$event = $this->request();

		$service->handleSendRequest($event);

		$this->assertTrue($event->isHandled());
		$this->assertSame('unknown_source', $event->getRefusal()['code']);
		$this->assertSame([], $this->saved);
	}//end testARequestForAnUnknownSourceIsRefused()

	/**
	 * A source naming a provider nothing answers to is refused, naming the
	 * providers that do exist.
	 *
	 * @return void
	 */
	public function testASourceNamingAnUnknownProviderIsRefused(): void {
		$service = $this->service($this->provider('log'), ['providerId' => 'carrier-pigeon']);
		$event = $this->request();

		$service->handleSendRequest($event);

		$this->assertSame('unknown_provider', $event->getRefusal()['code']);
		$this->assertStringContainsString('carrier-pigeon', $event->getRefusal()['reason']);
		$this->assertSame([], $this->saved, 'Nothing is tracked for a letter that could never be sent.');
	}//end testASourceNamingAnUnknownProviderIsRefused()

	/**
	 * A status poll that finds a change stores it and announces it; one that
	 * finds none does neither.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/digital-post-adapter/spec.md#scenario-dossiq-sends-a-letter-from-a-case
	 */
	public function testAStatusPollAnnouncesOnlyRealChanges(): void {
		$provider = $this->createMock(DigitalPostProviderInterface::class);
		$provider->method('getProviderId')->willReturn('berichtenbox');
		$provider->method('status')->willReturnOnConsecutiveCalls(
			DigitalPostResult::accepted(DigitalPostResult::STATUS_DELIVERED, 'ref-1'),
			DigitalPostResult::accepted(DigitalPostResult::STATUS_SENT, 'ref-2')
		);

		$service = $this->service($provider, ['providerId' => 'berichtenbox']);

		$changed = $service->pollStatuses(
			[
				[
					'uuid' => 'msg-1',
					'providerId' => 'berichtenbox',
					'providerReference' => 'ref-1',
					'status' => DigitalPostResult::STATUS_SENT,
					'requestedBy' => 'behandelaar1',
					'sourceId' => 'berichtenbox-source',
				],
				[
					'uuid' => 'msg-2',
					'providerId' => 'berichtenbox',
					'providerReference' => 'ref-2',
					'status' => DigitalPostResult::STATUS_SENT,
					'requestedBy' => 'behandelaar1',
					'sourceId' => 'berichtenbox-source',
				],
			]
		);

		$this->assertSame(1, $changed);
		$this->assertCount(1, $this->dispatched);
		$this->assertSame(DigitalPostResult::STATUS_DELIVERED, $this->dispatched[0]->getStatus());
		$this->assertSame(DigitalPostResult::STATUS_SENT, $this->dispatched[0]->getPreviousStatus());
	}//end testAStatusPollAnnouncesOnlyRealChanges()

	/**
	 * A provider's own refusal code reaches the sending app, so it can tell
	 * "not subscribed" from "opted out".
	 *
	 * @return void
	 *
	 * @spec openspec/specs/digital-post-adapter/spec.md#requirement-opt-out-and-category-rules-run-first-and-do-not-change-req-dpa-014
	 */
	public function testAProviderRefusalCodeReachesTheSendingApp(): void {
		$service = $this->service(
			$this->provider('berichtenbox', DigitalPostResult::refused('Not subscribed. Nothing was sent.', 'not_subscribed')),
			['providerId' => 'berichtenbox']
		);
		$event = $this->request('besluit');

		$service->handleSendRequest($event);

		$this->assertSame('not_subscribed', $event->getRefusal()['code']);
		$this->assertSame('besluit', $this->saved[0]['category']);
	}//end testAProviderRefusalCodeReachesTheSendingApp()

	/**
	 * A status is acknowledged to the provider only after it is stored.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/digital-post-adapter/spec.md#scenario-a-result-is-not-lost-when-saving-fails
	 */
	public function testAStatusIsAcknowledgedOnlyOnceStored(): void {
		$acknowledged = [];
		$provider = $this->createMock(DigitalPostProviderInterface::class);
		$provider->method('getProviderId')->willReturn('berichtenbox');
		$provider->method('status')->willReturn(DigitalPostResult::accepted(DigitalPostResult::STATUS_DELIVERED, 'ref-1'));
		$provider->method('statusRecorded')->willReturnCallback(
			function (string $reference) use (&$acknowledged): void {
				$acknowledged[] = $reference;
			}
		);
		$message = ['uuid' => 'msg-1', 'providerId' => 'berichtenbox', 'providerReference' => 'ref-1', 'status' => 'sent', 'sourceId' => 'berichtenbox-source'];

		$this->failSaves = true;
		$this->assertSame(0, $this->service($provider, ['providerId' => 'berichtenbox'])->pollStatuses([$message]));
		$this->assertSame([], $acknowledged, 'A status that was not stored stays with the provider for the next run.');
		$this->assertSame([], $this->dispatched);

		$this->failSaves = false;
		$this->assertSame(1, $this->service($provider, ['providerId' => 'berichtenbox'])->pollStatuses([$message]));
		$this->assertSame(['ref-1'], $acknowledged);
	}//end testAStatusIsAcknowledgedOnlyOnceStored()

	/**
	 * Health answers what a source page shows: last send, last error, queue
	 * depth.
	 *
	 * @return void
	 */
	public function testHealthReportsLastSendLastErrorAndQueueDepth(): void {
		$service = $this->service($this->provider('log'), ['providerId' => 'log']);

		$health = $service->health(
			[
				['status' => 'queued', 'created' => '2026-09-18T08:00:00+00:00', 'lastError' => ''],
				['status' => 'failed', 'created' => '2026-09-18T09:00:00+00:00', 'lastError' => 'Ontvanger onbekend'],
				['status' => 'queued', 'created' => '2026-09-17T08:00:00+00:00', 'lastError' => ''],
			]
		);

		$this->assertSame('2026-09-18T09:00:00+00:00', $health['lastSend']);
		$this->assertSame('Ontvanger onbekend', $health['lastError']);
		$this->assertSame(2, $health['queueDepth']);
	}//end testHealthReportsLastSendLastErrorAndQueueDepth()

	/**
	 * A citizen reply arrives: one intake event per item, on channel
	 * digitalPost, carrying the sender.
	 *
	 * @return void
	 */
	public function testACitizenReplyReachesTheIntakeInbox(): void {
		$provider = $this->createMock(DigitalPostProviderInterface::class);
		$provider->method('getProviderId')->willReturn('berichtenbox');
		$provider->method('pollInbound')->willReturn(
			[
				[
					'sender' => '999993653',
					'subject' => 'Reactie op uw brief',
					'document' => ['name' => 'reactie.pdf'],
					'receivedAt' => '2026-09-18T10:00:00+00:00',
				],
			]
		);

		$offered = [];
		$intake = $this->getMockBuilder(IntakeDocumentDispatcher::class)
			->disableOriginalConstructor()
			->onlyMethods(['dispatch', 'isAvailable'])
			->getMock();
		$intake->method('dispatch')->willReturnCallback(
			function (array $payload) use (&$offered): bool {
				$offered[] = $payload;

				return true;
			}
		);

		$job = new DigitalPostInboundJob(
			$this->createMock(ITimeFactory::class),
			new DigitalPostProviderRegistry([$provider]),
			$intake,
			$this->createMock(OrObjectService::class),
			$this->createMock(LoggerInterface::class)
		);

		$count = $job->pollSource(
			['slug' => 'berichtenbox-source', 'configuration' => ['providerId' => 'berichtenbox']]
		);

		$this->assertSame(1, $count);
		$this->assertCount(1, $offered);
		$this->assertSame('digitalPost', $offered[0]['channel']);
		$this->assertSame('999993653', $offered[0]['metadata']['sender']);
	}//end testACitizenReplyReachesTheIntakeInbox()

	/**
	 * A source naming no digital post provider is not polled at all.
	 *
	 * @return void
	 */
	public function testASourceWithNoDigitalPostProviderIsNotPolled(): void {
		$provider = $this->createMock(DigitalPostProviderInterface::class);
		$provider->method('getProviderId')->willReturn('berichtenbox');
		$provider->expects($this->never())->method('pollInbound');

		$intake = $this->getMockBuilder(IntakeDocumentDispatcher::class)
			->disableOriginalConstructor()
			->onlyMethods(['dispatch', 'isAvailable'])
			->getMock();
		$intake->expects($this->never())->method('dispatch');

		$job = new DigitalPostInboundJob(
			$this->createMock(ITimeFactory::class),
			new DigitalPostProviderRegistry([$provider]),
			$intake,
			$this->createMock(OrObjectService::class),
			$this->createMock(LoggerInterface::class)
		);

		$this->assertSame(0, $job->pollSource(['slug' => 'een-api', 'configuration' => ['type' => 'api']]));
	}//end testASourceWithNoDigitalPostProviderIsNotPolled()

	/**
	 * The whole queued letter, what the provider is handed, the stored outcome and the
	 * announcement; a letter that cannot be stored is refused before the provider is called.
	 *
	 * @return void
	 */
	public function testTheWholeLetterItsSendAndAnUnstorableLetter(): void {
		$config = ['providerId' => 'berichtenbox', 'senderOin' => '000'];
		$provider = $this->createMock(DigitalPostProviderInterface::class);
		$provider->method('getProviderId')->willReturn('berichtenbox');
		$handed = [];
		$provider->expects($this->once())->method('send')->willReturnCallback(
			static function (array $message, array $sourceConfig) use (&$handed): DigitalPostResult {
				$handed = [$message, $sourceConfig];
				return DigitalPostResult::accepted(DigitalPostResult::STATUS_SENT, 'ref-9');
			}
		);
		$event = $this->request(category: 'case-update', caseRef: 'zaak/1');

		$this->service($provider, $config)->handleSendRequest($event);

		$queued = $this->saved[0];
		$this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT/', $queued['created']);
		$queued['created'] = 'NOW';
		$this->assertSame(
			[
				'recipient' => '999993653',
				'subject' => 'Uw aanvraag',
				'body' => $queued['body'],
				'attachments' => [['name' => 'besluit.pdf', 'url' => 'https://example.test/besluit.pdf']],
				'requestedBy' => 'behandelaar1',
				'sourceApp' => 'dossiq',
				'sourceId' => 'berichtenbox-source',
				'providerId' => 'berichtenbox',
				'correlationId' => 'corr-1',
				'category' => 'case-update',
				'caseRef' => 'zaak/1',
				'status' => DigitalPostResult::STATUS_QUEUED,
				'lastError' => '',
				'simulated' => false,
				'created' => 'NOW',
			],
			$queued
		);
		$this->assertStringStartsWith('Beste heer De Vries,', $queued['body']);
		$this->assertSame($this->saved[0], $handed[0]);
		$this->assertSame($config, $handed[1]);
		$this->assertSame(array_merge($this->saved[0], ['status' => DigitalPostResult::STATUS_SENT, 'providerReference' => 'ref-9', 'lastError' => '', 'simulated' => false]), $this->saved[1]);
		$announced = $this->dispatched[0];
		$this->assertSame(['msg-1', DigitalPostResult::STATUS_SENT, 'behandelaar1', DigitalPostResult::STATUS_QUEUED, false, ''], [$announced->getMessageId(), $announced->getStatus(), $announced->getRequestedBy(), $announced->getPreviousStatus(), $announced->isSimulated(), $announced->getLastError()]);
		$this->assertSame('msg-1', $event->getMessageId());

		$this->setUp();
		$this->failSaves = true;
		$unstored = $this->request();
		$silent = $this->createMock(DigitalPostProviderInterface::class);
		$silent->method('getProviderId')->willReturn('berichtenbox');
		$silent->expects($this->never())->method('send');
		try {
			$this->service($silent, $config)->handleSendRequest($unstored);
		} catch (\Throwable $exception) {
			$this->fail('An unstorable letter is refused, not thrown: ' . $exception->getMessage());
		}

		$this->assertTrue($unstored->isHandled());
		$this->assertSame('not_stored', $unstored->getRefusal()['code']);
		$this->assertNull($unstored->getMessageId());
		$this->assertSame([], $this->dispatched);

	}//end testTheWholeLetterItsSendAndAnUnstorableLetter()

	/**
	 * A provider that throws on send does not lose the letter: it is stored
	 * as failed with the provider's message, and the sender gets a refusal.
	 *
	 * @return void
	 */
	public function testAThrowingProviderIsAFailedSendNotALostLetter(): void {
		$provider = $this->createMock(DigitalPostProviderInterface::class);
		$provider->method('getProviderId')->willReturn('berichtenbox');
		$provider->method('send')->willThrowException(new \RuntimeException('connection reset by Logius'));
		$service = $this->service($provider, ['providerId' => 'berichtenbox']);
		$event = $this->request();

		$service->handleSendRequest($event);

		$stored = end($this->saved);
		$this->assertSame(DigitalPostResult::STATUS_FAILED, $stored['status']);
		$this->assertSame('connection reset by Logius', $stored['lastError']);
		$this->assertCount(1, $stored['attachments']);
		$this->assertSame('provider_refused', $event->getRefusal()['code']);
		$this->assertNull($event->getMessageId());

	}//end testAThrowingProviderIsAFailedSendNotALostLetter()

	/**
	 * A status poll skips messages it cannot poll (no id, no reference, an
	 * unknown provider) and one whose provider throws, and still polls the
	 * rest.
	 *
	 * @return void
	 */
	public function testAStatusPollSkipsWhatItCannotPoll(): void {
		$asked = [];
		$provider = $this->createMock(DigitalPostProviderInterface::class);
		$provider->method('getProviderId')->willReturn('berichtenbox');
		$provider->method('status')->willReturnCallback(
			function (string $reference) use (&$asked): DigitalPostResult {
				$asked[] = $reference;
				if ($reference === 'ref-throws') {
					throw new \RuntimeException('timeout');
				}

				return DigitalPostResult::accepted(DigitalPostResult::STATUS_DELIVERED, $reference);
			}
		);
		$service = $this->service($provider, ['providerId' => 'berichtenbox']);
		$base = ['providerId' => 'berichtenbox', 'status' => DigitalPostResult::STATUS_SENT, 'requestedBy' => 'behandelaar1', 'sourceId' => 'bb'];

		$changed = $service->pollStatuses(
			[
				['providerReference' => 'ref-no-id'] + $base,
				['uuid' => 'msg-no-ref'] + $base,
				['uuid' => 'msg-other', 'providerReference' => 'ref-other', 'providerId' => 'postex'] + $base,
				['uuid' => 'msg-throws', 'providerReference' => 'ref-throws'] + $base,
				['id' => 'msg-by-id', 'providerReference' => 'ref-ok'] + $base,
			]
		);

		$this->assertSame(['ref-throws', 'ref-ok'], $asked);
		$this->assertSame(1, $changed);
		$this->assertCount(1, $this->dispatched);
		$this->assertSame('msg-by-id', $this->dispatched[0]->getMessageId());
		$this->assertSame(DigitalPostResult::STATUS_DELIVERED, end($this->saved)['status']);

	}//end testAStatusPollSkipsWhatItCannotPoll()

	/**
	 * The provider is handed the source configuration: decoded when stored as
	 * JSON text, empty when it is neither, and empty without a source id.
	 *
	 * @return void
	 */
	public function testAStatusPollHandsTheProviderTheSourceConfiguration(): void {
		$cases = [
			['{"providerId":"berichtenbox","mode":"live"}', 'bb', ['providerId' => 'berichtenbox', 'mode' => 'live']],
			['not json', 'bb', []],
			[['mode' => 'test'], '', []],
		];

		foreach ($cases as [$stored, $sourceId, $expected]) {
			$handed = null;
			$provider = $this->createMock(DigitalPostProviderInterface::class);
			$provider->method('getProviderId')->willReturn('berichtenbox');
			$provider->method('status')->willReturnCallback(
				function (string $reference, array $config) use (&$handed): DigitalPostResult {
					$handed = $config;
					return DigitalPostResult::accepted(DigitalPostResult::STATUS_SENT, $reference);
				}
			);

			$this->service($provider, $stored)->pollStatuses(
				[['uuid' => 'msg-1', 'providerId' => 'berichtenbox', 'providerReference' => 'ref-1', 'status' => DigitalPostResult::STATUS_SENT, 'sourceId' => $sourceId]]
			);

			$this->assertSame($expected, $handed, json_encode($stored));
		}

	}//end testAStatusPollHandsTheProviderTheSourceConfiguration()

	/**
	 * A write that answers without a uuid stored nothing: the letter is refused and not sent.
	 *
	 * @return void
	 */
	public function testAWriteWithoutAUuidIsAnUnstoredLetter(): void {
		$this->newUuid = '';
		$provider = $this->createMock(DigitalPostProviderInterface::class);
		$provider->method('getProviderId')->willReturn('berichtenbox');
		$provider->expects($this->never())->method('send');
		$event = $this->request();

		$this->service($provider, ['providerId' => 'berichtenbox', 'senderOin' => '000'])->handleSendRequest($event);

		$this->assertTrue($event->isHandled());
		$this->assertSame('not_stored', $event->getRefusal()['code']);
		$this->assertCount(1, $this->saved);
	}//end testAWriteWithoutAUuidIsAnUnstoredLetter()
}//end class

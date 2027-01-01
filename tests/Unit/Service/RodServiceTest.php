<?php

/**
 * Unit tests for RodService.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-09-29-integriq-adapter-rod/tasks.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Event\RodAcknowledgementReceivedEvent;
use OCA\Integriq\Exception\RodProviderException;
use OCA\Integriq\Service\Rod\LogRodProvider;
use OCA\Integriq\Service\Rod\RodAcknowledgementTranslator;
use OCA\Integriq\Service\Rod\RodEnvelopeTranslator;
use OCA\Integriq\Service\Rod\RodProviderInterface;
use OCA\Integriq\Service\Rod\RodProviderRegistry;
use OCA\Integriq\Service\RodService;
use OCA\Integriq\Service\Security\RawSourceResolver;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Tests for the ROD send/retour orchestration (provider selection,
 * per-message persistence, event dispatch, retry isolation, AVG/BSN hygiene).
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 *
 * @spec openspec/specs/rod-adapter/spec.md
 */
class RodServiceTest extends TestCase {

	/**
	 * @var ORObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $objectService;

	/**
	 * @var IEventDispatcher|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $eventDispatcher;

	/**
	 * @var RodService
	 */
	private RodService $service;

	/**
	 * @var array<string, array<int, array{object: array, register: string|null, uuid: string|null}>>
	 */
	private array $saved = [];

	/**
	 * @var array<int, ObjectEntity>
	 */
	private array $sources = [];

	/**
	 * @var array<int, ObjectEntity>
	 */
	private array $messages = [];

	/**
	 * Dispatched events, captured for assertion.
	 *
	 * @var array<int, object>
	 */
	private array $dispatched = [];

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->objectService = $this->getMockBuilder(ORObjectService::class)
			->disableOriginalConstructor()
			->getMock();

		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);
		$logger = $this->createMock(LoggerInterface::class);

		$this->saved = [];
		$this->sources = [];
		$this->messages = [];
		$this->dispatched = [];

		$this->objectService->method('findAll')->willReturnCallback(
			function (array $config): array {
				$filters = ($config['filters'] ?? []);
				$schema = ($filters['schema'] ?? null);

				if ($schema === RodService::SCHEMA_SOURCE) {
					return ['results' => $this->sources];
				}

				if ($schema === RodService::SCHEMA_MESSAGE) {
					$kenmerk = ($filters['kenmerk'] ?? null);
					if ($kenmerk !== null) {
						$matching = array_values(
							array_filter(
								$this->messages,
								static fn (ObjectEntity $m) => ($m->getObject()['kenmerk'] ?? null) === $kenmerk
							)
						);
						return ['results' => $matching];
					}

					return ['results' => $this->messages];
				}

				return ['results' => []];
			}
		);

		$this->objectService->method('saveObject')->willReturnCallback(
			function ($object, ObjectSaveOptions $options = new ObjectSaveOptions()): ObjectEntity {
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$key = (string)$schema;
				$this->saved[$key][] = ['object' => $object, 'register' => $register, 'uuid' => $uuid];
				return ObjectServiceMockBuilder::objectEntity($this, $object, ($uuid ?? 'saved-uuid-' . count($this->saved[$key])));
			}
		);

		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->eventDispatcher->method('dispatchTyped')->willReturnCallback(
			function ($event): void {
				$this->dispatched[] = $event;
			}
		);

		$this->service = new RodService(
			$this->objectService,
			new RodProviderRegistry([new LogRodProvider()]),
			new RodEnvelopeTranslator(),
			new RodAcknowledgementTranslator(),
			$this->eventDispatcher,
			$l,
			$logger,
			new RawSourceResolver($this->objectService, $logger)
		);

	}//end setUp()

	/**
	 * A ROD source entity (type rod, log provider by default).
	 *
	 * @param array $configuration Extra configuration merged over the default.
	 * @param string $uuid Entity uuid.
	 *
	 * @return ObjectEntity
	 */
	private function sourceEntity(array $configuration = [], string $uuid = 'source-1'): ObjectEntity {
		return ObjectServiceMockBuilder::objectEntity(
			$this,
			['type' => 'rod', 'isEnabled' => true, 'configuration' => array_merge(['provider' => 'log'], $configuration)],
			$uuid
		);
	}//end sourceEntity()

	/**
	 * resolveActiveSource() throws when no active source is configured.
	 *
	 * @return void
	 */
	public function testResolveActiveSourceThrowsWhenNoneConfigured(): void {
		$this->expectException(RodProviderException::class);
		$this->service->resolveActiveSource();

	}//end testResolveActiveSourceThrowsWhenNoneConfigured()

	/**
	 * A successful outbound send persists a sent record with its ref and a
	 * SHA-256 BSN hash, never the raw BSN.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/rod-adapter/spec.md#scenario-a-successful-outbound-send-persists-a-sent-record-with-its-ref
	 * @spec openspec/specs/rod-adapter/spec.md#scenario-the-sent-envelope-carries-the-raw-bsn-but-the-audit-record-does-not
	 */
	public function testSuccessfulSendPersistsSentRecordWithHashedBsn(): void {
		$this->sources[] = $this->sourceEntity();

		$result = $this->service->sendBericht(
			'inschrijving',
			'seed-kenmerk-001',
			['bsn' => '999999990', 'inschrijvingsdatum' => '2026-09-01', 'leerjaar' => 4, 'groep' => '4B']
		);

		$this->assertSame('inschrijving', $result['berichtsoort']);
		$this->assertSame('sent', $result['status']);
		$this->assertStringStartsWith('MOCK-ROD-', $result['ref']);

		$saved = $this->saved[RodService::SCHEMA_MESSAGE][0]['object'];
		$this->assertSame('sent', $saved['status']);
		$this->assertSame(hash('sha256', '999999990'), $saved['bsnHash']);
		$this->assertArrayNotHasKey('bsn', $saved);

	}//end testSuccessfulSendPersistsSentRecordWithHashedBsn()

	/**
	 * The envelope handed to the provider carries the raw BSN; the persisted record holds only its hash.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/rod-adapter/spec.md#scenario-the-sent-envelope-carries-the-raw-bsn-but-the-audit-record-does-not
	 */
	public function testTheProviderGetsTheRawBsnAndTheRecordOnlyItsHash(): void {
		$this->sources[] = $this->sourceEntity();
		$envelopes = [];
		$provider = $this->createMock(RodProviderInterface::class);
		$provider->method('getProviderId')->willReturn('log');
		$provider->method('send')->willReturnCallback(
			static function (array $sourceConfiguration, string $berichtsoort, string $kenmerk, string $envelopeXml) use (&$envelopes): string {
				$envelopes[] = $envelopeXml;
				return 'ROD-1';
			}
		);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);
		$logger = $this->createMock(LoggerInterface::class);
		$service = new RodService(
			$this->objectService,
			new RodProviderRegistry([$provider]),
			new RodEnvelopeTranslator(),
			new RodAcknowledgementTranslator(),
			$this->eventDispatcher,
			$l,
			$logger,
			new RawSourceResolver($this->objectService, $logger)
		);

		$service->sendBericht('inschrijving', 'k-bsn', ['bsn' => '999999990', 'inschrijvingsdatum' => '2026-09-01', 'leerjaar' => 4, 'groep' => '4B']);

		$this->assertCount(1, $envelopes);
		$this->assertStringContainsString('999999990', $envelopes[0], 'the envelope carries the raw BSN');
		$saved = $this->saved[RodService::SCHEMA_MESSAGE][0]['object'];
		$this->assertSame(hash('sha256', '999999990'), $saved['bsnHash']);
		$this->assertStringNotContainsString('999999990', (string)json_encode($saved), 'the record never holds the raw BSN');

	}//end testTheProviderGetsTheRawBsnAndTheRecordOnlyItsHash()

	/**
	 * A translation failure never persists a record and never reaches the transport.
	 *
	 * @return void
	 */
	public function testTranslationFailureNeverPersistsARecord(): void {
		$this->sources[] = $this->sourceEntity();

		try {
			$this->service->sendBericht('inschrijving', 'k1', ['bsn' => '999999990']);
			$this->fail('Expected RodTranslationException was not thrown.');
		} catch (\OCA\Integriq\Exception\RodTranslationException $exception) {
			$this->assertArrayNotHasKey(RodService::SCHEMA_MESSAGE, $this->saved);
		}

	}//end testTranslationFailureNeverPersistsARecord()

	/**
	 * receiveReturn() dispatches RodAcknowledgementReceivedEvent with accepted true
	 * for an accepted signaalcode, and persists an acknowledged record.
	 *
	 * @return void
	 */
	public function testReceiveReturnDispatchesAcceptedEvent(): void {
		$this->sources[] = $this->sourceEntity();
		$this->messages[] = ObjectServiceMockBuilder::objectEntity(
			$this,
			['direction' => 'outbound', 'berichtsoort' => 'schooladvies', 'kenmerk' => 'seed-kenmerk-002', 'status' => 'sent'],
			'msg-1'
		);

		$xml = file_get_contents(__DIR__ . '/../../fixtures/rod/retour-accepted.xml');
		$this->service->receiveReturn((string)$xml);

		$this->assertCount(1, $this->dispatched);
		$event = $this->dispatched[0];
		$this->assertInstanceOf(RodAcknowledgementReceivedEvent::class, $event);
		$this->assertTrue($event->isAccepted());
		$this->assertSame('seed-kenmerk-002', $event->getKenmerk());
		$this->assertSame('schooladvies', $event->getBerichtsoort());

		$saved = $this->saved[RodService::SCHEMA_MESSAGE][0]['object'];
		$this->assertSame('acknowledged', $saved['status']);

	}//end testReceiveReturnDispatchesAcceptedEvent()

	/**
	 * receiveReturn() with an unknown kenmerk still dispatches the event (the
	 * caller/controller always acknowledges receipt; unresolved is logged, not thrown).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/rod-adapter/spec.md#scenario-a-verified-retour-always-acknowledges-receipt
	 */
	public function testReceiveReturnWithUnknownKenmerkStillDispatches(): void {
		$this->sources[] = $this->sourceEntity();

		$xml = file_get_contents(__DIR__ . '/../../fixtures/rod/retour-rejected.xml');
		$this->service->receiveReturn((string)$xml);

		$this->assertCount(1, $this->dispatched);
		$this->assertFalse($this->dispatched[0]->isAccepted());

		$saved = $this->saved[RodService::SCHEMA_MESSAGE][0]['object'];
		$this->assertSame('No matching outbound message found for kenmerk', $saved['error']);

	}//end testReceiveReturnWithUnknownKenmerkStillDispatches()

	/**
	 * retryFailed() retries a failed row and leaves a sent one untouched.
	 *
	 * @return void
	 */
	public function testRetryFailedRetriesOnlyFailedOrPendingRows(): void {
		$this->sources[] = $this->sourceEntity();
		$this->messages[] = ObjectServiceMockBuilder::objectEntity(
			$this,
			['direction' => 'outbound', 'berichtsoort' => 'inschrijving', 'kenmerk' => 'k-failed', 'status' => 'failed', 'ref' => 'MOCK-ROD-1'],
			'msg-failed'
		);
		$this->messages[] = ObjectServiceMockBuilder::objectEntity(
			$this,
			['direction' => 'outbound', 'berichtsoort' => 'inschrijving', 'kenmerk' => 'k-sent', 'status' => 'sent', 'ref' => 'MOCK-ROD-2'],
			'msg-sent'
		);

		$retried = $this->service->retryFailed();

		$this->assertSame(1, $retried);
		$this->assertCount(1, $this->saved[RodService::SCHEMA_MESSAGE]);
		$this->assertSame('sent', $this->saved[RodService::SCHEMA_MESSAGE][0]['object']['status']);

	}//end testRetryFailedRetriesOnlyFailedOrPendingRows()

	/**
	 * The service over this test's fakes, with its own logger and optionally its own retour translator.
	 *
	 * @param LoggerInterface                   $logger     The logger.
	 * @param RodAcknowledgementTranslator|null $translator The retour translator; the real one when null.
	 *
	 * @return RodService
	 */
	private function serviceWith(LoggerInterface $logger, ?RodAcknowledgementTranslator $translator = null): RodService {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);

		return new RodService(
			$this->objectService,
			new RodProviderRegistry([new LogRodProvider()]),
			new RodEnvelopeTranslator(),
			($translator ?? new RodAcknowledgementTranslator()),
			$this->eventDispatcher,
			$l,
			$logger,
			new RawSourceResolver($this->objectService, $logger)
		);
	}//end serviceWith()

	/**
	 * A retour that does not translate is logged and dropped: nothing stored, nothing dispatched.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/rod-adapter/spec.md#requirement-req-004-push-endpoint-and-signed-retour-receiver
	 */
	public function testAnUntranslatableRetourIsDropped(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'ROD retour could not be translated; dropped',
			$this->callback(static fn (array $context): bool => isset($context['exception']) === true)
		);

		$this->serviceWith($logger)->receiveReturn('<not-xml');

		$this->assertSame([], $this->saved);
		$this->assertSame([], $this->dispatched);
	}//end testAnUntranslatableRetourIsDropped()

	/**
	 * A retour with an empty kenmerk is never matched against a stored message, even one without a kenmerk.
	 *
	 * @return void
	 */
	public function testAnEmptyKenmerkMatchesNoOutboundMessage(): void {
		$this->messages[] = ObjectServiceMockBuilder::objectEntity(
			$this,
			['direction' => 'outbound', 'berichtsoort' => 'inschrijving', 'kenmerk' => '', 'status' => 'sent'],
			'msg-no-kenmerk'
		);
		$translator = $this->createMock(RodAcknowledgementTranslator::class);
		$translator->method('translate')->willReturn(
			['kenmerk' => '', 'signaalcode' => '0', 'signaalOmschrijving' => null, 'accepted' => true]
		);

		$this->serviceWith($this->createMock(LoggerInterface::class), $translator)->receiveReturn('<retour/>');

		$saved = $this->saved[RodService::SCHEMA_MESSAGE][0]['object'];
		$this->assertSame('No matching outbound message found for kenmerk', $saved['error']);
		$this->assertSame('', $saved['berichtsoort']);
		$this->assertCount(1, $this->dispatched);
	}//end testAnEmptyKenmerkMatchesNoOutboundMessage()

	/**
	 * A retry that fails is logged with its ref and does not count; the sweep goes on.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/rod-adapter/spec.md#scenario-one-failing-retry-does-not-abort-the-sweep
	 */
	public function testAFailingRetryIsLoggedAndNotCounted(): void {
		// No active source: every retry throws.
		$this->messages[] = ObjectServiceMockBuilder::objectEntity(
			$this,
			['direction' => 'outbound', 'berichtsoort' => 'inschrijving', 'kenmerk' => 'k-1', 'status' => 'failed', 'ref' => 'MOCK-ROD-1'],
			'msg-1'
		);
		$this->messages[] = ObjectServiceMockBuilder::objectEntity(
			$this,
			['direction' => 'outbound', 'berichtsoort' => 'inschrijving', 'kenmerk' => 'k-2', 'status' => 'pending', 'ref' => 'MOCK-ROD-2'],
			'msg-2'
		);
		$refs = [];
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->exactly(2))->method('warning')->willReturnCallback(
			static function (string $message, array $context) use (&$refs): void {
				$refs[] = [$message, $context['ref']];
			}
		);

		$this->assertSame(0, $this->serviceWith($logger)->retryFailed());
		$this->assertSame(
			[
				['ROD retry failed for one message; skipped, sweep continues', 'MOCK-ROD-1'],
				['ROD retry failed for one message; skipped, sweep continues', 'MOCK-ROD-2'],
			],
			$refs
		);
		$this->assertSame([], $this->saved);
	}//end testAFailingRetryIsLoggedAndNotCounted()

	/**
	 * With a source configured, one row whose retry raises is logged and skipped
	 * while the other failed row is still retried and marked sent.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/rod-adapter/spec.md#scenario-one-failing-retry-does-not-abort-the-sweep
	 */
	public function testOneFailingRetryDoesNotStopTheOtherRow(): void {
		$this->sources[] = $this->sourceEntity(['provider' => 'flaky']);
		$this->messages[] = ObjectServiceMockBuilder::objectEntity(
			$this,
			['direction' => 'outbound', 'berichtsoort' => 'inschrijving', 'kenmerk' => 'k-down', 'status' => 'failed', 'ref' => 'REF-DOWN'],
			'msg-down'
		);
		$this->messages[] = ObjectServiceMockBuilder::objectEntity(
			$this,
			['direction' => 'outbound', 'berichtsoort' => 'inschrijving', 'kenmerk' => 'k-up', 'status' => 'failed', 'ref' => 'REF-UP'],
			'msg-up'
		);
		$provider = $this->createMock(RodProviderInterface::class);
		$provider->method('getProviderId')->willReturn('flaky');
		$provider->method('send')->willReturnCallback(
			static function (array $sourceConfiguration, string $berichtsoort, string $kenmerk): string {
				if ($kenmerk === 'k-down') {
					throw new RodProviderException('still down');
				}

				return 'ROD-OK';
			}
		);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'ROD retry failed for one message; skipped, sweep continues',
			$this->callback(static fn (array $context): bool => $context['ref'] === 'REF-DOWN')
		);
		$service = new RodService(
			$this->objectService,
			new RodProviderRegistry([$provider]),
			new RodEnvelopeTranslator(),
			new RodAcknowledgementTranslator(),
			$this->eventDispatcher,
			$l,
			$logger,
			new RawSourceResolver($this->objectService, $logger)
		);

		$this->assertSame(1, $service->retryFailed());
		$this->assertCount(1, $this->saved[RodService::SCHEMA_MESSAGE]);
		$this->assertSame('msg-up', $this->saved[RodService::SCHEMA_MESSAGE][0]['uuid']);
		$this->assertSame('sent', $this->saved[RodService::SCHEMA_MESSAGE][0]['object']['status']);

	}//end testOneFailingRetryDoesNotStopTheOtherRow()

	/**
	 * A send the provider refuses is persisted as a failed record with its
	 * error, and the next retry sweep sends that same record again.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/rod-adapter/spec.md#scenario-a-failed-outbound-send-persists-a-failed-record-and-is-retried-later
	 */
	public function testAFailedSendIsPersistedFailedAndRetriedLater(): void {
		$this->sources[] = $this->sourceEntity(['provider' => 'edukoppeling']);
		$down = true;
		$sent = [];
		$provider = $this->createMock(RodProviderInterface::class);
		$provider->method('getProviderId')->willReturn('edukoppeling');
		$provider->method('send')->willReturnCallback(
			static function (array $sourceConfiguration, string $berichtsoort, string $kenmerk) use (&$down, &$sent): string {
				$sent[] = $kenmerk;
				if ($down === true) {
					throw new RodProviderException('Edukoppeling did not answer');
				}

				return 'ROD-OK';
			}
		);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);
		$logger = $this->createMock(LoggerInterface::class);
		$service = new RodService(
			$this->objectService,
			new RodProviderRegistry([$provider]),
			new RodEnvelopeTranslator(),
			new RodAcknowledgementTranslator(),
			$this->eventDispatcher,
			$l,
			$logger,
			new RawSourceResolver($this->objectService, $logger)
		);

		try {
			$service->sendBericht('inschrijving', 'k-new', ['bsn' => '999999990', 'inschrijvingsdatum' => '2026-09-01', 'leerjaar' => 4, 'groep' => '4B']);
			$this->fail('A refused send throws.');
		} catch (RodProviderException $exception) {
			$this->assertSame('Edukoppeling did not answer', $exception->getMessage());
		}

		$this->assertCount(1, $this->saved[RodService::SCHEMA_MESSAGE]);
		$failed = $this->saved[RodService::SCHEMA_MESSAGE][0]['object'];
		$this->assertSame('failed', $failed['status']);
		$this->assertSame('Edukoppeling did not answer', $failed['error']);
		$this->assertSame('k-new', $failed['kenmerk']);

		$this->messages[] = ObjectServiceMockBuilder::objectEntity($this, $failed, 'msg-new');
		$down = false;

		$this->assertSame(1, $service->retryFailed());
		$this->assertSame(['k-new', 'k-new'], $sent, 'the retry sends the same message again');
		$this->assertSame('msg-new', $this->saved[RodService::SCHEMA_MESSAGE][1]['uuid']);
		$this->assertSame('sent', $this->saved[RodService::SCHEMA_MESSAGE][1]['object']['status']);

	}//end testAFailedSendIsPersistedFailedAndRetriedLater()
}//end class

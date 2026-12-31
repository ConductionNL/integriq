<?php

/**
 * Unit tests for VerzuimloketService.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-09-28-integriq-adapter-verzuimloket/tasks.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Event\VerzuimloketAcknowledgementReceivedEvent;
use OCA\Integriq\Exception\VerzuimloketProviderException;
use OCA\Integriq\Exception\VerzuimloketTranslationException;
use OCA\Integriq\Service\Security\RawSourceResolver;
use OCA\Integriq\Service\Verzuimloket\LogVerzuimloketProvider;
use OCA\Integriq\Service\Verzuimloket\VerzuimloketAcknowledgementTranslator;
use OCA\Integriq\Service\Verzuimloket\VerzuimloketEnvelopeTranslator;
use OCA\Integriq\Service\Verzuimloket\VerzuimloketProviderRegistry;
use OCA\Integriq\Service\VerzuimloketService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IL10N;
use OCA\Integriq\Repair\InitializeRegister;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Tests for the Verzuimloket send/retour orchestration.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 *
 * @spec openspec/specs/verzuimloket-adapter/spec.md
 */
class VerzuimloketServiceTest extends TestCase {

	/**
	 * @var ORObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $objectService;

	/**
	 * @var IEventDispatcher|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $eventDispatcher;

	/**
	 * @var VerzuimloketService
	 */
	private VerzuimloketService $service;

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

				if ($schema === VerzuimloketService::SCHEMA_SOURCE) {
					return ['results' => $this->sources];
				}

				if ($schema === VerzuimloketService::SCHEMA_MESSAGE) {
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

		$this->service = new VerzuimloketService(
			$this->objectService,
			new VerzuimloketProviderRegistry([new LogVerzuimloketProvider()]),
			new VerzuimloketEnvelopeTranslator(),
			new VerzuimloketAcknowledgementTranslator(),
			$this->eventDispatcher,
			$l,
			$logger,
			new RawSourceResolver($this->objectService, $logger)
		);

	}//end setUp()

	/**
	 * A Verzuimloket source entity (type verzuimloket, log provider by default).
	 *
	 * @param array $configuration Extra configuration merged over the default.
	 * @param string $uuid Entity uuid.
	 *
	 * @return ObjectEntity
	 */
	private function sourceEntity(array $configuration = [], string $uuid = 'source-1'): ObjectEntity {
		return ObjectServiceMockBuilder::objectEntity(
			$this,
			['type' => 'verzuimloket', 'isEnabled' => true, 'configuration' => array_merge(['provider' => 'log'], $configuration)],
			$uuid
		);
	}//end sourceEntity()

	/**
	 * resolveActiveSource() throws when no active source is configured.
	 *
	 * @return void
	 */
	public function testResolveActiveSourceThrowsWhenNoneConfigured(): void {
		$this->expectException(VerzuimloketProviderException::class);
		$this->service->resolveActiveSource();

	}//end testResolveActiveSourceThrowsWhenNoneConfigured()

	/**
	 * A successful outbound send persists a sent record with its ref and a
	 * SHA-256 BSN hash, never the raw BSN.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/verzuimloket-adapter/spec.md#scenario-a-successful-outbound-send-persists-a-sent-record-with-its-ref
	 */
	public function testSuccessfulSendPersistsSentRecordWithHashedBsn(): void {
		$this->sources[] = $this->sourceEntity();

		$result = $this->service->sendMelding(
			'eerste-melding',
			'seed-verzuim-kenmerk-001',
			['bsn' => '999999990', 'windowStart' => '2026-09-01', 'windowEnd' => '2026-09-28', 'metricValue' => 16]
		);

		$this->assertSame('eerste-melding', $result['meldingType']);
		$this->assertSame('sent', $result['status']);
		$this->assertStringStartsWith('MOCK-VERZUIM-', $result['ref']);

		$saved = $this->saved[VerzuimloketService::SCHEMA_MESSAGE][0]['object'];
		$this->assertSame('sent', $saved['status']);
		$this->assertSame(hash('sha256', '999999990'), $saved['bsnHash']);
		$this->assertArrayNotHasKey('bsn', $saved);

	}//end testSuccessfulSendPersistsSentRecordWithHashedBsn()

	/**
	 * A translation failure never persists a record.
	 *
	 * @return void
	 */
	public function testTranslationFailureNeverPersistsARecord(): void {
		$this->sources[] = $this->sourceEntity();

		try {
			$this->service->sendMelding('eerste-melding', 'k1', ['bsn' => '999999990']);
			$this->fail('Expected VerzuimloketTranslationException was not thrown.');
		} catch (VerzuimloketTranslationException $exception) {
			$this->assertArrayNotHasKey(VerzuimloketService::SCHEMA_MESSAGE, $this->saved);
		}

	}//end testTranslationFailureNeverPersistsARecord()

	/**
	 * receiveReturn() dispatches VerzuimloketAcknowledgementReceivedEvent with
	 * accepted true for an accepted signaalcode, and persists an acknowledged record.
	 *
	 * @return void
	 */
	public function testReceiveReturnDispatchesAcceptedEvent(): void {
		$this->sources[] = $this->sourceEntity();
		$this->messages[] = ObjectServiceMockBuilder::objectEntity(
			$this,
			['direction' => 'outbound', 'meldingType' => 'eerste-melding', 'kenmerk' => 'seed-verzuim-kenmerk-001', 'status' => 'sent'],
			'msg-1'
		);

		$xml = file_get_contents(__DIR__ . '/../../fixtures/verzuimloket/retour-accepted.xml');
		$this->service->receiveReturn((string)$xml);

		$this->assertCount(1, $this->dispatched);
		$event = $this->dispatched[0];
		$this->assertInstanceOf(VerzuimloketAcknowledgementReceivedEvent::class, $event);
		$this->assertTrue($event->isAccepted());
		$this->assertSame('seed-verzuim-kenmerk-001', $event->getKenmerk());
		$this->assertSame('eerste-melding', $event->getMeldingType());

		$saved = $this->saved[VerzuimloketService::SCHEMA_MESSAGE][0]['object'];
		$this->assertSame('acknowledged', $saved['status']);

	}//end testReceiveReturnDispatchesAcceptedEvent()

	/**
	 * retryFailed() retries a failed row and leaves a sent one untouched.
	 *
	 * @return void
	 */
	public function testRetryFailedRetriesOnlyFailedOrPendingRows(): void {
		$this->sources[] = $this->sourceEntity();
		$this->messages[] = ObjectServiceMockBuilder::objectEntity(
			$this,
			['direction' => 'outbound', 'meldingType' => 'eerste-melding', 'kenmerk' => 'k-failed', 'status' => 'failed', 'ref' => 'MOCK-VERZUIM-1'],
			'msg-failed'
		);
		$this->messages[] = ObjectServiceMockBuilder::objectEntity(
			$this,
			['direction' => 'outbound', 'meldingType' => 'eerste-melding', 'kenmerk' => 'k-sent', 'status' => 'sent', 'ref' => 'MOCK-VERZUIM-2'],
			'msg-sent'
		);

		$retried = $this->service->retryFailed();

		$this->assertSame(1, $retried);
		$this->assertCount(1, $this->saved[VerzuimloketService::SCHEMA_MESSAGE]);
		$this->assertSame('sent', $this->saved[VerzuimloketService::SCHEMA_MESSAGE][0]['object']['status']);

	}//end testRetryFailedRetriesOnlyFailedOrPendingRows()
	/**
	 * Validate a saved record against the real `verzuim_message` schema, built
	 * as InitializeRegister imports it, with opis/json-schema, the validator
	 * OpenRegister itself uses (the integriq#2261 method: a null in a string
	 * property is refused there, and a record the register refuses was never
	 * kept, whatever the unit tests around it said).
	 *
	 * @param array $object The object as handed to saveObject().
	 *
	 * @return array<string, mixed> Formatted errors, empty when valid.
	 */
	private static function schemaErrors(array $object): array {
		$root = dirname(__DIR__, 3);
		$descriptor = json_decode((string)file_get_contents($root . '/lib/Settings/integriq_register.json'), true, flags: JSON_THROW_ON_ERROR);
		$merge = new ReflectionMethod(InitializeRegister::class, 'deepMergeConfig');
		$fragments = glob($root . '/lib/Settings/register.d/*.json');
		sort($fragments);
		foreach ($fragments as $fragmentPath) {
			$fragment = json_decode((string)file_get_contents($fragmentPath), true);
			if (is_array($fragment) === true) {
				$descriptor = $merge->invoke(null, $descriptor, $fragment);
			}
		}

		$schema = $descriptor['components']['schemas'][VerzuimloketService::SCHEMA_MESSAGE];
		$result = (new Validator())->validate(
			json_decode(json_encode($object, JSON_THROW_ON_ERROR)),
			json_encode($schema, JSON_THROW_ON_ERROR)
		);
		if ($result->isValid() === true) {
			return [];
		}

		return (new ErrorFormatter())->format($result->error());
	}//end schemaErrors()

	/**
	 * The record a successful send writes is one the register accepts.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/verzuimloket-adapter/spec.md#scenario-every-record-the-adapter-writes-is-one-the-register-accepts
	 */
	public function testSentRecordValidatesAgainstRegisterSchema(): void {
		$this->sources[] = $this->sourceEntity();

		$this->service->sendMelding(
			'eerste-melding',
			'seed-verzuim-kenmerk-001',
			['bsn' => '999999990', 'windowStart' => '2026-09-01', 'windowEnd' => '2026-09-28', 'metricValue' => 16]
		);

		$this->assertSame([], self::schemaErrors($this->saved[VerzuimloketService::SCHEMA_MESSAGE][0]['object']));
	}//end testSentRecordValidatesAgainstRegisterSchema()

	/**
	 * The record a matched retour writes is one the register accepts.
	 *
	 * @return void
	 */
	public function testMatchedRetourRecordValidatesAgainstRegisterSchema(): void {
		$this->messages[] = ObjectServiceMockBuilder::objectEntity(
			$this,
			['direction' => 'outbound', 'meldingType' => 'eerste-melding', 'kenmerk' => 'seed-verzuim-kenmerk-001', 'status' => 'sent'],
			'msg-1'
		);

		$this->service->receiveReturn((string)file_get_contents(__DIR__ . '/../../fixtures/verzuimloket/retour-accepted.xml'));

		$this->assertSame([], self::schemaErrors($this->saved[VerzuimloketService::SCHEMA_MESSAGE][0]['object']));
	}//end testMatchedRetourRecordValidatesAgainstRegisterSchema()

	/**
	 * A retour whose kenmerk matches nothing is still recorded, and validly.
	 *
	 * @return void
	 */
	public function testUnmatchedRetourRecordValidatesAgainstRegisterSchema(): void {
		$this->service->receiveReturn((string)file_get_contents(__DIR__ . '/../../fixtures/verzuimloket/retour-rejected.xml'));

		$saved = $this->saved[VerzuimloketService::SCHEMA_MESSAGE][0]['object'];
		$this->assertSame([], self::schemaErrors($saved));
		$this->assertSame('No matching outbound message found for kenmerk', $saved['error']);
	}//end testUnmatchedRetourRecordValidatesAgainstRegisterSchema()

	/**
	 * A retried record is one the register accepts.
	 *
	 * @return void
	 */
	public function testRetriedRecordValidatesAgainstRegisterSchema(): void {
		$this->sources[] = $this->sourceEntity();
		$this->messages[] = ObjectServiceMockBuilder::objectEntity(
			$this,
			['direction' => 'outbound', 'meldingType' => 'eerste-melding', 'kenmerk' => 'k-failed', 'status' => 'failed', 'ref' => 'MOCK-VERZUIM-1', 'error' => 'timeout'],
			'msg-failed'
		);

		$this->service->retryFailed();

		$this->assertSame([], self::schemaErrors($this->saved[VerzuimloketService::SCHEMA_MESSAGE][0]['object']));
	}//end testRetriedRecordValidatesAgainstRegisterSchema()
	/**
	 * The service over one stubbed provider (id `log`) and an inspectable logger.
	 *
	 * @param \OCA\Integriq\Service\Verzuimloket\VerzuimloketProviderInterface $provider The provider binding.
	 * @param LoggerInterface                                                  $logger   The logger.
	 *
	 * @return VerzuimloketService
	 */
	private function serviceWith($provider, LoggerInterface $logger): VerzuimloketService {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);

		return new VerzuimloketService(
			$this->objectService,
			new VerzuimloketProviderRegistry([$provider]),
			new VerzuimloketEnvelopeTranslator(),
			new VerzuimloketAcknowledgementTranslator(),
			$this->eventDispatcher,
			$l,
			$logger,
			new RawSourceResolver($this->objectService, $logger)
		);
	}//end serviceWith()

	/**
	 * A stubbed `log` provider.
	 *
	 * @return \OCA\Integriq\Service\Verzuimloket\VerzuimloketProviderInterface&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function stubProvider() {
		$provider = $this->createMock(\OCA\Integriq\Service\Verzuimloket\VerzuimloketProviderInterface::class);
		$provider->method('getProviderId')->willReturn('log');

		return $provider;
	}//end stubProvider()

	/**
	 * The envelope handed to the provider carries the raw BSN; the persisted record holds only its hash.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/verzuimloket-adapter/spec.md#scenario-the-sent-envelope-carries-the-raw-bsn-but-the-audit-record-does-not
	 */
	public function testTheProviderGetsTheRawBsnAndTheRecordOnlyItsHash(): void {
		$this->sources[] = $this->sourceEntity();
		$envelopes = [];
		$provider = $this->stubProvider();
		$provider->expects($this->once())->method('send')->willReturnCallback(
			static function (array $sourceConfiguration, string $meldingType, string $kenmerk, string $envelopeXml) use (&$envelopes): string {
				$envelopes[] = $envelopeXml;
				return 'VERZUIM-OK';
			}
		);

		$this->serviceWith($provider, $this->createMock(LoggerInterface::class))->sendMelding(
			'eerste-melding',
			'k-bsn',
			['bsn' => '999999990', 'windowStart' => '2026-09-01', 'windowEnd' => '2026-09-28', 'metricValue' => 16]
		);

		$this->assertStringContainsString('999999990', $envelopes[0], 'the receiver needs the BSN itself');
		$saved = $this->saved[VerzuimloketService::SCHEMA_MESSAGE][0]['object'];
		$this->assertSame(hash('sha256', '999999990'), $saved['bsnHash']);
		$this->assertStringNotContainsString('999999990', (string)json_encode($saved), 'the audit record never holds the raw BSN');

	}//end testTheProviderGetsTheRawBsnAndTheRecordOnlyItsHash()

	/**
	 * A transport failure is persisted as a failed record keyed on the
	 * kenmerk, then rethrown with the provider's message.
	 *
	 * @return void
	 */
	public function testAFailedSendIsRecordedAndRethrown(): void {
		$this->sources[] = $this->sourceEntity();
		$provider = $this->stubProvider();
		$provider->expects($this->once())->method('send')
			->willThrowException(new VerzuimloketProviderException(message: 'loket unreachable'));
		$service = $this->serviceWith($provider, $this->createMock(LoggerInterface::class));

		try {
			$service->sendMelding(
				'eerste-melding',
				'k-fail',
				['bsn' => '999999990', 'windowStart' => '2026-09-01', 'windowEnd' => '2026-09-28', 'metricValue' => 16]
			);
			$this->fail('Expected VerzuimloketProviderException');
		} catch (VerzuimloketProviderException $exception) {
			$this->assertSame('loket unreachable', $exception->getMessage());
		}

		$saved = $this->saved[VerzuimloketService::SCHEMA_MESSAGE][0]['object'];
		$this->assertSame('failed', $saved['status']);
		$this->assertSame('loket unreachable', $saved['error']);
		$this->assertSame('k-fail', $saved['ref']);
		$this->assertSame([], self::schemaErrors($saved));

	}//end testAFailedSendIsRecordedAndRethrown()

	/**
	 * A retour that cannot be translated is logged and dropped: nothing is
	 * persisted and no event is dispatched.
	 *
	 * @return void
	 */
	public function testAnUntranslatableRetourIsDropped(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with('Verzuimloket retour could not be translated; dropped', $this->arrayHasKey('exception'));
		$service = $this->serviceWith($this->stubProvider(), $logger);

		$service->receiveReturn((string)file_get_contents(__DIR__ . '/../../fixtures/verzuimloket/retour-no-kenmerk.xml'));

		$this->assertSame([], $this->saved);
		$this->assertSame([], $this->dispatched);

	}//end testAnUntranslatableRetourIsDropped()

	/**
	 * A retour whose kenmerk resolves to no known outbound message is still
	 * received without an exception, and the unresolved kenmerk is logged.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/verzuimloket-adapter/spec.md#scenario-a-verified-retour-always-acknowledges-receipt
	 */
	public function testAnUnresolvedKenmerkIsLoggedAndTheRetourIsStillReceived(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with(
				'Verzuimloket retour kenmerk did not resolve to a known outbound message',
				['kenmerk' => 'seed-verzuim-kenmerk-002']
			);
		$service = $this->serviceWith($this->stubProvider(), $logger);

		$service->receiveReturn((string)file_get_contents(__DIR__ . '/../../fixtures/verzuimloket/retour-rejected.xml'));

		$this->assertCount(1, $this->dispatched);
		$this->assertSame('seed-verzuim-kenmerk-002', $this->dispatched[0]->getKenmerk());
		$this->assertSame('', $this->dispatched[0]->getMeldingType());

	}//end testAnUnresolvedKenmerkIsLoggedAndTheRetourIsStillReceived()

	/**
	 * One failing retry is logged and skipped; the sweep continues and counts
	 * only the retries that succeeded.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/verzuimloket-adapter/spec.md#scenario-one-failing-retry-does-not-abort-the-sweep
	 */
	public function testRetryFailedIsolatesAFailingRow(): void {
		$this->sources[] = $this->sourceEntity();
		$this->messages[] = ObjectServiceMockBuilder::objectEntity(
			$this,
			['direction' => 'outbound', 'meldingType' => 'eerste-melding', 'kenmerk' => 'k-a', 'status' => 'failed', 'ref' => 'REF-A'],
			'msg-a'
		);
		$this->messages[] = ObjectServiceMockBuilder::objectEntity(
			$this,
			['direction' => 'outbound', 'meldingType' => 'eerste-melding', 'kenmerk' => 'k-b', 'status' => 'pending', 'ref' => 'REF-B'],
			'msg-b'
		);
		$provider = $this->stubProvider();
		$provider->method('send')->willReturnCallback(
			static function (array $configuration, string $meldingType, string $kenmerk): string {
				if ($kenmerk === 'k-a') {
					throw new VerzuimloketProviderException(message: 'still down');
				}

				return 'OK';
			}
		);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'Verzuimloket retry failed for one message; skipped, sweep continues',
			['ref' => 'REF-A', 'exception' => 'still down']
		);

		$this->assertSame(1, $this->serviceWith($provider, $logger)->retryFailed());

		$this->assertCount(1, $this->saved[VerzuimloketService::SCHEMA_MESSAGE]);
		$this->assertSame('msg-b', $this->saved[VerzuimloketService::SCHEMA_MESSAGE][0]['uuid']);

	}//end testRetryFailedIsolatesAFailingRow()
}//end class

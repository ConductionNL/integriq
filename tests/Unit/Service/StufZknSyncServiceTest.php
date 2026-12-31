<?php

/**
 * Unit tests for StufZknSyncService.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-07-16-stuf-zkn-bridge/tasks.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Exception\StufZknProviderException;
use OCA\Integriq\Service\Security\RawSourceResolver;
use OCA\Integriq\Service\StufZkn\InboundMessageTranslator;
use OCA\Integriq\Service\StufZkn\LogStufZknProvider;
use OCA\Integriq\Service\StufZkn\OutboundNotificationTranslator;
use OCA\Integriq\Service\StufZkn\StufZknAcknowledgementBuilder;
use OCA\Integriq\Service\StufZkn\StufZknClient;
use OCA\Integriq\Service\StufZknSyncService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Tests for the StUF-ZKN inbound/outbound sync orchestration: provider selection, OR
 * upsert-by-identificatie, idempotent redelivery, Bv03/Fo03 shaping, per-message audit
 * persistence, retry isolation, and not-configured behaviour.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 *
 * @spec openspec/changes/archive/2026-07-16-stuf-zkn-bridge/specs/stuf-zkn-bridge/spec.md
 */
class StufZknSyncServiceTest extends TestCase {

	/**
	 * @var ORObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $objectService;

	/**
	 * @var LogStufZknProvider|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $logProvider;

	/**
	 * @var StufZknClient|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $restProvider;

	/**
	 * @var LoggerInterface|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $logger;

	/**
	 * @var StufZknSyncService
	 */
	private StufZknSyncService $service;

	/**
	 * Every saveObject invocation captured as [schema => list of {object, register, uuid}].
	 *
	 * @var array<string, array<int, array{object: array, register: string|null, uuid: string|null}>>
	 */
	private array $saved = [];

	/**
	 * Pre-seeded `openconnector` register `source` rows.
	 *
	 * @var array<int, ObjectEntity>
	 */
	private array $sources = [];

	/**
	 * Pre-seeded `stuf_message` rows.
	 *
	 * @var array<int, ObjectEntity>
	 */
	private array $messages = [];

	/**
	 * Pre-seeded zaak/document rows, keyed by "register:schema:identificatie".
	 *
	 * @var array<string, ObjectEntity>
	 */
	private array $targets = [];

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	/**
	 * When true, every save to the zaak target schema throws.
	 *
	 * @var boolean
	 */
	private bool $failTargetSaves = false;

	protected function setUp(): void {
		parent::setUp();

		$this->objectService = $this->getMockBuilder(ORObjectService::class)
			->disableOriginalConstructor()
			->getMock();
		$this->logProvider = $this->createMock(LogStufZknProvider::class);
		$this->restProvider = $this->createMock(StufZknClient::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->saved = [];
		$this->sources = [];
		$this->messages = [];
		$this->targets = [];

		$this->objectService->method('findAll')->willReturnCallback(
			function (array $config): array {
				$filters = ($config['filters'] ?? []);
				$schema = ($filters['schema'] ?? null);

				if ($schema === StufZknSyncService::SCHEMA_SOURCE) {
					return ['results' => $this->sources];
				}

				if ($schema === StufZknSyncService::SCHEMA_MESSAGE) {
					$referenceNumber = ($filters['referentienummer'] ?? null);
					$direction = ($filters['direction'] ?? null);
					$matching = array_values(
						array_filter(
							$this->messages,
							static function (ObjectEntity $m) use ($referenceNumber, $direction): bool {
								$data = $m->getObject();
								if ($direction !== null && ($data['direction'] ?? null) !== $direction) {
									return false;
								}

								if ($referenceNumber !== null && ($data['referentienummer'] ?? null) !== $referenceNumber) {
									return false;
								}

								return true;
							}
						)
					);
					return ['results' => $matching];
				}

				// zaak/document target lookup by identificatie.
				$identification = ($filters['identificatie'] ?? null);
				$register = ($filters['register'] ?? '');
				$key = $register . ':' . $schema . ':' . $identification;
				$found = ($this->targets[$key] ?? null);

				return ['results' => ($found === null ? [] : [$found])];
			}
		);

		$this->objectService->method('saveObject')->willReturnCallback(
			function ($object, ObjectSaveOptions $options = new ObjectSaveOptions()): ObjectEntity {
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$key = (string)$schema;
				if ($this->failTargetSaves === true && $schema === StufZknSyncService::DEFAULT_ZAAK_SCHEMA) {
					throw new \RuntimeException('zaken register is read-only');
				}

				$this->saved[$key][] = ['object' => $object, 'register' => $register, 'uuid' => $uuid];
				$entity = $this->entity($object, ($uuid ?? 'saved-uuid-' . count($this->saved[$key])));

				if ($schema === StufZknSyncService::DEFAULT_ZAAK_SCHEMA
					|| $schema === StufZknSyncService::DEFAULT_DOCUMENT_SCHEMA
				) {
					$identification = ($object['identificatie'] ?? null);
					if ($identification !== null) {
						$this->targets[$register . ':' . $schema . ':' . $identification] = $entity;
					}
				}

				return $entity;
			}
		);

		$this->service = new StufZknSyncService(
			$this->objectService,
			$this->logProvider,
			$this->restProvider,
			new InboundMessageTranslator(),
			new OutboundNotificationTranslator(),
			new StufZknAcknowledgementBuilder(),
			$this->logger,
			new RawSourceResolver($this->objectService, $this->logger)
		);

	}//end setUp()

	/**
	 * Build a real ObjectEntity for a data payload (magic getters need the real Entity path).
	 *
	 * @param array $data The object data.
	 * @param string $uuid The entity uuid.
	 *
	 * @return ObjectEntity
	 */
	private function entity(array $data, string $uuid = 'uuid-1'): ObjectEntity {
		return ObjectServiceMockBuilder::objectEntity($this, $data, $uuid);
	}//end entity()

	/**
	 * A stuf-zkn source entity (log provider by default).
	 *
	 * @param array $configuration Extra configuration merged over the default.
	 * @param string $uuid Entity uuid.
	 *
	 * @return ObjectEntity
	 */
	private function sourceEntity(array $configuration = [], string $uuid = 'source-1'): ObjectEntity {
		return $this->entity(
			[
				'type' => 'stuf-zkn',
				'isEnabled' => true,
				'configuration' => array_merge(['provider' => 'log', 'organisatie' => 'Procest'], $configuration),
			],
			$uuid
		);

	}//end sourceEntity()

	/**
	 * A minimal well-formed zakLk01 SOAP envelope.
	 *
	 * @param string $processingKind The object's verwerkingssoort attribute.
	 * @param string $referenceNumber The stuurgegevens.referentienummer.
	 * @param string $identification The object's identificatie.
	 *
	 * @return string
	 */
	private function zakLk01(string $processingKind = 'T', string $referenceNumber = 'REF-1', string $identification = 'ZAAK-1'): string {
		return <<<XML
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"
                xmlns:StUF="http://www.egem.nl/StUF/StUF0301"
                xmlns:zkn="http://www.egem.nl/StUF/sector/zkn/0310"
                xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
  <soap:Body>
    <zkn:zakLk01>
      <zkn:stuurgegevens>
        <StUF:berichtcode>Lk01</StUF:berichtcode>
        <StUF:zender><StUF:organisatie>Gemeente X</StUF:organisatie></StUF:zender>
        <StUF:ontvanger><StUF:organisatie>Procest</StUF:organisatie></StUF:ontvanger>
        <StUF:referentienummer>{$referenceNumber}</StUF:referentienummer>
        <StUF:tijdstipBericht>20260716120000</StUF:tijdstipBericht>
        <StUF:entiteittype>ZAK</StUF:entiteittype>
      </zkn:stuurgegevens>
      <zkn:parameters><StUF:mutatiesoort>{$processingKind}</StUF:mutatiesoort></zkn:parameters>
      <zkn:object StUF:entiteittype="ZAK" StUF:verwerkingssoort="{$processingKind}">
        <zkn:identificatie>{$identification}</zkn:identificatie>
        <zkn:omschrijving>Kapvergunning</zkn:omschrijving>
        <zkn:zaaktype><zkn:code>B0337</zkn:code></zkn:zaaktype>
        <zkn:registratiedatum>20260716</zkn:registratiedatum>
        <zkn:startdatum>20260716</zkn:startdatum>
      </zkn:object>
    </zkn:zakLk01>
  </soap:Body>
</soap:Envelope>
XML;

	}//end zakLk01()

	/**
	 * A complete zaak fields set for outbound.
	 *
	 * @return array
	 */
	private function caseFields(): array {
		return [
			'identificatie' => 'ZAAK-2026-001',
			'omschrijving' => 'Kapvergunning',
			'zaaktypeCode' => 'B0337',
			'registratiedatum' => '20260716',
			'startdatum' => '20260716',
		];

	}//end zaakFields()

	/**
	 * resolveProvider() defaults to the log/sandbox binding.
	 *
	 * @return void
	 */
	public function testResolveProviderDefaultsToLog(): void {
		$this->assertSame($this->logProvider, $this->service->resolveProvider([]));

	}//end testResolveProviderDefaultsToLog()

	/**
	 * resolveProvider() selects the REST binding when configured.
	 *
	 * @return void
	 */
	public function testResolveProviderSelectsRest(): void {
		$this->assertSame($this->restProvider, $this->service->resolveProvider(['provider' => 'rest']));

	}//end testResolveProviderSelectsRest()

	/**
	 * resolveActiveSource() throws when no active source is configured.
	 *
	 * @return void
	 */
	public function testResolveActiveSourceThrowsWhenNoneConfigured(): void {
		$this->expectException(StufZknProviderException::class);
		$this->service->resolveActiveSource();

	}//end testResolveActiveSourceThrowsWhenNoneConfigured()

	/**
	 * sendKennisgeving() with no active source throws — not-configured behaviour.
	 *
	 * @return void
	 */
	public function testSendKennisgevingThrowsWhenNoSourceConfigured(): void {
		$this->expectException(StufZknProviderException::class);
		$this->service->sendNotification($this->caseFields(), 'T');

	}//end testSendKennisgevingThrowsWhenNoSourceConfigured()

	/**
	 * A successful outbound send (log provider) persists a sent record.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zkn-bridge/spec.md#scenario-a-successful-outbound-send-persists-a-sent-record
	 */
	public function testSendKennisgevingPersistsSentRecordOnSuccess(): void {
		$this->sources[] = $this->sourceEntity();
		$this->logProvider->method('send')->willReturn('MOCK-STUFZKN-1');

		$result = $this->service->sendNotification($this->caseFields(), 'T');

		$this->assertNotSame('', $result['referentienummer']);
		$this->assertCount(1, $this->saved[StufZknSyncService::SCHEMA_MESSAGE]);
		$saved = $this->saved[StufZknSyncService::SCHEMA_MESSAGE][0]['object'];
		$this->assertSame('outbound', $saved['direction']);
		$this->assertSame('sent', $saved['status']);
		$this->assertSame('T', $saved['verwerkingssoort']);
		$this->assertSame('zakLk01', $saved['berichttype']);
		$this->assertSame('ZAK', $saved['entiteittype']);
		$this->assertSame($result['referentienummer'], $saved['referentienummer']);
		$this->assertNull($saved['error']);
		$this->assertNotSame('', $saved['syncedAt']);

	}//end testSendKennisgevingPersistsSentRecordOnSuccess()

	/**
	 * A provider send failure persists a failed record with the error, then rethrows.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zkn-bridge/spec.md#scenario-a-failed-outbound-send-persists-a-failed-record-and-rethrows
	 */
	public function testSendKennisgevingPersistsFailedRecordAndRethrows(): void {
		$this->sources[] = $this->sourceEntity(['provider' => 'rest']);
		$this->restProvider->method('send')->willThrowException(
			new StufZknProviderException('consumer unreachable')
		);

		try {
			$this->service->sendNotification($this->caseFields(), 'T');
			$this->fail('Expected StufZknProviderException was not thrown.');
		} catch (StufZknProviderException $exception) {
			$this->assertSame('consumer unreachable', $exception->getMessage());
		}

		$saved = $this->saved[StufZknSyncService::SCHEMA_MESSAGE][0]['object'];
		$this->assertSame('failed', $saved['status']);
		$this->assertSame('consumer unreachable', $saved['error']);

	}//end testSendKennisgevingPersistsFailedRecordAndRethrows()

	/**
	 * receiveInbound() with a well-formed zakLk01 upserts the target zaak, persists a processed
	 * record, and replies with a Bv03.
	 *
	 * @return void
	 */
	public function testReceiveInboundUpsertsZaakAndRepliesBv03(): void {
		$reply = $this->service->receiveInbound($this->zakLk01());

		$this->assertStringContainsString('Bv03Bericht', $reply);
		$this->assertStringContainsString('<StUF:crossRefnummer>REF-1</StUF:crossRefnummer>', $reply);

		$this->assertCount(1, $this->saved[StufZknSyncService::DEFAULT_ZAAK_SCHEMA]);
		$savedCase = $this->saved[StufZknSyncService::DEFAULT_ZAAK_SCHEMA][0]['object'];
		$this->assertSame('ZAAK-1', $savedCase['identificatie']);

		$savedMessage = $this->saved[StufZknSyncService::SCHEMA_MESSAGE][0]['object'];
		$this->assertSame('inbound', $savedMessage['direction']);
		$this->assertSame('processed', $savedMessage['status']);
		$this->assertSame('REF-1', $savedMessage['referentienummer']);

	}//end testReceiveInboundUpsertsZaakAndRepliesBv03()

	/**
	 * receiveInbound() with an untranslatable envelope persists a failed record and replies
	 * with a Fo03 that leaks no internal detail.
	 *
	 * @return void
	 */
	public function testReceiveInboundWithMalformedXmlRepliesFo03(): void {
		$reply = $this->service->receiveInbound('not xml at all');

		$this->assertStringContainsString('Fo03Bericht', $reply);
		$this->assertCount(1, $this->saved[StufZknSyncService::SCHEMA_MESSAGE]);
		$this->assertSame('failed', $this->saved[StufZknSyncService::SCHEMA_MESSAGE][0]['object']['status']);

	}//end testReceiveInboundWithMalformedXmlRepliesFo03()

	/**
	 * An edcLk01 that names no related zaak is answered with a Fo03 and a
	 * failed record, instead of escaping as a TypeError.
	 *
	 * @return void
	 */
	public function testReceiveInboundEdcLk01WithoutRelatedZaakRepliesFo03(): void {
		$xml = str_replace(
			'<zkn:isRelevantVoor><zkn:gerelateerde><zkn:identificatie>ZAAK-1</zkn:identificatie></zkn:gerelateerde></zkn:isRelevantVoor>',
			'',
			$this->edcLk01('REF-NOZAAK')
		);

		$reply = $this->service->receiveInbound($xml);

		$this->assertStringContainsString('Fo03Bericht', $reply);
		$this->assertCount(1, $this->saved[StufZknSyncService::SCHEMA_MESSAGE]);
		$this->assertSame('failed', $this->saved[StufZknSyncService::SCHEMA_MESSAGE][0]['object']['status']);

	}//end testReceiveInboundEdcLk01WithoutRelatedZaakRepliesFo03()

	/**
	 * A redelivered inbound message (same referentienummer, already processed) does not create a
	 * second stuf_message row and does not re-upsert the OR object — idempotency.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-07-16-stuf-zkn-bridge/specs/stuf-zkn-bridge/spec.md#scenario-a-redelivered-inbound-message-is-acknowledged-without-duplicating-state
	 * @spec openspec/specs/stuf-zkn-bridge/spec.md#scenario-a-redelivered-inbound-message-is-acknowledged-without-duplicating-state
	 */
	public function testRedeliveredInboundMessageDoesNotDuplicate(): void {
		$first = $this->service->receiveInbound($this->zakLk01(referenceNumber: 'REF-DUP'));
		$this->assertStringContainsString('Bv03Bericht', $first);
		$this->assertCount(1, $this->saved[StufZknSyncService::SCHEMA_MESSAGE]);
		$this->assertCount(1, $this->saved[StufZknSyncService::DEFAULT_ZAAK_SCHEMA]);

		// Seed the "already processed" message row the redelivery must find.
		$this->messages[] = $this->entity(
			[
				'direction' => 'inbound',
				'referentienummer' => 'REF-DUP',
				'status' => 'processed',
				'berichttype' => 'zakLk01',
			],
			'msg-dup'
		);

		$second = $this->service->receiveInbound($this->zakLk01(referenceNumber: 'REF-DUP'));

		$this->assertStringContainsString('Bv03Bericht', $second);
		// No NEW stuf_message row and no NEW zaak upsert were added for the redelivery.
		$this->assertCount(1, $this->saved[StufZknSyncService::SCHEMA_MESSAGE]);
		$this->assertCount(1, $this->saved[StufZknSyncService::DEFAULT_ZAAK_SCHEMA]);

	}//end testRedeliveredInboundMessageDoesNotDuplicate()

	/**
	 * verwerkingssoort=V (vervallen) on an existing zaak marks it vervallen rather than deleting it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zkn-bridge/spec.md#scenario-vervallen-marks-an-existing-zaak-vervallen-rather-than-deleting-it
	 */
	public function testVervallenMarksExistingZaakVervallenRatherThanDeleting(): void {
		$this->targets['zaken:zaak:ZAAK-1'] = $this->entity(
			['identificatie' => 'ZAAK-1', 'omschrijving' => 'Kapvergunning', 'status' => 'open'],
			'zaak-uuid-1'
		);

		$reply = $this->service->receiveInbound($this->zakLk01(processingKind: 'V'));

		$this->assertStringContainsString('Bv03Bericht', $reply);
		$savedCase = $this->saved[StufZknSyncService::DEFAULT_ZAAK_SCHEMA][0]['object'];
		$this->assertSame('vervallen', $savedCase['status']);
		$this->assertSame('Kapvergunning', $savedCase['omschrijving'], 'vervallen must not wipe other fields');

	}//end testVervallenMarksExistingZaakVervallenRatherThanDeleting()

	/**
	 * verwerkingssoort=V for an identificatie with no existing record is a no-op — still
	 * acknowledged, nothing written.
	 *
	 * @return void
	 */
	public function testVervallenForUnknownIdentificatieIsNoOp(): void {
		$reply = $this->service->receiveInbound($this->zakLk01(processingKind: 'V', identification: 'ZAAK-NEVER-SEEN'));

		$this->assertStringContainsString('Bv03Bericht', $reply);
		$this->assertArrayNotHasKey(StufZknSyncService::DEFAULT_ZAAK_SCHEMA, $this->saved);

	}//end testVervallenForUnknownIdentificatieIsNoOp()

	/**
	 * receiveInbound() with no active source configured is still acknowledgeable (inbound must
	 * never depend on a configured outbound source to accept a message).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-07-16-stuf-zkn-bridge/specs/stuf-zkn-bridge/spec.md#scenario-inbound-receipt-works-even-with-no-active-source-configured
	 * @spec openspec/specs/stuf-zkn-bridge/spec.md#scenario-inbound-receipt-works-even-with-no-active-source-configured
	 */
	public function testReceiveInboundWorksWithoutAnyConfiguredSource(): void {
		$reply = $this->service->receiveInbound($this->zakLk01());
		$this->assertStringContainsString('Bv03Bericht', $reply);

	}//end testReceiveInboundWorksWithoutAnyConfiguredSource()

	/**
	 * retryFailed() retries only failed outbound rows and is isolated per-row — one throwing
	 * retry never aborts the sweep.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-07-16-stuf-zkn-bridge/specs/stuf-zkn-bridge/spec.md#scenario-one-failing-retry-does-not-abort-the-sweep
	 * @spec openspec/specs/stuf-zkn-bridge/spec.md#scenario-one-failing-retry-does-not-abort-the-sweep
	 */
	public function testRetryFailedIsIsolatedPerRow(): void {
		$this->sources[] = $this->sourceEntity();

		$this->messages[] = $this->entity(
			['direction' => 'outbound', 'status' => 'failed', 'referentienummer' => 'REF-A'],
			'msg-a'
		);
		$this->messages[] = $this->entity(
			['direction' => 'outbound', 'status' => 'failed', 'referentienummer' => 'REF-B'],
			'msg-b'
		);
		$this->messages[] = $this->entity(
			['direction' => 'outbound', 'status' => 'sent', 'referentienummer' => 'REF-C'],
			'msg-c'
		);

		$call = 0;
		$this->logProvider->method('send')->willReturnCallback(
			function () use (&$call) {
				$call++;
				if ($call === 1) {
					throw new StufZknProviderException('still down');
				}

				return 'MOCK-RETRY-OK';
			}
		);

		$retried = $this->service->retryFailed();

		// Only 1 of the 2 failed rows succeeds; the sent row is never retried.
		$this->assertSame(1, $retried);
		$this->assertCount(1, $this->saved[StufZknSyncService::SCHEMA_MESSAGE]);
		$this->assertSame('msg-b', $this->saved[StufZknSyncService::SCHEMA_MESSAGE][0]['uuid']);
		$this->assertSame('sent', $this->saved[StufZknSyncService::SCHEMA_MESSAGE][0]['object']['status']);

	}//end testRetryFailedIsIsolatedPerRow()
	/**
	 * A failing OR upsert is recorded as a failed inbound message and
	 * answered with an Fo03 `processing_failed`; a redelivery of that
	 * reference is processed again and updates the same message row.
	 *
	 * @return void
	 */
	public function testAFailedUpsertRepliesFo03AndARedeliveryReprocessesTheSameRow(): void {
		$this->failTargetSaves = true;
		$this->logger->expects($this->once())->method('warning')
			->with($this->stringContains('inbound OR upsert failed: zaken register is read-only'));

		$reply = $this->service->receiveInbound($this->zakLk01(referenceNumber: 'REF-F'));

		$this->assertStringContainsString('Fo03Bericht', $reply);
		$this->assertStringContainsString('REF-F', $reply);
		$failed = $this->saved[StufZknSyncService::SCHEMA_MESSAGE][0];
		$this->assertSame('failed', $failed['object']['status']);
		$this->assertSame('zaken register is read-only', $failed['object']['error']);
		$this->assertNull($failed['uuid']);

		// The failed row is what the redelivery finds.
		$this->messages[] = $this->entity($failed['object'], 'msg-failed');
		$this->failTargetSaves = false;

		$second = $this->service->receiveInbound($this->zakLk01(referenceNumber: 'REF-F'));

		$this->assertStringContainsString('Bv03Bericht', $second);
		$retried = $this->saved[StufZknSyncService::SCHEMA_MESSAGE][1];
		$this->assertSame('processed', $retried['object']['status']);
		$this->assertSame('msg-failed', $retried['uuid']);
		$this->assertCount(1, $this->saved[StufZknSyncService::DEFAULT_ZAAK_SCHEMA]);

	}//end testAFailedUpsertRepliesFo03AndARedeliveryReprocessesTheSameRow()

	/**
	 * A second kennisgeving for a known identificatie updates that object in
	 * place rather than creating another.
	 *
	 * @return void
	 */
	public function testAnUpdateForAKnownIdentificatieUpdatesTheExistingObject(): void {
		$this->targets['zaken:zaak:ZAAK-1'] = $this->entity(['identificatie' => 'ZAAK-1'], 'zaak-uuid-1');

		$reply = $this->service->receiveInbound($this->zakLk01(processingKind: 'W', referenceNumber: 'REF-W'));

		$this->assertStringContainsString('Bv03Bericht', $reply);
		$saved = $this->saved[StufZknSyncService::DEFAULT_ZAAK_SCHEMA][0];
		$this->assertSame('zaak-uuid-1', $saved['uuid']);
		$this->assertSame('Kapvergunning', $saved['object']['omschrijving']);

	}//end testAnUpdateForAKnownIdentificatieUpdatesTheExistingObject()

	/**
	 * A document kennisgeving lands in the source's configured document
	 * register/schema, and in the defaults without a source.
	 *
	 * @return void
	 */
	public function testADocumentGoesToTheConfiguredDocumentTarget(): void {
		$this->service->receiveInbound($this->edcLk01('REF-D1'));
		$this->assertSame(StufZknSyncService::DEFAULT_DOCUMENT_REGISTER, $this->saved[StufZknSyncService::DEFAULT_DOCUMENT_SCHEMA][0]['register']);
		$this->assertSame('DOC-1', $this->saved[StufZknSyncService::DEFAULT_DOCUMENT_SCHEMA][0]['object']['identificatie']);

		$this->sources[] = $this->sourceEntity(['targetDocumentRegister' => 'dms', 'targetDocumentSchema' => 'stuk']);
		$this->service->receiveInbound($this->edcLk01('REF-D2'));

		$this->assertSame('dms', $this->saved['stuk'][0]['register']);
		$this->assertSame('DOC-1', $this->saved['stuk'][0]['object']['identificatie']);

	}//end testADocumentGoesToTheConfiguredDocumentTarget()

	/**
	 * A failed ZDS case message (it names its operation) is left to its own
	 * retry job and never re-sent here.
	 *
	 * @return void
	 */
	public function testRetryFailedSkipsZdsCaseMessages(): void {
		$this->sources[] = $this->sourceEntity();
		$this->messages[] = $this->entity(
			['direction' => 'outbound', 'status' => 'failed', 'referentienummer' => 'REF-Z', 'operation' => 'creeerZaak'],
			'msg-z'
		);
		$this->logProvider->expects($this->never())->method('send');

		$this->assertSame(0, $this->service->retryFailed());
		$this->assertArrayNotHasKey(StufZknSyncService::SCHEMA_MESSAGE, $this->saved);

	}//end testRetryFailedSkipsZdsCaseMessages()

	/**
	 * A minimal `edcLk01` envelope.
	 *
	 * @param string $referenceNumber The stuurgegevens referentienummer.
	 *
	 * @return string
	 */
	private function edcLk01(string $referenceNumber): string {
		return <<<XML
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"
                xmlns:StUF="http://www.egem.nl/StUF/StUF0301"
                xmlns:zkn="http://www.egem.nl/StUF/sector/zkn/0310">
  <soap:Body>
    <zkn:edcLk01>
      <zkn:stuurgegevens>
        <StUF:berichtcode>Lk01</StUF:berichtcode>
        <StUF:zender><StUF:organisatie>Gemeente X</StUF:organisatie></StUF:zender>
        <StUF:ontvanger><StUF:organisatie>Procest</StUF:organisatie></StUF:ontvanger>
        <StUF:referentienummer>{$referenceNumber}</StUF:referentienummer>
        <StUF:entiteittype>EDC</StUF:entiteittype>
      </zkn:stuurgegevens>
      <zkn:object StUF:entiteittype="EDC" StUF:verwerkingssoort="T">
        <zkn:identificatie>DOC-1</zkn:identificatie>
        <zkn:titel>Kapvergunning besluit</zkn:titel>
        <zkn:isRelevantVoor><zkn:gerelateerde><zkn:identificatie>ZAAK-1</zkn:identificatie></zkn:gerelateerde></zkn:isRelevantVoor>
      </zkn:object>
    </zkn:edcLk01>
  </soap:Body>
</soap:Envelope>
XML;

	}//end edcLk01()
}//end class

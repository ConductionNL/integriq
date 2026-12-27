<?php

/**
 * Unit tests for PeppolTransmissionService.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-07-12-peppol-access-point-connector/tasks.md#task-4
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Exception\PeppolProviderException;
use OCA\Integriq\Service\EventService;
use OCA\Integriq\Service\Peppol\LogPeppolAccessPointProvider;
use OCA\Integriq\Service\Peppol\RestPeppolAccessPointProvider;
use OCA\Integriq\Service\PeppolTransmissionService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\File\FileTarget;
use OCA\OpenRegister\Service\File\FileUpload;
use OCA\OpenRegister\Service\FileService as ORFileService;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use OCA\Integriq\Tests\Support\LegacyObjectArgs;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Tests for participant lookup + the outbound transmission lifecycle.
 *
 * @spec openspec/changes/archive/2026-07-12-peppol-access-point-connector/specs/peppol-access-point-connector/spec.md
 */
class PeppolTransmissionServiceTest extends TestCase {

	/**
	 * @var ORObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $objectService;

	/**
	 * @var LogPeppolAccessPointProvider|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $logProvider;

	/**
	 * @var RestPeppolAccessPointProvider|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $restProvider;

	/**
	 * @var EventService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $eventService;

	/**
	 * @var IL10N|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $l;

	/**
	 * @var LoggerInterface|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $logger;

	/**
	 * @var IRootFolder|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $rootFolder;

	/**
	 * @var ORFileService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $fileService;

	/**
	 * @var PeppolTransmissionService
	 */
	private PeppolTransmissionService $service;

	/**
	 * A minimal UBL invoice, as shillinq stores it in Nextcloud Files.
	 *
	 * @var string
	 */
	private const UBL = '<?xml version="1.0" encoding="UTF-8"?>'
		. '<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"><ID>2026-0142</ID></Invoice>';

	/**
	 * Where that invoice sits in Nextcloud Files.
	 *
	 * @var string
	 */
	private const UBL_PATH = '/admin/files/Invoices/2026-0142.xml';

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->objectService = ObjectServiceMockBuilder::make($this);
		$this->logProvider = $this->createMock(LogPeppolAccessPointProvider::class);
		$this->restProvider = $this->createMock(RestPeppolAccessPointProvider::class);
		$this->eventService = $this->createMock(EventService::class);
		$this->l = $this->createMock(IL10N::class);
		$this->l->method('t')->willReturnArgument(0);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->fileService = $this->createMock(ORFileService::class);

		$this->service = new PeppolTransmissionService(
			$this->objectService,
			$this->logProvider,
			$this->restProvider,
			$this->eventService,
			$this->l,
			$this->logger,
			$this->rootFolder,
			$this->fileService
		);

	}//end setUp()

	/**
	 * Build a real ObjectEntity for a given data payload (magic getters need the real Entity path).
	 *
	 * @param array $data The object data.
	 * @param string $uuid The entity uuid.
	 *
	 * @return ObjectEntity
	 */
	private function entity(array $data, string $uuid = 'uuid-1'): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject($data);
		$entity->setUuid($uuid);
		return $entity;
	}//end entity()

	/**
	 * A Nextcloud file node holding the given content.
	 *
	 * @param string $path The node's absolute path.
	 * @param string $content The file's content.
	 *
	 * @return File
	 */
	private function file(string $path, string $content): File {
		$file = $this->createMock(File::class);
		$file->method('getPath')->willReturn($path);
		$file->method('getContent')->willReturn($content);
		return $file;
	}//end file()

	/**
	 * Configure one active log-provider source and no existing transmission,
	 * and return the transmission the first save creates.
	 *
	 * @return ObjectEntity The queued transmission.
	 */
	private function givenActiveSourceAndNoTransmission(): ObjectEntity {
		$source = $this->entity(['type' => 'peppol', 'configuration' => ['provider' => 'log']]);

		$this->objectService->method('findAll')->willReturnCallback(
			function (array $config) use ($source) {
				$filters = ($config['filters'] ?? []);
				if (($filters['schema'] ?? null) === 'source') {
					return ['results' => [$source], 'total' => 1];
				}

				return ['results' => [], 'total' => 0];
			}
		);

		return $this->entity(
			[
				'objectUri' => '/apps/shillinq/invoices/2026-0142',
				'recipientPeppolId' => '0106:12345678',
				'documentType' => 'ubl-invoice-2.1',
				'status' => 'queued',
				'attempts' => [],
			],
			'tx-uuid-142'
		);
	}//end givenActiveSourceAndNoTransmission()

	/**
	 * An outbound request for the given payload reference.
	 *
	 * @param string $payloadFileUri The reference to the UBL document.
	 *
	 * @return array The CloudEvent data payload.
	 */
	private function outboundRequest(string $payloadFileUri): array {
		return [
			'sourceApp' => 'shillinq',
			'objectUri' => '/apps/shillinq/invoices/2026-0142',
			'recipientPeppolId' => '0106:12345678',
			'documentType' => 'ubl-invoice-2.1',
			'payloadFileUri' => $payloadFileUri,
		];
	}//end outboundRequest()

	/**
	 * A valid `scheme:identifier` peppolId passes validation.
	 *
	 * @return void
	 */
	public function testIsValidPeppolIdAcceptsValidShape(): void {
		$this->assertTrue($this->service->isValidPeppolId('0192:1234567890'));

	}//end testIsValidPeppolIdAcceptsValidShape()

	/**
	 * A malformed peppolId (no scheme:identifier shape) fails validation — REQ-001.
	 *
	 * @return void
	 */
	public function testIsValidPeppolIdRejectsMalformedShape(): void {
		$this->assertFalse($this->service->isValidPeppolId('not-a-peppol-id'));
		$this->assertFalse($this->service->isValidPeppolId(''));
		$this->assertFalse($this->service->isValidPeppolId('12:'));

	}//end testIsValidPeppolIdRejectsMalformedShape()

	/**
	 * resolveProvider selects the log provider by default and for explicit "log".
	 *
	 * @return void
	 */
	public function testResolveProviderDefaultsToLog(): void {
		$this->assertSame($this->logProvider, $this->service->resolveProvider([]));
		$this->assertSame($this->logProvider, $this->service->resolveProvider(['provider' => 'log']));

	}//end testResolveProviderDefaultsToLog()

	/**
	 * resolveProvider selects the REST provider for configuration.provider=rest.
	 *
	 * @return void
	 */
	public function testResolveProviderSelectsRestWhenConfigured(): void {
		$this->assertSame($this->restProvider, $this->service->resolveProvider(['provider' => 'rest']));

	}//end testResolveProviderSelectsRestWhenConfigured()

	/**
	 * lookupParticipant throws a descriptive error when no active Peppol source exists.
	 *
	 * @return void
	 */
	public function testLookupParticipantThrowsWhenNoSourceConfigured(): void {
		$this->objectService->method('findAll')->willReturn(['results' => [], 'total' => 0]);

		$this->expectException(PeppolProviderException::class);

		$this->service->lookupParticipant('0192:1234567890');

	}//end testLookupParticipantThrowsWhenNoSourceConfigured()

	/**
	 * lookupParticipant delegates to the configured provider with the source configuration.
	 *
	 * @return void
	 */
	public function testLookupParticipantDelegatesToProvider(): void {
		$source = $this->entity(['type' => 'peppol', 'configuration' => ['provider' => 'log', 'mockParticipants' => ['0192:1234567890']]]);
		$this->objectService->method('findAll')->willReturn(['results' => [$source], 'total' => 1]);

		$this->logProvider->expects($this->once())
			->method('lookupParticipant')
			->with($this->anything(), '0192:1234567890')
			->willReturn(['exists' => true, 'supportedDocTypes' => ['ubl-invoice-2.1']]);

		$result = $this->service->lookupParticipant('0192:1234567890');

		$this->assertTrue($result['exists']);

	}//end testLookupParticipantDelegatesToProvider()

	/**
	 * A fresh outbound.requested event creates a queued->sent transmission and emits one delivery-status event.
	 *
	 * @return void
	 */
	public function testHandleOutboundRequestedCreatesAndSendsTransmission(): void {
		$source = $this->entity(['type' => 'peppol', 'configuration' => ['provider' => 'log']]);

		$this->objectService->method('findAll')->willReturnCallback(
			function (array $config) use ($source) {
				$filters = ($config['filters'] ?? []);
				if (($filters['schema'] ?? null) === 'source') {
					return ['results' => [$source], 'total' => 1];
				}

				// No existing transmission for this objectUri+documentType yet.
				return ['results' => [], 'total' => 0];
			}
		);

		$created = $this->entity(
			[
				'objectUri' => '/objects/ar-invoice/1',
				'recipientPeppolId' => '0192:1234567890',
				'documentType' => 'ubl-invoice-2.1',
				'status' => 'queued',
				'attempts' => [],
			],
			'tx-uuid-1'
		);

		$this->objectService->expects($this->exactly(2))
			->method('saveObject')
			->willReturnOnConsecutiveCalls(
				$created,
				$this->entity(
					[
						'objectUri' => '/objects/ar-invoice/1',
						'recipientPeppolId' => '0192:1234567890',
						'documentType' => 'ubl-invoice-2.1',
						'status' => 'sent',
						'transmissionId' => 'MOCK-PEPPOL-1',
						'attempts' => [['at' => '2026-01-01T00:00:00+00:00', 'error' => null]],
					],
					'tx-uuid-1'
				)
			);

		$this->rootFolder->method('get')->willReturn($this->file(self::UBL_PATH, self::UBL));
		$this->logProvider->method('submitDocument')->willReturn('MOCK-PEPPOL-1');

		$this->eventService->expects($this->once())
			->method('emitCloudEvent')
			->with(
				PeppolTransmissionService::EVENT_TYPE_DELIVERY_STATUS,
				$this->anything(),
				'tx-uuid-1',
				$this->callback(static fn (array $data) => ($data['status'] ?? null) === 'sent')
			);

		$result = $this->service->handleOutboundRequested(
			[
				'sourceApp' => 'shillinq',
				'objectUri' => '/objects/ar-invoice/1',
				'recipientPeppolId' => '0192:1234567890',
				'documentType' => 'ubl-invoice-2.1',
				'payloadFileUri' => self::UBL_PATH,
			]
		);

		$this->assertNotNull($result);
		$this->assertSame('sent', $result->getObject()['status']);
		$this->assertSame('MOCK-PEPPOL-1', $result->getObject()['transmissionId']);

	}//end testHandleOutboundRequestedCreatesAndSendsTransmission()

	/**
	 * A redelivered event for an already-sent transmission is idempotent — no second submission.
	 *
	 * @return void
	 */
	public function testHandleOutboundRequestedIsIdempotentForAlreadySentTransmission(): void {
		$existing = $this->entity(
			[
				'objectUri' => '/objects/ar-invoice/1',
				'recipientPeppolId' => '0192:1234567890',
				'documentType' => 'ubl-invoice-2.1',
				'status' => 'sent',
				'transmissionId' => 'MOCK-PEPPOL-1',
				'attempts' => [['at' => '2026-01-01T00:00:00+00:00', 'error' => null]],
			],
			'tx-uuid-1'
		);

		$this->objectService->method('findAll')->willReturn(['results' => [$existing], 'total' => 1]);
		$this->objectService->expects($this->never())->method('saveObject');
		$this->logProvider->expects($this->never())->method('submitDocument');
		$this->eventService->expects($this->never())->method('emitCloudEvent');

		$result = $this->service->handleOutboundRequested(
			[
				'objectUri' => '/objects/ar-invoice/1',
				'recipientPeppolId' => '0192:1234567890',
				'documentType' => 'ubl-invoice-2.1',
			]
		);

		$this->assertSame('sent', $result->getObject()['status']);

	}//end testHandleOutboundRequestedIsIdempotentForAlreadySentTransmission()

	/**
	 * Missing required fields on the event payload are ignored (no crash, no persistence).
	 *
	 * @return void
	 */
	public function testHandleOutboundRequestedIgnoresIncompletePayload(): void {
		$this->objectService->expects($this->never())->method('saveObject');

		$result = $this->service->handleOutboundRequested(['objectUri' => '/objects/ar-invoice/1']);

		$this->assertNull($result);

	}//end testHandleOutboundRequestedIgnoresIncompletePayload()

	/**
	 * A transmission that has exhausted its retry budget (status=failed, MAX_ATTEMPTS attempts)
	 * stays dead-lettered on a redelivery: no further AP call.
	 *
	 * @return void
	 */
	public function testHandleOutboundRequestedStaysDeadLetteredWhenBudgetExhausted(): void {
		$exhaustedAttempts = array_fill(0, PeppolTransmissionService::MAX_ATTEMPTS, ['at' => '2026-01-01T00:00:00+00:00', 'error' => 'boom']);
		$existing = $this->entity(
			[
				'objectUri' => '/objects/ar-invoice/1',
				'recipientPeppolId' => '0192:1234567890',
				'documentType' => 'ubl-invoice-2.1',
				'status' => 'failed',
				'attempts' => $exhaustedAttempts,
			],
			'tx-uuid-1'
		);

		$this->objectService->method('findAll')->willReturn(['results' => [$existing], 'total' => 1]);
		$this->objectService->expects($this->never())->method('saveObject');
		$this->logProvider->expects($this->never())->method('submitDocument');

		$result = $this->service->handleOutboundRequested(
			[
				'objectUri' => '/objects/ar-invoice/1',
				'recipientPeppolId' => '0192:1234567890',
				'documentType' => 'ubl-invoice-2.1',
			]
		);

		$this->assertSame('failed', $result->getObject()['status']);

	}//end testHandleOutboundRequestedStaysDeadLetteredWhenBudgetExhausted()

	/**
	 * A submission that throws moves the transmission to failed, records the attempt, and emits a failed event.
	 *
	 * @return void
	 */
	public function testHandleOutboundRequestedRecordsFailedAttemptOnException(): void {
		$source = $this->entity(['type' => 'peppol', 'configuration' => ['provider' => 'log']]);

		$this->objectService->method('findAll')->willReturnCallback(
			function (array $config) use ($source) {
				$filters = ($config['filters'] ?? []);
				if (($filters['schema'] ?? null) === 'source') {
					return ['results' => [$source], 'total' => 1];
				}

				return ['results' => [], 'total' => 0];
			}
		);

		$created = $this->entity(
			[
				'objectUri' => '/objects/ar-invoice/1',
				'recipientPeppolId' => '0192:1234567890',
				'documentType' => 'ubl-invoice-2.1',
				'status' => 'queued',
				'attempts' => [],
			],
			'tx-uuid-1'
		);
		$failed = $this->entity(
			[
				'objectUri' => '/objects/ar-invoice/1',
				'recipientPeppolId' => '0192:1234567890',
				'documentType' => 'ubl-invoice-2.1',
				'status' => 'failed',
				'attempts' => [['at' => '2026-01-01T00:00:00+00:00', 'error' => 'AP unreachable']],
			],
			'tx-uuid-1'
		);

		$this->objectService->method('saveObject')->willReturnOnConsecutiveCalls($created, $failed);

		$this->rootFolder->method('get')->willReturn($this->file(self::UBL_PATH, self::UBL));
		// The document is readable, so the failure recorded is the access point's.
		$this->logProvider->expects($this->once())->method('submitDocument')->willThrowException(new PeppolProviderException(message: 'AP unreachable'));

		$this->eventService->expects($this->once())
			->method('emitCloudEvent')
			->with(
				PeppolTransmissionService::EVENT_TYPE_DELIVERY_STATUS,
				$this->anything(),
				'tx-uuid-1',
				$this->callback(static fn (array $data) => ($data['status'] ?? null) === 'failed')
			);

		$result = $this->service->handleOutboundRequested(
			[
				'objectUri' => '/objects/ar-invoice/1',
				'recipientPeppolId' => '0192:1234567890',
				'documentType' => 'ubl-invoice-2.1',
				'payloadFileUri' => self::UBL_PATH,
			]
		);

		$this->assertSame('failed', $result->getObject()['status']);

	}//end testHandleOutboundRequestedRecordsFailedAttemptOnException()

	/**
	 * REQ-008: the access point receives the XML of the file `payloadFileUri`
	 * names by absolute path, not the path itself. Before the fix the
	 * reference string was passed on as the document.
	 *
	 * @return void
	 */
	public function testSubmitsTheUblContentNotItsReference(): void {
		$created = $this->givenActiveSourceAndNoTransmission();
		$this->objectService->method('saveObject')->willReturnOnConsecutiveCalls($created, $created);

		$this->rootFolder->method('get')->willReturnCallback(
			fn (string $path) => $path === self::UBL_PATH ? $this->file(self::UBL_PATH, self::UBL) : throw new NotFoundException($path)
		);

		$this->logProvider->expects($this->once())
			->method('submitDocument')
			->with($this->anything(), '0106:12345678', 'ubl-invoice-2.1', self::UBL)
			->willReturn('MOCK-PEPPOL-142');

		$this->service->handleOutboundRequested($this->outboundRequest(self::UBL_PATH));

	}//end testSubmitsTheUblContentNotItsReference()

	/**
	 * REQ-008: a `nextcloud-file:<id>` reference is read by file id.
	 *
	 * @return void
	 */
	public function testSubmitsTheUblNamedByFileId(): void {
		$created = $this->givenActiveSourceAndNoTransmission();
		$this->objectService->method('saveObject')->willReturnOnConsecutiveCalls($created, $created);

		$this->rootFolder->method('getFirstNodeById')->willReturnCallback(
			fn (int $id) => $id === 4711 ? $this->file(self::UBL_PATH, self::UBL) : null
		);

		$this->logProvider->expects($this->once())
			->method('submitDocument')
			->with($this->anything(), '0106:12345678', 'ubl-invoice-2.1', self::UBL)
			->willReturn('MOCK-PEPPOL-142');

		$this->service->handleOutboundRequested($this->outboundRequest('nextcloud-file:4711'));

	}//end testSubmitsTheUblNamedByFileId()

	/**
	 * REQ-008: a reference that does not resolve fails the transmission with
	 * "payload not readable" and the reference, and no call reaches the
	 * access point. The attempt is recorded, so the existing retry budget and
	 * dead-letter path apply.
	 *
	 * @return void
	 */
	public function testUnreadableReferenceFailsWithoutCallingTheAccessPoint(): void {
		$created = $this->givenActiveSourceAndNoTransmission();
		$missing = '/admin/files/Invoices/missing.xml';

		$this->rootFolder->method('get')->willThrowException(new NotFoundException($missing));

		$saved = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object) use (&$saved, $created) {
				$saved[] = $object;
				return (count($saved) === 1) ? $created : $this->entity($object, 'tx-uuid-142');
			}
		);

		$this->logProvider->expects($this->never())->method('submitDocument');

		$result = $this->service->handleOutboundRequested($this->outboundRequest($missing));

		$this->assertSame('failed', $result->getObject()['status']);
		$this->assertStringContainsString('payload not readable', (string)$result->getObject()['detail']);
		$this->assertStringContainsString($missing, (string)$result->getObject()['detail']);
		$this->assertCount(1, $result->getObject()['attempts']);

	}//end testUnreadableReferenceFailsWithoutCallingTheAccessPoint()

	/**
	 * A path outside a user's `files/` tree is not read, so a request cannot
	 * make integriq send app data or another storage root.
	 *
	 * @return void
	 */
	public function testPathOutsideUserFilesIsNotRead(): void {
		$this->givenActiveSourceAndNoTransmission();
		$this->objectService->method('saveObject')->willReturnCallback(
			fn (array $object) => $this->entity($object, 'tx-uuid-142')
		);

		$this->rootFolder->expects($this->never())->method('get');
		$this->logProvider->expects($this->never())->method('submitDocument');

		$result = $this->service->handleOutboundRequested($this->outboundRequest('/appdata_oc123/integriq/secret.xml'));

		$this->assertSame('failed', $result->getObject()['status']);

	}//end testPathOutsideUserFilesIsNotRead()

	/**
	 * A signed delivery callback for a known transmissionId advances the transmission and emits a status event.
	 *
	 * @spec openspec/specs/peppol-access-point-connector/spec.md#scenario-a-signed-delivery-callback-advances-the-transmission
	 *
	 * @return void
	 */
	public function testHandleDeliveryCallbackAdvancesKnownTransmission(): void {
		$existing = $this->entity(
			[
				'objectUri' => '/objects/ar-invoice/1',
				'recipientPeppolId' => '0192:1234567890',
				'documentType' => 'ubl-invoice-2.1',
				'status' => 'sent',
				'transmissionId' => 'AP-TX-123',
			],
			'tx-uuid-1'
		);

		$this->objectService->method('findAll')->willReturn(['results' => [$existing], 'total' => 1]);

		$updated = $this->entity(
			array_merge($existing->getObject(), ['status' => 'delivered', 'detail' => 'Accepted']),
			'tx-uuid-1'
		);
		$this->objectService->method('saveObject')->willReturn($updated);

		$this->eventService->expects($this->once())
			->method('emitCloudEvent')
			->with(
				PeppolTransmissionService::EVENT_TYPE_DELIVERY_STATUS,
				$this->anything(),
				'tx-uuid-1',
				$this->callback(static fn (array $data) => ($data['status'] ?? null) === 'delivered')
			);

		$result = $this->service->handleDeliveryCallback('AP-TX-123', 'delivered', 'Accepted');

		$this->assertSame('delivered', $result->getObject()['status']);

	}//end testHandleDeliveryCallbackAdvancesKnownTransmission()

	/**
	 * The public delivery callback has no user, so its lookup and its write are system calls.
	 *
	 * @return void
	 */
	public function testTheDeliveryCallbackReadsAndWritesAsTheSystem(): void {
		$existing = $this->entity(['status' => 'sent', 'transmissionId' => 'AP-TX-123'], 'tx-uuid-1');

		$this->objectService->expects($this->once())->method('findAll')
			->with($this->anything(), false, false)
			->willReturn(['results' => [$existing], 'total' => 1]);
		$this->objectService->expects($this->once())->method('saveObject')
			->with($this->anything(), $this->anything(), false)
			->willReturn($this->entity(['status' => 'delivered'], 'tx-uuid-1'));

		$this->service->handleDeliveryCallback('AP-TX-123', 'delivered', 'Accepted');

	}//end testTheDeliveryCallbackReadsAndWritesAsTheSystem()

	/**
	 * A rejection callback with no supplied detail is given a non-empty default (REQ-004).
	 *
	 * @spec openspec/specs/peppol-access-point-connector/spec.md#scenario-a-rejection-carries-a-detail-message
	 *
	 * @return void
	 */
	public function testHandleDeliveryCallbackRejectionGetsNonEmptyDefaultDetail(): void {
		$existing = $this->entity(
			['objectUri' => '/objects/ar-invoice/1', 'status' => 'sent', 'transmissionId' => 'AP-TX-123'],
			'tx-uuid-1'
		);
		$this->objectService->method('findAll')->willReturn(['results' => [$existing], 'total' => 1]);

		$captured = null;
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object, ...$rest) use (&$captured) {
				$rest = array_slice(LegacyObjectArgs::positional(method: 'saveObject', args: [$object, ...$rest]), 1);
				$captured = $object;
				return $this->entity($object, 'tx-uuid-1');
			}
		);

		$this->service->handleDeliveryCallback('AP-TX-123', 'rejected', null);

		$this->assertNotEmpty($captured['detail']);

	}//end testHandleDeliveryCallbackRejectionGetsNonEmptyDefaultDetail()

	/**
	 * A rejection callback with a reason emits a status event whose payload says rejected and carries the reason (REQ-004).
	 *
	 * @spec openspec/specs/peppol-access-point-connector/spec.md#scenario-a-rejection-carries-a-detail-message
	 *
	 * @return void
	 */
	public function testARejectionEmitsAnEventWithItsDetail(): void {
		$existing = $this->entity(
			['objectUri' => '/objects/ar-invoice/1', 'status' => 'sent', 'transmissionId' => 'AP-TX-123'],
			'tx-uuid-1'
		);
		$this->objectService->method('findAll')->willReturn(['results' => [$existing], 'total' => 1]);
		$this->objectService->method('saveObject')->willReturnCallback(
			fn (array $object): ObjectEntity => $this->entity($object, 'tx-uuid-1')
		);
		$emitted = null;
		$this->eventService->expects($this->once())
			->method('emitCloudEvent')
			->willReturnCallback(
				static function (string $type, string $source, ?string $subject, array $data) use (&$emitted): array {
					$emitted = $data;
					return [];
				}
			);

		$this->service->handleDeliveryCallback('AP-TX-123', 'rejected', 'Unknown recipient');

		$this->assertSame('rejected', $emitted['status']);
		$this->assertSame('Unknown recipient', $emitted['detail']);

	}//end testARejectionEmitsAnEventWithItsDetail()

	/**
	 * A callback for an unknown transmissionId is a no-op (recorded via log) — never a crash.
	 *
	 * @return void
	 */
	public function testHandleDeliveryCallbackUnknownTransmissionIdIsNoOp(): void {
		$this->objectService->method('findAll')->willReturn(['results' => [], 'total' => 0]);
		$this->objectService->expects($this->never())->method('saveObject');
		$this->eventService->expects($this->never())->method('emitCloudEvent');

		$result = $this->service->handleDeliveryCallback('UNKNOWN-TX', 'delivered', null);

		$this->assertNull($result);

	}//end testHandleDeliveryCallbackUnknownTransmissionIdIsNoOp()

	/**
	 * An unsupported status on the callback is ignored, not persisted.
	 *
	 * @return void
	 */
	public function testHandleDeliveryCallbackUnsupportedStatusIsIgnored(): void {
		$this->objectService->expects($this->never())->method('findAll');
		$this->objectService->expects($this->never())->method('saveObject');

		$result = $this->service->handleDeliveryCallback('AP-TX-123', 'queued', null);

		$this->assertNull($result);

	}//end testHandleDeliveryCallbackUnsupportedStatusIsIgnored()

	/**
	 * The inbound document records saved, in order, as [uuid, data].
	 *
	 * @var list<array{0: string|null, 1: array}>
	 */
	private array $inboundSaves = [];

	/**
	 * One active source with the given provider, and the given existing inbound record.
	 * Every inbound save is recorded and answered with an entity carrying uuid `in-uuid-1`.
	 *
	 * @param string            $provider The source's provider.
	 * @param ObjectEntity|null $existing The inbound record already stored for the reference.
	 *
	 * @return void
	 */
	private function givenInbound(string $provider = 'log', ?ObjectEntity $existing = null): void {
		$source = $this->entity(['type' => 'peppol', 'configuration' => ['provider' => $provider, 'baseUrl' => 'https://ap.example']]);
		$this->objectService->method('findAll')->willReturnCallback(
			function (array $config, bool $_rbac = true) use ($source, $existing) {
				$schema = ($config['filters']['schema'] ?? null);
				if ($schema === 'source') {
					// The webhook's account cannot read sources: only an engine read finds one.
					return ['results' => ($_rbac === false) ? [$source] : [], 'total' => 1];
				}

				if ($schema === PeppolTransmissionService::SCHEMA_INBOUND_DOCUMENT && $existing !== null) {
					return ['results' => [$existing], 'total' => 1];
				}

				return ['results' => [], 'total' => 0];
			}
		);
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options = new ObjectSaveOptions(), bool $_rbac = true): ObjectEntity {
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$this->assertSame('integriq', $register);
				$this->assertSame(PeppolTransmissionService::SCHEMA_INBOUND_DOCUMENT, $schema);
				// No account may write the schema: integriq writes it in system context.
				$this->assertFalse($_rbac);
				$this->inboundSaves[] = [$uuid, $object];
				return $this->entity($object, 'in-uuid-1');
			}
		);
	}//end givenInbound()

	/**
	 * A stored Nextcloud file with an id and a name.
	 *
	 * @return File
	 */
	private function storedFile(): File {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(9001);
		$file->method('getName')->willReturn('peppol-inbound-in-uuid-1.xml');
		return $file;
	}//end storedFile()

	/**
	 * REQ-009: an inbound document is fetched, stored as a file on a
	 * peppol_inbound_document, and the event names that object and its file.
	 *
	 * @return void
	 */
	public function testAnInboundDocumentIsStoredAndAnnouncedWithItsFile(): void {
		$this->givenInbound();
		$this->logProvider->expects($this->once())->method('fetchInboundDocument')
			->with(['provider' => 'log', 'baseUrl' => 'https://ap.example'], 'AP-DOC-9')
			->willReturn(self::UBL);
		$this->fileService->expects($this->once())->method('addFile')->willReturnCallback(
			function (FileTarget $target, FileUpload $upload): File {
				$this->assertSame('in-uuid-1', $target->object->getUuid());
				$this->assertSame('peppol-inbound-in-uuid-1.xml', $upload->fileName);
				$this->assertSame(self::UBL, $upload->content);
				$this->assertFalse($upload->share);
				return $this->storedFile();
			}
		);
		$this->eventService->expects($this->once())
			->method('emitCloudEvent')
			->with(
				PeppolTransmissionService::EVENT_TYPE_INBOUND_RECEIVED,
				'/peppol/inbound',
				'0106:12345678',
				[
					'senderPeppolId' => '0106:12345678',
					'documentType' => 'ubl-invoice-2.1',
					'payloadReference' => 'integriq/peppol_inbound_document/in-uuid-1',
					'payloadFileId' => 9001,
					'payloadFileName' => 'peppol-inbound-in-uuid-1.xml',
				]
			)
			->willReturn(['event']);

		$result = $this->service->handleInboundDocument('0106:12345678', 'ubl-invoice-2.1', 'AP-DOC-9');

		$this->assertSame(['event'], $result);
		$this->assertCount(2, $this->inboundSaves);
		$this->assertNull($this->inboundSaves[0][0]);
		$this->assertSame('AP-DOC-9', $this->inboundSaves[0][1]['accessPointReference']);
		$this->assertSame('0106:12345678', $this->inboundSaves[0][1]['senderPeppolId']);
		$this->assertSame('in-uuid-1', $this->inboundSaves[1][0]);
		$this->assertSame('stored', $this->inboundSaves[1][1]['status']);
		$this->assertSame(9001, $this->inboundSaves[1][1]['fileId']);
		$this->assertSame('peppol-inbound-in-uuid-1.xml', $this->inboundSaves[1][1]['fileName']);
		$this->assertNull($this->inboundSaves[1][1]['detail']);
	}//end testAnInboundDocumentIsStoredAndAnnouncedWithItsFile()

	/**
	 * REQ-009: a fetch that fails leaves the record fetch-failed with the reason, and emits nothing.
	 *
	 * @return void
	 */
	public function testAFailedFetchLeavesTheRecordFetchFailedAndEmitsNothing(): void {
		$this->givenInbound(provider: 'rest');
		$this->restProvider->method('fetchInboundDocument')
			->willThrowException(new PeppolProviderException(message: 'The Peppol Access Point responded with HTTP 500.'));
		$this->fileService->expects($this->never())->method('addFile');
		$this->eventService->expects($this->never())->method('emitCloudEvent');

		$result = $this->service->handleInboundDocument('0106:12345678', 'ubl-invoice-2.1', 'AP-DOC-9');

		$this->assertSame([], $result);
		$last = end($this->inboundSaves);
		$this->assertSame('in-uuid-1', $last[0]);
		$this->assertSame('fetch-failed', $last[1]['status']);
		$this->assertSame('The Peppol Access Point responded with HTTP 500.', $last[1]['detail']);
	}//end testAFailedFetchLeavesTheRecordFetchFailedAndEmitsNothing()

	/**
	 * Without an active Peppol source the document cannot be fetched: fetch-failed, nothing emitted.
	 *
	 * @return void
	 */
	public function testWithoutASourceTheRecordIsFetchFailed(): void {
		$this->objectService->method('findAll')->willReturn(['results' => [], 'total' => 0]);
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options = new ObjectSaveOptions()): ObjectEntity {
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$this->inboundSaves[] = [$uuid, $object];
				return $this->entity($object, 'in-uuid-1');
			}
		);
		$this->eventService->expects($this->never())->method('emitCloudEvent');

		$this->assertSame([], $this->service->handleInboundDocument('0106:12345678', 'ubl-invoice-2.1', 'AP-DOC-9'));
		$this->assertSame('fetch-failed', end($this->inboundSaves)[1]['status']);
		$this->assertSame('No active Peppol source is configured; the inbound document cannot be fetched.', end($this->inboundSaves)[1]['detail']);
	}//end testWithoutASourceTheRecordIsFetchFailed()

	/**
	 * A redelivered notification retries a fetch-failed record on the same object.
	 *
	 * @return void
	 */
	public function testARedeliveryRetriesAFetchFailedRecord(): void {
		$existing = $this->entity(
			['senderPeppolId' => '0106:12345678', 'documentType' => 'ubl-invoice-2.1', 'accessPointReference' => 'AP-DOC-9', 'status' => 'fetch-failed', 'detail' => 'HTTP 500'],
			'in-uuid-1'
		);
		$this->givenInbound(existing: $existing);
		$this->logProvider->method('fetchInboundDocument')->willReturn(self::UBL);
		$this->fileService->expects($this->once())->method('addFile')->willReturn($this->storedFile());
		$this->eventService->expects($this->once())->method('emitCloudEvent')->willReturn(['event']);

		$this->assertSame(['event'], $this->service->handleInboundDocument('0106:12345678', 'ubl-invoice-2.1', 'AP-DOC-9'));
		$this->assertSame(['in-uuid-1', 'in-uuid-1'], array_column($this->inboundSaves, 0));
		$this->assertSame('stored', end($this->inboundSaves)[1]['status']);
	}//end testARedeliveryRetriesAFetchFailedRecord()

	/**
	 * A redelivery of a document already stored fetches, saves and emits nothing.
	 *
	 * @return void
	 */
	public function testARedeliveryOfAStoredDocumentIsANoOp(): void {
		$existing = $this->entity(['accessPointReference' => 'AP-DOC-9', 'status' => 'stored', 'fileId' => 9001], 'in-uuid-1');
		$this->givenInbound(existing: $existing);
		$this->logProvider->expects($this->never())->method('fetchInboundDocument');
		$this->fileService->expects($this->never())->method('addFile');
		$this->eventService->expects($this->never())->method('emitCloudEvent');

		$this->assertSame([], $this->service->handleInboundDocument('0106:12345678', 'ubl-invoice-2.1', 'AP-DOC-9'));
		$this->assertSame([], $this->inboundSaves);
	}//end testARedeliveryOfAStoredDocumentIsANoOp()
	/**
	 * A delivered callback without a detail is given the default delivered text (REQ-004).
	 *
	 * @return void
	 */
	public function testHandleDeliveryCallbackDeliveredGetsDefaultDetail(): void {
		$existing = $this->entity(
			['objectUri' => '/objects/ar-invoice/1', 'status' => 'sent', 'transmissionId' => 'AP-TX-123'],
			'tx-uuid-1'
		);
		$this->objectService->method('findAll')->willReturn(['results' => [$existing], 'total' => 1]);

		$captured = null;
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object) use (&$captured) {
				$captured = $object;
				return $this->entity($object, 'tx-uuid-1');
			}
		);

		$this->service->handleDeliveryCallback('AP-TX-123', 'delivered', '');

		$this->assertSame('delivered', $captured['status']);
		$this->assertSame('Transmission delivered', $captured['detail']);
	}//end testHandleDeliveryCallbackDeliveredGetsDefaultDetail()

	/**
	 * A file-id reference that is not a number names no file; the access point is not called.
	 *
	 * @return void
	 */
	public function testANonNumericFileIdIsNotRead(): void {
		$created = $this->givenActiveSourceAndNoTransmission();
		$saved = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object) use (&$saved, $created) {
				$saved[] = $object;
				return (count($saved) === 1) ? $created : $this->entity($object, 'tx-uuid-142');
			}
		);
		$this->rootFolder->expects($this->never())->method('getFirstNodeById');
		$this->logProvider->expects($this->never())->method('submitDocument');

		$result = $this->service->handleOutboundRequested($this->outboundRequest('nextcloud-file:47a1'));

		$this->assertSame('failed', $result->getObject()['status']);
		$this->assertStringContainsString('payload not readable', (string)$result->getObject()['detail']);
	}//end testANonNumericFileIdIsNotRead()

	/**
	 * A failed transmission with retry budget left is retried on the same record.
	 *
	 * @return void
	 */
	public function testHandleOutboundRequestedRetriesAFailedTransmissionWithBudgetLeft(): void {
		$source = $this->entity(['type' => 'peppol', 'configuration' => ['provider' => 'log']]);
		$existing = $this->entity(
			[
				'objectUri' => '/objects/ar-invoice/1',
				'recipientPeppolId' => '0192:1234567890',
				'documentType' => 'ubl-invoice-2.1',
				'status' => 'failed',
				'attempts' => [['at' => '2026-01-01T00:00:00+00:00', 'error' => 'boom']],
			],
			'tx-uuid-1'
		);
		$this->objectService->method('findAll')->willReturnCallback(
			static function (array $config) use ($source, $existing) {
				if (($config['filters']['schema'] ?? null) === 'source') {
					return ['results' => [$source], 'total' => 1];
				}

				return ['results' => [$existing], 'total' => 1];
			}
		);
		$this->objectService->expects($this->once())->method('saveObject')
			->with($this->callback(static fn (array $data): bool => $data['status'] === 'sent' && count($data['attempts']) === 2))
			->willReturnCallback(fn (array $data): ObjectEntity => $this->entity($data, 'tx-uuid-1'));
		$this->rootFolder->method('get')->willReturn($this->file(self::UBL_PATH, self::UBL));
		$this->logProvider->expects($this->once())->method('submitDocument')->willReturn('MOCK-PEPPOL-2');

		$result = $this->service->handleOutboundRequested(
			[
				'objectUri' => '/objects/ar-invoice/1',
				'recipientPeppolId' => '0192:1234567890',
				'documentType' => 'ubl-invoice-2.1',
				'payloadFileUri' => self::UBL_PATH,
			]
		);

		$this->assertSame('sent', $result->getObject()['status']);
		$this->assertSame('MOCK-PEPPOL-2', $result->getObject()['transmissionId']);
	}//end testHandleOutboundRequestedRetriesAFailedTransmissionWithBudgetLeft()

	/**
	 * A source whose configuration is not an object fetches with an empty configuration.
	 *
	 * @return void
	 */
	public function testAnUnreadableSourceConfigurationFetchesWithNone(): void {
		$source = $this->entity(['type' => 'peppol', 'configuration' => 'not-an-object']);
		$this->objectService->method('findAll')->willReturnCallback(
			static function (array $config) use ($source) {
				if (($config['filters']['schema'] ?? null) === 'source') {
					return ['results' => [$source], 'total' => 1];
				}

				return ['results' => [], 'total' => 0];
			}
		);
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options = new ObjectSaveOptions()): ObjectEntity {
				$this->inboundSaves[] = [$options->uuid, $object];
				return $this->entity($object, 'in-uuid-1');
			}
		);
		$this->logProvider->expects($this->once())->method('fetchInboundDocument')->with([], 'AP-DOC-9')->willReturn(self::UBL);
		$this->fileService->method('addFile')->willReturn($this->storedFile());
		$this->eventService->method('emitCloudEvent')->willReturn(['event']);

		$this->assertSame(['event'], $this->service->handleInboundDocument('0106:12345678', 'ubl-invoice-2.1', 'AP-DOC-9'));
	}//end testAnUnreadableSourceConfigurationFetchesWithNone()

	/**
	 * A notification without an Access Point reference never looks a record up: it starts a new one.
	 *
	 * @return void
	 */
	public function testAnEmptyReferenceStartsANewRecordWithoutALookup(): void {
		$this->givenInbound();
		$this->logProvider->method('fetchInboundDocument')->willReturn(self::UBL);
		$this->fileService->method('addFile')->willReturn($this->storedFile());
		$this->eventService->method('emitCloudEvent')->willReturn(['event']);

		$this->service->handleInboundDocument('0106:12345678', 'ubl-invoice-2.1', '');

		$this->assertNull($this->inboundSaves[0][0]);
		$this->assertSame('', $this->inboundSaves[0][1]['accessPointReference']);
	}//end testAnEmptyReferenceStartsANewRecordWithoutALookup()
}//end class

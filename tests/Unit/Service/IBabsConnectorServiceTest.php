<?php

/**
 * Unit tests for IBabsConnectorService.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-8
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\IBabsConnectorService;
use OCA\Integriq\Service\ProposalDocuments;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCP\Files\Conversion\IConversionManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for the iBabs connector service.
 *
 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-8
 */
class IBabsConnectorServiceTest extends TestCase {

	/**
	 * @var IBabsConnectorService
	 */
	private IBabsConnectorService $service;

	/**
	 * @var CallService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $callService;

	/**
	 * @var IRootFolder|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $rootFolder;

	/**
	 * @var IConversionManager|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $conversions;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		// IBabsConnectorService constructor signature (2 args): CallService,
		// LoggerInterface. The previous version mocked the legacy SourceMapper
		// and passed it as arg 2 — a pre-existing test bug from before OR
		// cutover, surfaced once #1015 unblocked the suite from crashing at
		// the moment SourceMapper was looked up (OR removed that class).
		$this->callService = $this->createMock(CallService::class);
		$logger = $this->createMock(LoggerInterface::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->conversions = $this->createMock(IConversionManager::class);

		$this->service = new IBabsConnectorService(
			$this->callService,
			$logger,
			$this->rootFolder,
			new ProposalDocuments($this->rootFolder, $this->conversions)
		);

	}//end setUp()

	/**
	 * Test that besluit status mapping works correctly for aangenomen.
	 *
	 * @return void
	 */
	public function testMapBesluitStatusAangenomen(): void {
		$result = $this->service->mapDecisionStatus('aangenomen');
		$this->assertSame('Besluit: aangenomen', $result);

	}//end testMapBesluitStatusAangenomen()

	/**
	 * Test that besluit status mapping handles verworpen.
	 *
	 * @return void
	 */
	public function testMapBesluitStatusVerworpen(): void {
		$result = $this->service->mapDecisionStatus('verworpen');
		$this->assertSame('Besluit: verworpen', $result);

	}//end testMapBesluitStatusVerworpen()

	/**
	 * Test that besluit status mapping handles aangehouden.
	 *
	 * @return void
	 */
	public function testMapBesluitStatusAangehouden(): void {
		$result = $this->service->mapDecisionStatus('aangehouden');
		$this->assertSame('Besluit: aangehouden', $result);

	}//end testMapBesluitStatusAangehouden()

	/**
	 * Test that besluit status mapping handles doorgeschoven.
	 *
	 * @return void
	 */
	public function testMapBesluitStatusDoorgeschoven(): void {
		$result = $this->service->mapDecisionStatus('doorgeschoven');
		$this->assertSame('Besluit: doorgeschoven', $result);

	}//end testMapBesluitStatusDoorgeschoven()

	/**
	 * Test that unknown besluit status returns onbekend.
	 *
	 * @return void
	 */
	public function testMapBesluitStatusUnknown(): void {
		$result = $this->service->mapDecisionStatus('unknown-status');
		$this->assertSame('Besluit: onbekend', $result);

	}//end testMapBesluitStatusUnknown()

	/**
	 * Test that testConnection fails without organisatieId.
	 *
	 * @return void
	 */
	public function testTestConnectionFailsWithoutOrganisatieId(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => []],
			'ibabs-source-1'
		);

		$result = $this->service->testConnection($source);

		$this->assertFalse($result['success']);
		$this->assertStringContainsString('Organisation ID', $result['message']);

	}//end testTestConnectionFailsWithoutOrganisatieId()

	/**
	 * Test that testConnection returns success on HTTP 200.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-test-connection-to-ibabs
	 */
	public function testTestConnectionSuccess(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['organisatieId' => 'org-123']],
			'ibabs-source-2'
		);

		$callLogEntity = ObjectServiceMockBuilder::objectEntity(
			$this,
			['statusCode' => 200, 'response' => ['statusCode' => 200, 'body' => '[]']],
			'call-log-1'
		);

		$this->callService
			->method('call')
			->willReturn($callLogEntity);

		$result = $this->service->testConnection($source);

		$this->assertTrue($result['success']);
		$this->assertStringContainsString('successful', $result['message']);

	}//end testTestConnectionSuccess()

	/**
	 * Test that testConnection returns failure on HTTP 401.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-test-connection-to-ibabs
	 */
	public function testTestConnectionInvalidKey(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['organisatieId' => 'org-123']],
			'ibabs-source-3'
		);

		$callLogEntity = ObjectServiceMockBuilder::objectEntity(
			$this,
			['statusCode' => 401],
			'call-log-2'
		);

		$this->callService
			->method('call')
			->willReturn($callLogEntity);

		$result = $this->service->testConnection($source);

		$this->assertFalse($result['success']);
		$this->assertStringContainsString('401', $result['message']);

	}//end testTestConnectionInvalidKey()

	/**
	 * Test that pushVoorstel fails without organisatieId.
	 *
	 * @return void
	 */
	public function testPushVoorstelFailsWithoutOrganisatieId(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => []],
			'ibabs-source-4'
		);

		$result = $this->service->pushProposal($source, ['onderwerp' => 'Test voorstel']);

		$this->assertFalse($result['success']);
		$this->assertNull($result['vergaderstukId']);

	}//end testPushVoorstelFailsWithoutOrganisatieId()

	/**
	 * Test that pushVoorstel returns failure when CallService returns status 0.
	 *
	 * @return void
	 */
	public function testPushVoorstelFailsWhenCallServiceFails(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['organisatieId' => 'test-123']],
			'ibabs-source-5'
		);

		// Return a call log with statusCode 0 (e.g. rate-limit early exit).
		$failedLog = ObjectServiceMockBuilder::objectEntity(
			$this,
			['statusCode' => 0],
			'call-log-fail'
		);

		$this->callService
			->method('call')
			->willReturn($failedLog);

		$result = $this->service->pushProposal($source, ['onderwerp' => 'Test voorstel']);

		$this->assertFalse($result['success']);
		$this->assertNull($result['vergaderstukId']);

	}//end testPushVoorstelFailsWhenCallServiceFails()

	/**
	 * Test that pushVoorstel succeeds on HTTP 201.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-push-voorstel-with-metadata
	 */
	public function testPushVoorstelSuccess(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['organisatieId' => 'org-123']],
			'ibabs-source-6'
		);

		$responseBody = json_encode(['id' => 'doc-456']);
		$callLogEntity = ObjectServiceMockBuilder::objectEntity(
			$this,
			['statusCode' => 201, 'response' => ['statusCode' => 201, 'body' => $responseBody]],
			'call-log-3'
		);

		$this->callService
			->method('call')
			->willReturn($callLogEntity);

		$result = $this->service->pushProposal(
			$source,
			['onderwerp' => 'Bestemmingsplan Centrum', 'geheimhouding' => false]
		);

		$this->assertTrue($result['success']);
		$this->assertSame('doc-456', $result['vergaderstukId']);

	}//end testPushVoorstelSuccess()

	/**
	 * Test that pushVoorstel propagates geheimhouding flag.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-mark-geheimhouding-documents-as-vertrouwelijk
	 */
	public function testPushVoorstelGeheimhouding(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['organisatieId' => 'org-123']],
			'ibabs-source-7'
		);

		$capturedConfig = null;
		$failedLog = ObjectServiceMockBuilder::objectEntity($this, ['statusCode' => 0], 'call-log-g');
		$this->callService
			->method('call')
			->willReturnCallback(
				function ($s, $e, $m, $config) use (&$capturedConfig, $failedLog) {
					$capturedConfig = $config;
					return $failedLog;
				}
			);

		$this->service->pushProposal(
			$source,
			['onderwerp' => 'Geheim voorstel', 'geheimhouding' => true]
		);

		$this->assertNotNull($capturedConfig);
		$this->assertTrue($capturedConfig['json']['vertrouwelijk']);

	}//end testPushVoorstelGeheimhouding()

	/**
	 * Test that createAgendapunt fails without organisatieId.
	 *
	 * @return void
	 */
	public function testCreateAgendapuntFailsWithoutOrganisatieId(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => []],
			'ibabs-source-8'
		);

		$result = $this->service->createAgendaItem($source, 'doc-123');

		$this->assertFalse($result['success']);
		$this->assertNull($result['agendapuntId']);
		$this->assertStringContainsString('Organisation ID', $result['message']);

	}//end testCreateAgendapuntFailsWithoutOrganisatieId()

	/**
	 * Test that createAgendapunt returns pending when no vergadering available.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-no-upcoming-vergadering-available
	 */
	public function testCreateAgendapuntNoVergaderingAvailable(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['organisatieId' => 'org-123']],
			'ibabs-source-9'
		);

		// First call (GET vergaderingen) returns empty list.
		$emptyListLog = ObjectServiceMockBuilder::objectEntity(
			$this,
			['statusCode' => 200, 'response' => ['statusCode' => 200, 'body' => json_encode(['items' => []])]],
			'call-log-4'
		);

		$this->callService
			->method('call')
			->willReturn($emptyListLog);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with('iBabs: no upcoming vergadering found for agendapunt');
		$service = new IBabsConnectorService($this->callService, $logger, $this->rootFolder, new ProposalDocuments($this->rootFolder, $this->conversions));

		$result = $service->createAgendaItem($source, 'doc-123');

		$this->assertFalse($result['success']);
		$this->assertStringContainsString('pending', $result['message']);
		$this->assertNull($result['agendapuntId'], 'no agendapunt is created without a vergadering');

	}//end testCreateAgendapuntNoVergaderingAvailable()

	/**
	 * Without a chosen vergadering, the upcoming ones are read and the next
	 * future one carries the agendapunt that links the vergaderstuk.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-auto-select-next-collegevergadering
	 */
	public function testAgendaItemGoesToTheNextUpcomingVergadering(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['organisatieId' => 'org-123']],
			'ibabs-source-auto'
		);

		$listLog = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'statusCode' => 200,
				'response' => [
					'statusCode' => 200,
					'body' => json_encode(
						[
							'items' => [
								['id' => 'verg-past', 'datum' => '2000-01-01'],
								['id' => 'verg-next', 'datum' => '2999-01-01'],
							],
						]
					),
				],
			],
			'call-log-list'
		);
		$createdLog = ObjectServiceMockBuilder::objectEntity(
			$this,
			['statusCode' => 201, 'response' => ['statusCode' => 201, 'body' => json_encode(['agendapuntId' => 'ap-7'])]],
			'call-log-created'
		);

		$calls = [];
		$this->callService
			->method('call')
			->willReturnCallback(
				static function (...$args) use (&$calls, $listLog, $createdLog) {
					$calls[] = $args;
					if (($args[2] ?? 'GET') === 'POST') {
						return $createdLog;
					}

					return $listLog;
				}
			);

		$result = $this->service->createAgendaItem($source, 'doc-123');

		$this->assertTrue($result['success']);
		$this->assertSame('ap-7', $result['agendapuntId']);
		$this->assertCount(2, $calls);
		$this->assertStringEndsWith('/org-123/vergaderingen', $calls[0][1]);
		$this->assertStringEndsWith('/org-123/vergaderingen/verg-next/agendapunten', $calls[1][1]);
		$this->assertSame(
			['vergaderingId' => 'verg-next', 'vergaderstukId' => 'doc-123'],
			$calls[1][3]['json']
		);

	}//end testAgendaItemGoesToTheNextUpcomingVergadering()

	/**
	 * A vergadering the behandelaar chose is used as given: no list read.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-use-behandelaar-selected-vergadering
	 */
	public function testAChosenVergaderingIsUsedWithoutReadingTheList(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['organisatieId' => 'org-123']],
			'ibabs-source-chosen'
		);
		$createdLog = ObjectServiceMockBuilder::objectEntity(
			$this,
			['statusCode' => 200, 'response' => ['statusCode' => 200, 'body' => json_encode(['id' => 'ap-9'])]],
			'call-log-chosen'
		);

		$this->callService
			->expects($this->once())
			->method('call')
			->with(
				$source,
				$this->stringEndsWith('/org-123/vergaderingen/verg-chosen/agendapunten'),
				'POST',
				['json' => ['vergaderingId' => 'verg-chosen', 'vergaderstukId' => 'doc-5']]
			)
			->willReturn($createdLog);

		$result = $this->service->createAgendaItem($source, 'doc-5', 'verg-chosen');

		$this->assertTrue($result['success']);
		$this->assertSame('ap-9', $result['agendapuntId']);

	}//end testAChosenVergaderingIsUsedWithoutReadingTheList()

	/**
	 * Test that pollBesluiten returns empty array without organisatieId.
	 *
	 * @return void
	 */
	public function testPollBesluitenNoOrganisatieId(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => []],
			'ibabs-source-10'
		);

		$result = $this->service->pollDecisions($source, [['caseId' => 'z-1', 'risMeetingId' => 'v-1']]);
		$this->assertSame([], $result);

	}//end testPollBesluitenNoOrganisatieId()

	/**
	 * Test that pollBesluiten returns empty array when no sync items passed.
	 *
	 * @return void
	 */
	public function testPollBesluitenEmptySyncItems(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['organisatieId' => 'org-123']],
			'ibabs-source-11'
		);

		$result = $this->service->pollDecisions($source, []);
		$this->assertSame([], $result);

	}//end testPollBesluitenEmptySyncItems()

	/**
	 * Test that pollBesluiten maps returned besluit status correctly.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-poll-finds-aangenomen-status
	 */
	public function testPollBesluitenMapsStatus(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['organisatieId' => 'org-123']],
			'ibabs-source-12'
		);

		$decisionBody = json_encode(['besluitStatus' => 'aangenomen', 'besluitDatum' => '2026-06-01']);
		$callLogEntity = ObjectServiceMockBuilder::objectEntity(
			$this,
			['statusCode' => 200, 'response' => ['statusCode' => 200, 'body' => $decisionBody]],
			'call-log-5'
		);

		$this->callService
			->method('call')
			->willReturn($callLogEntity);

		$syncItems = [['caseId' => 'zaak-001', 'risMeetingId' => 'verg-001']];
		$result = $this->service->pollDecisions($source, $syncItems);

		$this->assertNotEmpty($result);
		$this->assertSame('Besluit: aangenomen', $result[0]['zaakStatus']);
		$this->assertSame('zaak-001', $result[0]['caseId']);

	}//end testPollBesluitenMapsStatus()

	/**
	 * Test retrieveBesluitenlijst fails without organisatieId.
	 *
	 * @return void
	 */
	public function testRetrieveBesluitenlijstNoOrganisatieId(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => []],
			'ibabs-source-13'
		);

		$result = $this->service->retrieveBesluitenlijst($source, 'verg-1', '2026-06-01', 'admin');

		$this->assertFalse($result['success']);
		$this->assertNull($result['filePath']);

	}//end testRetrieveBesluitenlijstNoOrganisatieId()

	/**
	 * Test retrieveBesluitenlijst returns pending when besluitenlijst not yet published.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-retry-until-besluitenlijst-published
	 */
	public function testRetrieveBesluitenlijstNotYetPublished(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['organisatieId' => 'org-123']],
			'ibabs-source-14'
		);

		$callLogEntity = ObjectServiceMockBuilder::objectEntity(
			$this,
			['statusCode' => 404],
			'call-log-6'
		);

		$this->callService
			->method('call')
			->willReturn($callLogEntity);

		$result = $this->service->retrieveBesluitenlijst($source, 'verg-1', '2026-06-01', 'admin');

		$this->assertFalse($result['success']);
		$this->assertStringContainsString('not yet', $result['message']);

	}//end testRetrieveBesluitenlijstNotYetPublished()

	/**
	 * Test retrieveBesluitenlijst stores file in correct path on success.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-download-and-link-besluitenlijst
	 */
	public function testRetrieveBesluitenlijstStoresFile(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['organisatieId' => 'org-123']],
			'ibabs-source-15'
		);

		$pdfContent = '%PDF-1.4 test';
		$callLogEntity = ObjectServiceMockBuilder::objectEntity(
			$this,
			['statusCode' => 200, 'response' => ['statusCode' => 200, 'body' => $pdfContent]],
			'call-log-7'
		);

		$this->callService
			->method('call')
			->willReturn($callLogEntity);

		$mockFolder = $this->createMock(Folder::class);
		$mockUserFolder = $this->createMock(Folder::class);

		$mockUserFolder->method('nodeExists')->willReturn(false);
		$mockUserFolder->method('newFolder')->willReturn($mockFolder);
		$mockUserFolder->method('newFile')->willReturn($this->createMock(\OCP\Files\File::class));

		$this->rootFolder
			->method('getUserFolder')
			->willReturn($mockUserFolder);

		$result = $this->service->retrieveBesluitenlijst($source, 'verg-1', '2026-06-01', 'admin');

		$this->assertTrue($result['success']);
		$this->assertStringContainsString('/RIS-besluiten/2026/2026-06-01', $result['filePath']);

	}//end testRetrieveBesluitenlijstStoresFile()

	/**
	 * A besluitenlijst that is already stored is overwritten in place, not created again.
	 *
	 * @return void
	 */
	public function testRetrieveBesluitenlijstOverwritesAStoredFile(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['organisatieId' => 'org-123']],
			'ibabs-source-16'
		);

		$pdfContent = '%PDF-1.4 new';
		$callLogEntity = ObjectServiceMockBuilder::objectEntity(
			$this,
			['statusCode' => 200, 'response' => ['statusCode' => 200, 'body' => $pdfContent]],
			'call-log-8'
		);

		$this->callService
			->method('call')
			->willReturn($callLogEntity);

		$storedFile = $this->createMock(\OCP\Files\File::class);
		$storedFile->expects($this->once())->method('putContent')->with($pdfContent);

		$mockUserFolder = $this->createMock(Folder::class);
		$mockUserFolder->method('nodeExists')->willReturn(true);
		$mockUserFolder->method('get')->willReturn($storedFile);
		$mockUserFolder->expects($this->never())->method('newFile');

		$this->rootFolder
			->method('getUserFolder')
			->willReturn($mockUserFolder);

		$result = $this->service->retrieveBesluitenlijst($source, 'verg-1', '2026-06-01', 'admin');

		$this->assertTrue($result['success']);
		$this->assertSame('/RIS-besluiten/2026/2026-06-01/besluitenlijst.pdf', $result['filePath']);

	}//end testRetrieveBesluitenlijstOverwritesAStoredFile()

	/**
	 * A poll that finds no besluit yet keeps the sync record as it is and asks again next run.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#requirement-inbound-besluit-sync-req-ris-031
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-poll-finds-no-besluit-yet
	 */
	public function testPollDecisionsLeavesASyncedRecordWithoutBesluit(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['organisatieId' => 'org-123']],
			'ibabs-source-20'
		);
		$noDecision = ObjectServiceMockBuilder::objectEntity($this, ['statusCode' => 404], 'call-log-20');

		$this->callService
			->expects($this->exactly(2))
			->method('call')
			->with(
				$source,
				'/api/v1/organisations/org-123/vergaderingen/verg-020/besluiten',
				'GET'
			)
			->willReturn($noDecision);

		$record = ['caseId' => 'zaak-020', 'risMeetingId' => 'verg-020', 'status' => 'synced'];
		$syncItems = [$record];

		$this->assertSame([], $this->service->pollDecisions($source, $syncItems));
		$this->assertSame([$record], $syncItems);
		$this->assertSame([], $this->service->pollDecisions($source, $syncItems));

	}//end testPollDecisionsLeavesASyncedRecordWithoutBesluit()

	/**
	 * A 503 from the RIS during a poll is logged through CallService and the poll goes on next run.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#requirement-inbound-besluit-sync-req-ris-031
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-ris-api-unavailable-during-poll
	 */
	public function testPollDecisionsSurvivesAnUnavailableRis(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['organisatieId' => 'org-123']],
			'ibabs-source-21'
		);
		$unavailable = ObjectServiceMockBuilder::objectEntity(
			$this,
			['statusCode' => 503, 'response' => ['statusCode' => 503, 'body' => 'Service Unavailable']],
			'call-log-21'
		);
		$decided = ObjectServiceMockBuilder::objectEntity(
			$this,
			['statusCode' => 200, 'response' => ['statusCode' => 200, 'body' => json_encode(['besluitStatus' => 'aangenomen'])]],
			'call-log-22'
		);

		// CallService persists the CallLog of every call, the failed one included.
		$this->callService
			->expects($this->exactly(2))
			->method('call')
			->willReturnOnConsecutiveCalls($unavailable, $decided);

		$syncItems = [['caseId' => 'zaak-021', 'risMeetingId' => 'verg-021']];

		$this->assertSame([], $this->service->pollDecisions($source, $syncItems));
		$retried = $this->service->pollDecisions($source, $syncItems);
		$this->assertSame('Besluit: aangenomen', $retried[0]['zaakStatus']);

	}//end testPollDecisionsSurvivesAnUnavailableRis()

	/**
	 * A retrieved aangenomen besluit carries the Procest zaak status and the besluitdatum.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#requirement-inbound-besluit-sync-req-ris-031
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-retrieve-aangenomen-besluit
	 */
	public function testRetrievedAangenomenBesluitCarriesStatusAndBesluitdatum(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['organisatieId' => 'org-123']],
			'ibabs-source-30'
		);
		$decided = ObjectServiceMockBuilder::objectEntity(
			$this,
			['statusCode' => 200, 'response' => ['statusCode' => 200, 'body' => json_encode(['besluitStatus' => 'aangenomen', 'besluitDatum' => '2026-06-01'])]],
			'call-log-30'
		);
		$this->callService->method('call')->willReturn($decided);

		$result = $this->service->pollDecisions($source, [['caseId' => 'zaak-030', 'risMeetingId' => 'verg-030']]);

		$this->assertCount(1, $result);
		$this->assertSame('zaak-030', $result[0]['caseId']);
		$this->assertSame('Besluit: aangenomen', $result[0]['zaakStatus']);
		$this->assertSame('2026-06-01', $result[0]['besluitdatum']);

	}//end testRetrievedAangenomenBesluitCarriesStatusAndBesluitdatum()

	/**
	 * A verworpen and an aangehouden besluit each map to their own Procest zaak status.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#requirement-inbound-besluit-sync-req-ris-031
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-retrieve-aangehouden-besluit
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-retrieve-verworpen-besluit
	 */
	public function testRetrievedVerworpenAndAangehoudenBesluitMapToTheirOwnStatus(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['organisatieId' => 'org-123']],
			'ibabs-source-31'
		);
		$verworpen = ObjectServiceMockBuilder::objectEntity(
			$this,
			['statusCode' => 200, 'response' => ['statusCode' => 200, 'body' => json_encode(['besluitStatus' => 'verworpen'])]],
			'call-log-31'
		);
		$aangehouden = ObjectServiceMockBuilder::objectEntity(
			$this,
			['statusCode' => 200, 'response' => ['statusCode' => 200, 'body' => json_encode(['status' => 'aangehouden'])]],
			'call-log-32'
		);
		$this->callService->method('call')->willReturnOnConsecutiveCalls($verworpen, $aangehouden);

		$result = $this->service->pollDecisions(
			$source,
			[
				['caseId' => 'zaak-031', 'risMeetingId' => 'verg-031'],
				['caseId' => 'zaak-032', 'risMeetingId' => 'verg-032'],
			]
		);

		$this->assertSame('Besluit: verworpen', $result[0]['zaakStatus']);
		$this->assertSame('Besluit: aangehouden', $result[1]['zaakStatus']);

	}//end testRetrievedVerworpenAndAangehoudenBesluitMapToTheirOwnStatus()

	/**
	 * A 413 on the proposal upload says the document is too large and gives no vergaderstuk id.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#requirement-collegevoorstel-push-to-ibabs-req-ris-002
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-handle-payload-too-large-on-upload
	 */
	public function testPushProposalPayloadTooLargeAsksForCompression(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['organisatieId' => 'org-123']],
			'ibabs-source-33'
		);
		$tooLarge = ObjectServiceMockBuilder::objectEntity($this, ['statusCode' => 413], 'call-log-33');
		$this->callService->method('call')->willReturn($tooLarge);

		$result = $this->service->pushProposal($source, ['onderwerp' => 'Groot voorstel']);

		$this->assertFalse($result['success']);
		$this->assertNull($result['vergaderstukId']);
		$this->assertStringContainsString('compressing', $result['message']);

	}//end testPushProposalPayloadTooLargeAsksForCompression()

	/**
	 * A 401 on the proposal upload names the key as invalid and gives no vergaderstuk id.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-handle-expired-or-revoked-api-key
	 */
	public function testPushProposalWithAnExpiredKeyAnswersInvalidKey(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['organisatieId' => 'org-123']],
			'ibabs-source-34'
		);
		$unauthorised = ObjectServiceMockBuilder::objectEntity($this, ['statusCode' => 401], 'call-log-34');
		$this->callService->method('call')->willReturn($unauthorised);

		$result = $this->service->pushProposal($source, ['onderwerp' => 'Voorstel met verlopen sleutel']);

		$this->assertFalse($result['success']);
		$this->assertNull($result['vergaderstukId']);
		$this->assertSame('Invalid API key', $result['message']);

	}//end testPushProposalWithAnExpiredKeyAnswersInvalidKey()

	/**
	 * A zaak with 3 bijlagen: the vergaderstuk is created once and each bijlage
	 * is uploaded to that same vergaderstuk, as a bijlage, with its own bytes.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-upload-bijlagen-linked-to-vergaderstuk
	 */
	public function testPushUploadsEachBijlageToTheSameVergaderstuk(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['organisatieId' => 'org-123']],
			'ibabs-source-40'
		);
		$created = ObjectServiceMockBuilder::objectEntity(
			$this,
			['statusCode' => 201, 'response' => ['statusCode' => 201, 'body' => json_encode(['id' => 'doc-456'])]],
			'call-log-40'
		);
		$uploaded = ObjectServiceMockBuilder::objectEntity($this, ['statusCode' => 201], 'call-log-41');

		$calls = [];
		$this->callService->method('call')->willReturnCallback(
			function ($source, $endpoint, $method, $config) use (&$calls, $created, $uploaded) {
				$calls[] = ['endpoint' => $endpoint, 'method' => $method, 'config' => $config];
				return count($calls) === 1 ? $created : $uploaded;
			}
		);

		$result = $this->service->pushProposal(
			$source,
			[
				'onderwerp' => 'Bestemmingsplan Centrum',
				'bijlagen' => [
					['name' => 'advies.pdf', 'content' => 'advies-bytes'],
					['name' => 'tekening.pdf', 'content' => 'tekening-bytes'],
					['name' => 'financieel-overzicht.pdf', 'content' => 'financieel-bytes'],
				],
			]
		);

		$this->assertTrue($result['success']);
		$this->assertSame('doc-456', $result['vergaderstukId']);
		$this->assertSame(['advies.pdf', 'tekening.pdf', 'financieel-overzicht.pdf'], $result['uploaded']);
		$this->assertCount(4, $calls);
		$this->assertSame('/api/v1/organisations/org-123/documents', $calls[0]['endpoint']);
		foreach (array_slice($calls, 1) as $index => $call) {
			$this->assertSame('/api/v1/organisations/org-123/documents/doc-456/attachments', $call['endpoint']);
			$this->assertSame('POST', $call['method']);
			$parts = $call['config']['multipart'];
			$this->assertSame(['name' => 'type', 'contents' => 'bijlage'], $parts[1]);
			$this->assertSame($result['uploaded'][$index], $parts[0]['filename']);
		}

		$this->assertSame('tekening-bytes', $calls[2]['config']['multipart'][0]['contents']);

	}//end testPushUploadsEachBijlageToTheSameVergaderstuk()

	/**
	 * A failed bijlage upload stops the push, names the file and keeps the vergaderstuk id.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-upload-bijlagen-linked-to-vergaderstuk
	 */
	public function testAFailedBijlageUploadNamesTheFileAndStops(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['organisatieId' => 'org-123']],
			'ibabs-source-42'
		);
		$created = ObjectServiceMockBuilder::objectEntity(
			$this,
			['statusCode' => 201, 'response' => ['statusCode' => 201, 'body' => json_encode(['id' => 'doc-9'])]],
			'call-log-42'
		);
		$uploaded = ObjectServiceMockBuilder::objectEntity($this, ['statusCode' => 201], 'call-log-43');
		$tooLarge = ObjectServiceMockBuilder::objectEntity($this, ['statusCode' => 413], 'call-log-44');
		$this->callService->expects($this->exactly(3))->method('call')->willReturnOnConsecutiveCalls($created, $uploaded, $tooLarge);

		$result = $this->service->pushProposal(
			$source,
			[
				'onderwerp' => 'Voorstel',
				'bijlagen' => [
					['name' => 'a.pdf', 'content' => 'a'],
					['name' => 'b.pdf', 'content' => 'b'],
					['name' => 'c.pdf', 'content' => 'c'],
				],
			]
		);

		$this->assertFalse($result['success']);
		$this->assertSame('doc-9', $result['vergaderstukId']);
		$this->assertSame(['a.pdf'], $result['uploaded']);
		$this->assertStringStartsWith('b.pdf: ', $result['message']);

	}//end testAFailedBijlageUploadNamesTheFileAndStops()

	/**
	 * A DOCX voorstel is converted to PDF before the upload: iBabs receives the
	 * PDF bytes under a .pdf name, typed as the voorstel, and the converted copy is removed.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-convert-docx-to-pdf-before-push
	 */
	public function testADocxVoorstelIsUploadedAsPdf(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['organisatieId' => 'org-123']],
			'ibabs-source-45'
		);
		$docx = $this->createMock(File::class);
		$docx->method('getPath')->willReturn('/admin/files/zaak/voorstel.docx');
		$docx->method('getName')->willReturn('voorstel.docx');
		$docx->method('getMimeType')->willReturn(ProposalDocuments::DOCX_MIME);
		$docx->expects($this->never())->method('getContent');
		$pdf = $this->createMock(File::class);
		$pdf->method('getContent')->willReturn('%PDF-voorstel');
		$pdf->expects($this->once())->method('delete');

		$this->rootFolder->method('getFirstNodeById')->with(77)->willReturn($docx);
		$this->conversions->method('hasProviders')->willReturn(true);
		$this->conversions->expects($this->once())->method('convert')
			->with($docx, 'application/pdf')->willReturn('/admin/files/zaak/voorstel.pdf');
		$this->rootFolder->method('get')->with('/admin/files/zaak/voorstel.pdf')->willReturn($pdf);

		$created = ObjectServiceMockBuilder::objectEntity(
			$this,
			['statusCode' => 201, 'response' => ['statusCode' => 201, 'body' => json_encode(['id' => 'doc-7'])]],
			'call-log-45'
		);
		$uploaded = ObjectServiceMockBuilder::objectEntity($this, ['statusCode' => 201], 'call-log-46');
		$calls = [];
		$this->callService->method('call')->willReturnCallback(
			function ($source, $endpoint, $method, $config) use (&$calls, $created, $uploaded) {
				$calls[] = $config;
				return count($calls) === 1 ? $created : $uploaded;
			}
		);

		$result = $this->service->pushProposal($source, ['onderwerp' => 'Voorstel', 'document' => ['fileId' => 77]]);

		$this->assertTrue($result['success']);
		$this->assertSame(['voorstel.pdf'], $result['uploaded']);
		$this->assertSame(
			[
				['name' => 'file', 'contents' => '%PDF-voorstel', 'filename' => 'voorstel.pdf'],
				['name' => 'type', 'contents' => 'voorstel'],
			],
			$calls[1]['multipart']
		);

	}//end testADocxVoorstelIsUploadedAsPdf()

	/**
	 * A DOCX voorstel that cannot be converted fails the push before iBabs is called.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-convert-docx-to-pdf-before-push
	 */
	public function testAnUnconvertibleDocxVoorstelSendsNothing(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['organisatieId' => 'org-123']],
			'ibabs-source-47'
		);
		$docx = $this->createMock(File::class);
		$docx->method('getPath')->willReturn('/admin/files/zaak/voorstel.docx');
		$docx->method('getName')->willReturn('voorstel.docx');
		$docx->method('getMimeType')->willReturn(ProposalDocuments::DOCX_MIME);
		$this->rootFolder->method('getFirstNodeById')->willReturn($docx);
		$this->conversions->method('hasProviders')->willReturn(false);
		$this->callService->expects($this->never())->method('call');

		$result = $this->service->pushProposal($source, ['onderwerp' => 'Voorstel', 'document' => ['fileId' => 5]]);

		$this->assertFalse($result['success']);
		$this->assertNull($result['vergaderstukId']);
		$this->assertSame([], $result['uploaded']);
		$this->assertStringContainsString('No document converter', $result['message']);

	}//end testAnUnconvertibleDocxVoorstelSendsNothing()

	/**
	 * When iBabs creates the vergaderstuk but names no id, nothing is uploaded and the push says why.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-upload-bijlagen-linked-to-vergaderstuk
	 */
	public function testBijlagenWithoutAVergaderstukIdAreNotUploaded(): void {
		$source = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['organisatieId' => 'org-123']],
			'ibabs-source-48'
		);
		$created = ObjectServiceMockBuilder::objectEntity(
			$this,
			['statusCode' => 201, 'response' => ['statusCode' => 201, 'body' => json_encode(['other' => 1])]],
			'call-log-48'
		);
		$this->callService->expects($this->once())->method('call')->willReturn($created);

		$result = $this->service->pushProposal(
			$source,
			['onderwerp' => 'Voorstel', 'bijlagen' => [['name' => 'a.pdf', 'content' => 'a']]]
		);

		$this->assertFalse($result['success']);
		$this->assertNull($result['vergaderstukId']);
		$this->assertSame([], $result['uploaded']);
		$this->assertSame('iBabs named no vergaderstuk to upload the documents to', $result['message']);

	}//end testBijlagenWithoutAVergaderstukIdAreNotUploaded()

}//end class

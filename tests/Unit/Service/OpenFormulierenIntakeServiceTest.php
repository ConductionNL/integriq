<?php

/**
 * Unit tests for OpenFormulierenIntakeService.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/open-formulieren-intake/tasks.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use OCA\Integriq\Exception\OpenFormulierenException;
use OCA\Integriq\Service\OpenFormulieren\FormFieldMapper;
use OCA\Integriq\Service\OpenFormulierenIntakeService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Exception\HandoffException;
use OCA\OpenRegister\Service\File\FileTransfer;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\Handoff\HandoffService;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCA\Integriq\Service\Dso\DsoIdentity;
use OCP\Files\File;
use OCP\IUser;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Tests for submission ingest (mapping + attachments) and the authenticated
 * handoff trigger, including per-submission failure isolation.
 *
 * @spec openspec/changes/open-formulieren-intake/specs/open-formulieren-intake/spec.md
 */
class OpenFormulierenIntakeServiceTest extends TestCase {

	/**
	 * In-memory `openformulieren_submission`/`openformulieren_form_mapping`
	 * store keyed by uuid, simulating OR persistence across a test's
	 * sequential saveObject()/find() calls.
	 *
	 * @var array<string, ObjectEntity>
	 */
	private array $submissionStore = [];

	/** @var array<int, ObjectEntity> */
	private array $mappingFixtures = [];

	private int $uuidCounter = 0;

	private HandoffService $handoffService;

	private FileService $fileService;

	private function buildEntity(array $data, string $uuid): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject($data);

		return $entity;
	}//end buildEntity()

	/**
	 * @return ORObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private function buildObjectService() {
		$mock = $this->getMockBuilder(ORObjectService::class)
			->disableOriginalConstructor()
			->getMock();

		$mock->method('saveObject')->willReturnCallback(
			function ($object, ObjectSaveOptions $options = new ObjectSaveOptions()) {
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				if ($schema !== OpenFormulierenIntakeService::SCHEMA_SUBMISSION) {
					return $this->buildEntity((array)$object, ($uuid ?? 'other-' . (++$this->uuidCounter)));
				}

				$resolvedUuid = ($uuid ?? 'submission-' . (++$this->uuidCounter));
				$entity = $this->buildEntity((array)$object, $resolvedUuid);
				$this->submissionStore[$resolvedUuid] = $entity;

				return $entity;
			}
		);

		$mock->method('find')->willReturnCallback(
			function ($id, ?ObjectFindOptions $options = null) {
				$register = $options?->register;
				$schema = $options?->schema;
				if ($schema === OpenFormulierenIntakeService::SCHEMA_SUBMISSION) {
					return ($this->submissionStore[(string)$id] ?? null);
				}

				// Handoff-target lookups (post-success attachment copy): any
				// non-submission find() returns a synthetic target entity.
				return $this->buildEntity(['title' => 'Case'], (string)$id);
			}
		);

		$mock->method('findAll')->willReturnCallback(
			function (array $config = []) {
				$schema = ($config['filters']['schema'] ?? null);
				if ($schema === OpenFormulierenIntakeService::SCHEMA_MAPPING) {
					return ['results' => $this->mappingFixtures, 'total' => count($this->mappingFixtures)];
				}

				if ($schema === OpenFormulierenIntakeService::SCHEMA_SUBMISSION) {
					$wanted = ($config['filters']['submissionUuid'] ?? null);
					$hits = array_values(
						array_filter(
							$this->submissionStore,
							static fn (ObjectEntity $e): bool => ($e->getObject()['submissionUuid'] ?? null) === $wanted
						)
					);

					return ['results' => $hits, 'total' => count($hits)];
				}

				return ['results' => [], 'total' => 0];
			}
		);

		return $mock;
	}//end buildObjectService()

	private function buildService(?Client $httpClient = null): OpenFormulierenIntakeService {
		$objectService = $this->buildObjectService();

		$this->handoffService = $this->getMockBuilder(HandoffService::class)
			->disableOriginalConstructor()
			->getMock();

		$this->fileService = $this->getMockBuilder(FileService::class)
			->disableOriginalConstructor()
			->getMock();

		$client = ($httpClient ?? new Client(['handler' => HandlerStack::create(new MockHandler([]))]));

		return new OpenFormulierenIntakeService(
			objectService: $objectService,
			handoffService: $this->handoffService,
			fileService: $this->fileService,
			fieldMapper: new FormFieldMapper(),
			httpClient: $client,
			logger: $this->createMock(LoggerInterface::class)
		);

	}//end buildService()

	private function addMappingFixture(string $formSlug, array $fieldMapping, bool $enabled = true): void {
		$this->mappingFixtures[] = $this->buildEntity(
			['formSlug' => $formSlug, 'fieldMapping' => $fieldMapping, 'isEnabled' => $enabled],
			'mapping-' . $formSlug
		);

	}//end addMappingFixture()

	/**
	 * @spec openspec/changes/open-formulieren-intake/specs/open-formulieren-intake/spec.md#scenario-successful-ingest-reaches-mapped
	 */
	public function testIngestReachesMappedForValidSubmission(): void {
		$this->addMappingFixture(
			'vergunning-aanvraag',
			[
				'title' => ['type' => 'from', 'value' => 'aanvraagType'],
				'summary' => ['type' => 'const', 'value' => 'Zie bijlage'],
				'channel' => ['type' => 'const', 'value' => 'web'],
			]
		);
		$service = $this->buildService();

		$submission = $service->ingest(
			formSlug: 'vergunning-aanvraag',
			formUuid: null,
			submissionMeta: ['uuid' => 'of-sub-1'],
			values: ['aanvraagType' => 'kapvergunning']
		);

		$this->assertSame('mapped', $submission->getObject()['status']);
		$this->assertSame('kapvergunning', $submission->getObject()['mappedTitle']);

	}//end testIngestReachesMappedForValidSubmission()

	/**
	 * @spec openspec/changes/open-formulieren-intake/specs/open-formulieren-intake/spec.md#scenario-unknown-form-slug-fails-closed
	 */
	public function testIngestFailsClosedForUnknownFormSlug(): void {
		$service = $this->buildService();

		$submission = $service->ingest(
			formSlug: 'no-such-form',
			formUuid: null,
			submissionMeta: [],
			values: []
		);

		$this->assertSame('failed', $submission->getObject()['status']);
		$this->assertStringContainsString('no-such-form', (string)$submission->getObject()['errorDetail']);

	}//end testIngestFailsClosedForUnknownFormSlug()

	/**
	 * Per-submission isolation: a mandatory-field resolution failure on one
	 * submission MUST NOT affect a second, valid submission processed after it.
	 *
	 * @spec openspec/changes/open-formulieren-intake/specs/open-formulieren-intake/spec.md#scenario-mandatory-field-resolution-failure-isolates-to-one-submission
	 */
	public function testMandatoryFieldResolutionFailureIsolatesToOneSubmission(): void {
		$this->addMappingFixture(
			'vergunning-aanvraag',
			[
				'title' => ['type' => 'from', 'value' => 'aanvraagType'],
				'summary' => ['type' => 'const', 'value' => 'Zie bijlage'],
				'channel' => ['type' => 'const', 'value' => 'web'],
			]
		);
		$service = $this->buildService();

		$first = $service->ingest(
			formSlug: 'vergunning-aanvraag',
			formUuid: null,
			submissionMeta: ['uuid' => 'of-sub-1'],
			values: []
			// no aanvraagType key => mandatory field unresolvable.
		);

		$second = $service->ingest(
			formSlug: 'vergunning-aanvraag',
			formUuid: null,
			submissionMeta: ['uuid' => 'of-sub-2'],
			values: ['aanvraagType' => 'sloopvergunning']
		);

		$this->assertSame('failed', $first->getObject()['status']);
		$this->assertSame('mapped', $second->getObject()['status']);
		$this->assertNotSame($first->getUuid(), $second->getUuid());

	}//end testMandatoryFieldResolutionFailureIsolatesToOneSubmission()

	/**
	 * @spec openspec/changes/open-formulieren-intake/specs/open-formulieren-intake/spec.md#scenario-attachment-fetch-failure-does-not-fail-the-submission
	 */
	public function testAttachmentFetchFailureDoesNotFailSubmission(): void {
		$this->addMappingFixture(
			'vergunning-aanvraag',
			[
				'title' => ['type' => 'const', 'value' => 'x'],
				'summary' => ['type' => 'const', 'value' => 'y'],
				'channel' => ['type' => 'const', 'value' => 'web'],
			]
		);

		$mock = new MockHandler([new Response(500, [], 'boom')]);
		$httpClient = new Client(['handler' => HandlerStack::create($mock)]);
		$service = $this->buildService(httpClient: $httpClient);

		$submission = $service->ingest(
			formSlug: 'vergunning-aanvraag',
			formUuid: null,
			submissionMeta: [],
			values: [],
			attachmentRefs: [['key' => 'bijlage', 'url' => 'https://example.test/f.pdf', 'filename' => 'f.pdf']]
		);

		$this->assertSame('mapped', $submission->getObject()['status']);
		$attachments = $submission->getObject()['attachments'];
		$this->assertCount(1, $attachments);
		$this->assertSame('failed', $attachments[0]['status']);

	}//end testAttachmentFetchFailureDoesNotFailSubmission()

	/**
	 * @spec openspec/changes/open-formulieren-intake/specs/open-formulieren-intake/spec.md#requirement-best-effort-attachment-handling-req-005
	 */
	public function testSuccessfullyFetchedAttachmentIsStoredAndRecorded(): void {
		$this->addMappingFixture(
			'vergunning-aanvraag',
			[
				'title' => ['type' => 'const', 'value' => 'x'],
				'summary' => ['type' => 'const', 'value' => 'y'],
				'channel' => ['type' => 'const', 'value' => 'web'],
			]
		);

		$mock = new MockHandler([new Response(200, [], 'file-bytes')]);
		$httpClient = new Client(['handler' => HandlerStack::create($mock)]);
		$service = $this->buildService(httpClient: $httpClient);

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(42);
		$this->fileService->method('addFile')->willReturn($file);

		$submission = $service->ingest(
			formSlug: 'vergunning-aanvraag',
			formUuid: null,
			submissionMeta: [],
			values: [],
			attachmentRefs: [['key' => 'bijlage', 'url' => 'https://example.test/f.pdf', 'filename' => 'f.pdf']]
		);

		$attachments = $submission->getObject()['attachments'];
		$this->assertSame('fetched', $attachments[0]['status']);
		$this->assertSame(42, $attachments[0]['fileId']);

	}//end testSuccessfullyFetchedAttachmentIsStoredAndRecorded()

	/**
	 * @spec openspec/changes/open-formulieren-intake/specs/open-formulieren-intake/spec.md#scenario-authenticated-handoff-succeeds
	 */
	public function testHandoffSucceedsAndUpdatesSubmission(): void {
		$this->addMappingFixture(
			'vergunning-aanvraag',
			[
				'title' => ['type' => 'const', 'value' => 'x'],
				'summary' => ['type' => 'const', 'value' => 'y'],
				'channel' => ['type' => 'const', 'value' => 'web'],
			]
		);
		$service = $this->buildService();
		$submission = $service->ingest(formSlug: 'vergunning-aanvraag', formUuid: null, submissionMeta: [], values: []);
		$this->assertSame('mapped', $submission->getObject()['status']);

		// HandoffService itself is mocked here (this test verifies
		// OpenFormulierenIntakeService's own orchestration, not OpenRegister's
		// engine) — in production, the real engine's own onSuccess.set is what
		// flips status=handed_off; that behaviour is covered by OpenRegister's
		// own HandoffServiceTest, not duplicated here.
		$this->handoffService->method('execute')->willReturn(
			[
				'status' => 'executed',
				'target' => ['register' => 'procest', 'schema' => 'case', 'uuid' => 'case-uuid-1'],
				'correlationId' => 'corr-1',
			]
		);

		$result = $service->handoff(submissionUuid: $submission->getUuid());

		$this->assertSame('executed', $result['status']);
		$this->assertSame('case-uuid-1', $result['target']['uuid']);

		$stored = $this->submissionStore[$submission->getUuid()]->getObject();
		$this->assertSame('corr-1', $stored['correlationId']);
		$this->assertSame('case-uuid-1', $stored['targetCase']['uuid']);

	}//end testHandoffSucceedsAndUpdatesSubmission()

	/**
	 * A handed-off submission copies each fetched attachment onto the case
	 * through copyAttachedFile(), and records the copy.
	 *
	 * @spec openspec/changes/open-formulieren-intake/specs/open-formulieren-intake/spec.md#scenario-authenticated-handoff-succeeds
	 */
	public function testHandoffCopiesFetchedAttachmentsOntoTheCase(): void {
		$this->addMappingFixture(
			'vergunning-aanvraag',
			[
				'title' => ['type' => 'const', 'value' => 'x'],
				'summary' => ['type' => 'const', 'value' => 'y'],
				'channel' => ['type' => 'const', 'value' => 'web'],
			]
		);
		$httpClient = new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], 'file-bytes')]))]);
		$service = $this->buildService(httpClient: $httpClient);

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(42);
		$this->fileService->method('addFile')->willReturn($file);

		$submission = $service->ingest(
			formSlug: 'vergunning-aanvraag',
			formUuid: null,
			submissionMeta: [],
			values: [],
			attachmentRefs: [['key' => 'bijlage', 'url' => 'https://example.test/f.pdf', 'filename' => 'f.pdf']]
		);

		$this->handoffService->method('execute')->willReturn(
			[
				'status' => 'executed',
				'target' => ['register' => 'procest', 'schema' => 'case', 'uuid' => 'case-uuid-1'],
				'correlationId' => 'corr-1',
			]
		);
		$this->fileService->expects($this->once())
			->method('copyAttachedFile')
			->with(
				$this->callback(
					fn (FileTransfer $transfer): bool => $transfer->fileId === 42
						&& $transfer->source->getUuid() === $submission->getUuid()
						&& $transfer->target->getUuid() === 'case-uuid-1'
				)
			)
			->willReturn($file);

		$service->handoff(submissionUuid: $submission->getUuid());

		$attachments = $this->submissionStore[$submission->getUuid()]->getObject()['attachments'];
		$this->assertTrue($attachments[0]['copiedToCase']);

	}//end testHandoffCopiesFetchedAttachmentsOntoTheCase()

	/**
	 * @spec openspec/changes/open-formulieren-intake/specs/open-formulieren-intake/spec.md#requirement-declared-ns-case-handoff-executed-by-a-real-authenticated-actor-req-004
	 */
	public function testHandoffRejectsWhenSubmissionNotYetMapped(): void {
		$service = $this->buildService();

		// Directly seed a "received"-status submission (skip ingest()).
		$this->submissionStore['sub-received'] = $this->buildEntity(['status' => 'received'], 'sub-received');

		$this->expectException(OpenFormulierenException::class);

		$service->handoff(submissionUuid: 'sub-received');

	}//end testHandoffRejectsWhenSubmissionNotYetMapped()

	/**
	 * @spec openspec/changes/open-formulieren-intake/specs/open-formulieren-intake/spec.md#scenario-handoff-failure-isolates-to-the-triggering-submission
	 */
	public function testHandoffFailureMarksSubmissionFailedAndRethrows(): void {
		$this->addMappingFixture(
			'vergunning-aanvraag',
			[
				'title' => ['type' => 'const', 'value' => 'x'],
				'summary' => ['type' => 'const', 'value' => 'y'],
				'channel' => ['type' => 'const', 'value' => 'web'],
			]
		);
		$service = $this->buildService();
		$submission = $service->ingest(formSlug: 'vergunning-aanvraag', formUuid: null, submissionMeta: [], values: []);

		$this->handoffService->method('execute')->willThrowException(
			new HandoffException(errorCode: HandoffException::PROVIDER_UNAVAILABLE, message: 'no provider')
		);

		$this->expectException(HandoffException::class);

		try {
			$service->handoff(submissionUuid: $submission->getUuid());
		} finally {
			$this->assertSame('failed', $this->submissionStore[$submission->getUuid()]->getObject()['status']);
		}

	}//end testHandoffFailureMarksSubmissionFailedAndRethrows()
	/**
	 * Builds a mapping fixture every test below can ingest against.
	 *
	 * @return void
	 */
	private function addConstMapping(): void {
		$this->addMappingFixture(
			'vergunning-aanvraag',
			[
				'title' => ['type' => 'const', 'value' => 'x'],
				'summary' => ['type' => 'const', 'value' => 'y'],
				'channel' => ['type' => 'const', 'value' => 'web'],
			]
		);

	}//end addConstMapping()

	/**
	 * A repeated delivery of an already-finished submission is answered with
	 * the stored record: no new record, no re-mapping.
	 *
	 * @return void
	 */
	public function testRedeliveryOfAFinishedSubmissionReturnsTheStoredRecord(): void {
		$this->addConstMapping();
		$service = $this->buildService();
		$stored = $this->buildEntity(['submissionUuid' => 'of-dup', 'status' => 'handed_off', 'mappedTitle' => 'old'], 'sub-dup');
		$this->submissionStore['sub-dup'] = $stored;

		$result = $service->ingest(
			formSlug: 'vergunning-aanvraag',
			formUuid: null,
			submissionMeta: ['uuid' => 'of-dup'],
			values: []
		);

		$this->assertSame($stored, $result);
		$this->assertCount(1, $this->submissionStore);
		$this->assertSame('old', $this->submissionStore['sub-dup']->getObject()['mappedTitle']);

	}//end testRedeliveryOfAFinishedSubmissionReturnsTheStoredRecord()

	/**
	 * A repeated delivery of a submission still `received` finishes that same
	 * record instead of creating a second one.
	 *
	 * @return void
	 */
	public function testRedeliveryOfAReceivedSubmissionFinishesTheSameRecord(): void {
		$this->addConstMapping();
		$service = $this->buildService();
		$this->submissionStore['sub-r'] = $this->buildEntity(['submissionUuid' => 'of-r', 'status' => 'received'], 'sub-r');

		$result = $service->ingest(
			formSlug: 'vergunning-aanvraag',
			formUuid: 'form-uuid-1',
			submissionMeta: ['uuid' => 'of-r'],
			values: []
		);

		$this->assertSame('sub-r', $result->getUuid());
		$this->assertSame('mapped', $result->getObject()['status']);
		$this->assertSame('x', $result->getObject()['mappedTitle']);
		$this->assertCount(1, $this->submissionStore);

	}//end testRedeliveryOfAReceivedSubmissionFinishesTheSameRecord()

	/**
	 * The connection and account an intake runs as are recorded as
	 * `receivedVia` on the new record.
	 *
	 * @return void
	 */
	public function testIngestRecordsTheConnectionItWasReceivedVia(): void {
		$this->addConstMapping();
		$service = $this->buildService();
		$account = $this->createMock(IUser::class);
		$account->method('getUID')->willReturn('of-intake');

		$result = $service->ingest(
			formSlug: 'vergunning-aanvraag',
			formUuid: 'form-uuid-1',
			submissionMeta: ['uuid' => 'of-new', 'submittedAt' => '2026-12-01T10:00:00+00:00'],
			values: [],
			identity: new DsoIdentity(account: $account, consumerUuid: 'consumer-7')
		);

		$data = $result->getObject();
		$this->assertSame(['consumer' => 'consumer-7', 'account' => 'of-intake'], $data['receivedVia']);
		$this->assertSame('form-uuid-1', $data['formUuid']);
		$this->assertSame('2026-12-01T10:00:00+00:00', $data['submittedAt']);

	}//end testIngestRecordsTheConnectionItWasReceivedVia()

	/**
	 * An attachment ref without a url is recorded failed with `missing url`,
	 * named after its key, or `attachment` when it has none; nothing is
	 * fetched.
	 *
	 * @return void
	 */
	public function testAttachmentWithoutUrlIsRecordedFailedWithoutFetching(): void {
		$this->addConstMapping();
		$service = $this->buildService();
		$this->fileService->expects($this->never())->method('addFile');

		$submission = $service->ingest(
			formSlug: 'vergunning-aanvraag',
			formUuid: null,
			submissionMeta: [],
			values: [],
			attachmentRefs: [['key' => 'bijlage'], []]
		);

		$this->assertSame(
			[
				['key' => 'bijlage', 'filename' => 'bijlage', 'status' => 'failed', 'error' => 'missing url'],
				['key' => '', 'filename' => 'attachment', 'status' => 'failed', 'error' => 'missing url'],
			],
			$submission->getObject()['attachments']
		);
		$this->assertSame('mapped', $submission->getObject()['status']);

	}//end testAttachmentWithoutUrlIsRecordedFailedWithoutFetching()

	/**
	 * getSubmission() returns the stored data plus its id.
	 *
	 * @return void
	 */
	public function testGetSubmissionReturnsDataWithId(): void {
		$service = $this->buildService();
		$this->submissionStore['sub-1'] = $this->buildEntity(['status' => 'mapped'], 'sub-1');

		$this->assertSame(['status' => 'mapped', 'id' => 'sub-1'], $service->getSubmission(submissionUuid: 'sub-1'));

	}//end testGetSubmissionReturnsDataWithId()

	/**
	 * getSubmission() refuses an unknown uuid.
	 *
	 * @return void
	 */
	public function testGetSubmissionThrowsForUnknownUuid(): void {
		$service = $this->buildService();

		$this->expectException(OpenFormulierenException::class);
		$this->expectExceptionMessage('No submission found for uuid "nope".');

		$service->getSubmission(submissionUuid: 'nope');

	}//end testGetSubmissionThrowsForUnknownUuid()

	/**
	 * handoff() refuses an unknown uuid before calling the engine.
	 *
	 * @return void
	 */
	public function testHandoffThrowsForUnknownUuid(): void {
		$service = $this->buildService();
		$this->handoffService->expects($this->never())->method('execute');

		$this->expectException(OpenFormulierenException::class);
		$this->expectExceptionMessage('No submission found for uuid "nope".');

		$service->handoff(submissionUuid: 'nope');

	}//end testHandoffThrowsForUnknownUuid()

	/**
	 * After a successful handoff, only fetched attachments with a fileId are
	 * copied; a failing copy is recorded on that attachment and does not
	 * stop the handoff.
	 *
	 * @return void
	 */
	public function testHandoffRecordsAFailedAttachmentCopyAndSkipsUnfetched(): void {
		$service = $this->buildService();
		$this->submissionStore['sub-m'] = $this->buildEntity(
			[
				'status' => 'mapped',
				'attachments' => [
					['key' => 'a', 'status' => 'failed', 'error' => 'missing url'],
					['key' => 'b', 'status' => 'fetched'],
					['key' => 'c', 'status' => 'fetched', 'fileId' => 7],
				],
			],
			'sub-m'
		);
		$this->handoffService->method('execute')->willReturn(
			[
				'status' => 'executed',
				'target' => ['register' => 'procest', 'schema' => 'case', 'uuid' => 'case-9'],
				'correlationId' => 'corr-9',
			]
		);
		$this->fileService->expects($this->once())->method('copyAttachedFile')
			->with($this->callback(fn (FileTransfer $t): bool => $t->fileId === 7 && $t->target->getUuid() === 'case-9'))
			->willThrowException(new \RuntimeException('quota exceeded'));

		$result = $service->handoff(submissionUuid: 'sub-m');

		$this->assertSame('executed', $result['status']);
		$attachments = $this->submissionStore['sub-m']->getObject()['attachments'];
		$this->assertArrayNotHasKey('copiedToCase', $attachments[0]);
		$this->assertArrayNotHasKey('copiedToCase', $attachments[1]);
		$this->assertFalse($attachments[2]['copiedToCase']);
		$this->assertSame('quota exceeded', $attachments[2]['copyError']);
		$this->assertSame('corr-9', $this->submissionStore['sub-m']->getObject()['correlationId']);

	}//end testHandoffRecordsAFailedAttachmentCopyAndSkipsUnfetched()

	/**
	 * A handoff result without a full target address copies nothing, but
	 * still records the correlation on the submission.
	 *
	 * @return void
	 */
	public function testHandoffWithoutTargetAddressCopiesNothing(): void {
		$service = $this->buildService();
		$this->submissionStore['sub-t'] = $this->buildEntity(
			['status' => 'mapped', 'attachments' => [['key' => 'c', 'status' => 'fetched', 'fileId' => 7]]],
			'sub-t'
		);
		$this->handoffService->method('execute')->willReturn(['status' => 'executed', 'target' => ['register' => 'procest'], 'correlationId' => 'corr-t']);
		$this->fileService->expects($this->never())->method('copyAttachedFile');

		$service->handoff(submissionUuid: 'sub-t');

		$data = $this->submissionStore['sub-t']->getObject();
		$this->assertSame('corr-t', $data['correlationId']);
		$this->assertSame(['register' => 'procest'], $data['targetCase']);
		$this->assertArrayNotHasKey('copiedToCase', $data['attachments'][0]);

	}//end testHandoffWithoutTargetAddressCopiesNothing()
}//end class

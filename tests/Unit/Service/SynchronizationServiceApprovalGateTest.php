<?php

/**
 * Unit tests for the Synchronization batch-level approval gate
 * (synchronization-engine REQ-015).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-batch-level-approval-gate-before-target-writes-req-015
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\Synchronization\ExternSyncRun;
use OCA\Integriq\Service\ApprovalService;
use OCA\Integriq\Service\SynchronizationApprovalGate;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Tests for the batch-level `requiresApproval` gate.
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-batch-level-approval-gate-before-target-writes-req-015
 */
class SynchronizationServiceApprovalGateTest extends TestCase {

	private const SYNC_ID = 'sync-approval-1';

	/**
	 * @var CallService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $callService;

	/**
	 * @var OrObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $orObjectService;

	/**
	 * @var SynchronizationApprovalGate|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $approvalService;

	/**
	 * @var ApprovalService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $approvals;

	/**
	 * @var LoggerInterface|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $logger;

	/**
	 * @var SynchronizationService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $service;

	/**
	 * Set up fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->callService = $this->createMock(CallService::class);
		$this->callService->method('applyConfigDot')->willReturnArgument(0);
		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		// The gate's writes and lookup are doubled; its resolve() runs for
		// real over a doubled ApprovalService::find().
		$this->approvals = $this->createMock(ApprovalService::class);
		$this->approvalService = $this->getMockBuilder(SynchronizationApprovalGate::class)
			->setConstructorArgs([$this->createMock(\OCA\OpenRegister\Service\ObjectService::class), $this->createMock(\OCP\IUserSession::class), $this->approvals])
			->onlyMethods(['findApprovedUnconsumedForSynchronization', 'suspendForSynchronization', 'markConsumed', 'markSuperseded'])
			->getMock();
		$this->logger = $this->createMock(LoggerInterface::class);

		$mappingService = $this->createMock(MappingService::class);
		$container = $this->createMock(ContainerInterface::class);
		$objectService = $this->createMock(ObjectService::class);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);

		$logOrService = ObjectServiceMockBuilder::make($this);
		$userSession = $this->createMock(\OCP\IUserSession::class);
		$session = $this->createMock(\OCP\ISession::class);
		$logService = new SynchronizationLogService($logOrService, $userSession, $session);

		$this->service = $this->getMockBuilder(SynchronizationService::class)
			->setConstructorArgs(
				[
					$this->callService,
					$mappingService,
					$container,
					$this->orObjectService,
					$objectService,
					$this->logger,
					$logService,
					$appConfig,
					$this->approvalService,
				]
			)
			->onlyMethods(['updateTarget'])
			->getMock();

	}//end setUp()

	/**
	 * Build the gated synchronization payload.
	 *
	 * @param array $sourceConfigExtra Extra sourceConfig keys.
	 *
	 * @return array
	 */
	private function makeSyncPayload(array $sourceConfigExtra = []): array {
		return [
			'id' => self::SYNC_ID,
			'uuid' => self::SYNC_ID,
			'sourceId' => 'source-uuid-ag',
			'sourceType' => 'api',
			'targetType' => 'register/schema',
			'targetId' => '1/2',
			'sourceConfig' => array_merge(
				[
					'endpoint' => '/items',
					'resultsPosition' => 'items',
					'usesPagination' => false,
				],
				$sourceConfigExtra
			),
		];
	}//end makeSyncPayload()

	/**
	 * Stub the source find + a single successful page carrying one object.
	 *
	 * @return void
	 */
	private function stubSuccessfulSinglePageFetch(): void {
		$sourceEntity = ObjectServiceMockBuilder::objectEntity(
			$this,
			['location' => 'https://example.test', 'enabled' => true],
			'source-uuid-ag'
		);
		$this->orObjectService->method('find')->willReturn($sourceEntity);

		$this->callService->method('call')->willReturn(
			ObjectServiceMockBuilder::objectEntity(
				$this,
				['response' => ['statusCode' => 200, 'body' => json_encode(['items' => [['id' => 'origin-1']]]), 'encoding' => 'UTF-8', 'headers' => []]],
				'call-log-1'
			)
		);
	}//end stubSuccessfulSinglePageFetch()

	/**
	 * TC-19: a gated synchronization with no existing approval pauses before
	 * any writes — one approval_request is created, the log records
	 * `pending_approval`, and updateTarget is never called.
	 *
	 * @return void
	 */
	public function testGatedSyncPausesBeforeWrites(): void {
		$this->stubSuccessfulSinglePageFetch();

		$this->approvalService->method('findApprovedUnconsumedForSynchronization')->willReturn(null);
		$this->approvalService->expects($this->once())->method('suspendForSynchronization')
			->willReturn(ObjectServiceMockBuilder::objectEntity($this, ['status' => 'pending'], 'approval-created'));

		// The write path must never be reached (REQ-015).
		$this->service->expects($this->never())->method('updateTarget');
		$this->approvalService->expects($this->never())->method('markConsumed');

		$result = $this->service->synchronize(
			synchronization: $this->makeSyncPayload(['requiresApproval' => true, 'approval' => ['approverGroup' => 'woo-approvers']])
		);

		$this->assertSame('pending_approval', $result['message']);
		$this->assertSame(0, $result['result']['objects']['created']);
		$this->assertSame(0, $result['result']['objects']['deleted']);
	}//end testGatedSyncPausesBeforeWrites()

	/**
	 * TC-21 (regression): an ungated synchronization never touches the
	 * approval service — behavior is unchanged from before this change.
	 *
	 * @return void
	 */
	public function testUngatedSyncNeverTouchesApprovalService(): void {
		// An empty source page keeps the run out of the (heavy) per-object
		// write path — the point here is only that the gate block is skipped
		// and the approval service is never consulted when requiresApproval
		// is absent.
		$sourceEntity = ObjectServiceMockBuilder::objectEntity(
			$this,
			['location' => 'https://example.test', 'enabled' => true],
			'source-uuid-ag'
		);
		$this->orObjectService->method('find')->willReturn($sourceEntity);
		$this->orObjectService->method('findAll')->willReturn(['results' => [], 'total' => 0]);
		$this->callService->method('call')->willReturn(
			ObjectServiceMockBuilder::objectEntity(
				$this,
				['response' => ['statusCode' => 200, 'body' => json_encode(['items' => []]), 'encoding' => 'UTF-8', 'headers' => []]],
				'call-log-empty'
			)
		);

		$this->approvalService->expects($this->never())->method('findApprovedUnconsumedForSynchronization');
		$this->approvalService->expects($this->never())->method('suspendForSynchronization');

		$result = $this->service->synchronize(synchronization: $this->makeSyncPayload());

		// Regression: a normal (ungated) run completes with the usual
		// 'Success' message and no approval_request is ever consulted.
		$this->assertSame('Success', $result['message']);
	}//end testUngatedSyncNeverTouchesApprovalService()

	/**
	 * TC-20 (gate resolution): a bypass token resolving to an approved,
	 * unconsumed approval_request for THIS synchronization satisfies the
	 * gate; a token for a different sync, a non-approved status, or a
	 * consumed request does not.
	 *
	 * @return void
	 */
	public function testResolveApprovalForSynchronizationBypassToken(): void {

		// Valid: approved + unconsumed + matching sync id.
		$valid = ObjectServiceMockBuilder::objectEntity(
			$this,
			['status' => 'approved', 'synchronizationId' => self::SYNC_ID],
			'approval-valid'
		);
		$this->approvals->method('find')->willReturnCallback(
			function (string $id) use ($valid) {
				if ($id === 'approval-valid') {
					return $valid;
				}
				if ($id === 'approval-consumed') {
					return ObjectServiceMockBuilder::objectEntity($this, ['status' => 'approved', 'synchronizationId' => self::SYNC_ID, 'consumedAt' => 'yesterday'], 'approval-consumed');
				}
				if ($id === 'approval-othersync') {
					return ObjectServiceMockBuilder::objectEntity($this, ['status' => 'approved', 'synchronizationId' => 'other'], 'approval-othersync');
				}
				if ($id === 'approval-pending') {
					return ObjectServiceMockBuilder::objectEntity($this, ['status' => 'pending', 'synchronizationId' => self::SYNC_ID], 'approval-pending');
				}
				throw new \Exception('not found');
			}
		);

		$this->assertSame('approval-valid', $this->approvalService->resolve(self::SYNC_ID, 'approval-valid')?->getUuid());
		$this->assertNull($this->approvalService->resolve(self::SYNC_ID, 'approval-consumed'));
		$this->assertNull($this->approvalService->resolve(self::SYNC_ID, 'approval-othersync'));
		$this->assertNull($this->approvalService->resolve(self::SYNC_ID, 'approval-pending'));
		$this->assertNull($this->approvalService->resolve(self::SYNC_ID, 'missing-id'));

		// No bypass token → delegates to findApprovedUnconsumedForSynchronization.
		$this->approvalService->method('findApprovedUnconsumedForSynchronization')->willReturn($valid);
		$this->assertSame('approval-valid', $this->approvalService->resolve(self::SYNC_ID, null)?->getUuid());
	}//end testResolveApprovalForSynchronizationBypassToken()
	/**
	 * A case type catalogue re-import: one new case type, one whose
	 * description moved, and one the source no longer carries.
	 *
	 * The source page, the stored target and the contracts are stubbed on
	 * OpenRegister's ObjectService by id and filter, the way the engine reads
	 * them.
	 *
	 * @return void
	 */
	private function stubACaseTypeResync(): void {
		$sourceEntity = ObjectServiceMockBuilder::objectEntity(
			$this,
			['location' => 'https://example.test', 'enabled' => true],
			'source-uuid-ag'
		);
		$target = ObjectServiceMockBuilder::objectEntity($this, ['id' => 'target-2', 'omschrijving' => 'Oud'], 'target-2');
		$this->orObjectService->method('find')->willReturnCallback(
			static function (...$args) use ($sourceEntity, $target) {
				$id = (string)($args['id'] ?? $args[0] ?? '');
				if ($id === 'target-2') {
					return $target;
				}

				return $sourceEntity;
			}
		);

		$changedContract = ObjectServiceMockBuilder::objectEntity(
			$this,
			['synchronizationId' => self::SYNC_ID, 'originId' => 'zt-changed', 'targetId' => 'target-2'],
			'contract-changed'
		);
		$goneContract = ObjectServiceMockBuilder::objectEntity(
			$this,
			['synchronizationId' => self::SYNC_ID, 'originId' => 'zt-gone', 'targetId' => 'target-9'],
			'contract-gone'
		);
		$this->orObjectService->method('findAll')->willReturnCallback(
			static function (...$args) use ($changedContract, $goneContract) {
				$filters = (($args['config'] ?? $args[0] ?? [])['filters'] ?? []);
				if (($filters['schema'] ?? null) !== 'synchronization_contract') {
					return ['results' => [], 'total' => 0];
				}

				if (isset($filters['originId']) === true) {
					return ['results' => [$changedContract], 'total' => 1];
				}

				return ['results' => [$changedContract, $goneContract], 'total' => 2];
			}
		);

		$items = [
			['id' => 'zt-new', 'omschrijving' => 'Parkeervergunning'],
			['id' => 'zt-changed', 'omschrijving' => 'Nieuw'],
		];
		$this->callService->method('call')->willReturn(
			ObjectServiceMockBuilder::objectEntity(
				$this,
				['response' => ['statusCode' => 200, 'body' => json_encode(['items' => $items]), 'encoding' => 'UTF-8', 'headers' => []]],
				'call-log-resync'
			)
		);
	}//end stubACaseTypeResync()

	/**
	 * REQ-INAV-003: a gated run stores what it would create, change and
	 * remove on the approval request, and writes no target object.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/connectors-inavigator-case-types/specs/synchronization-engine/spec.md#requirement-a-gated-run-stores-its-change-set-on-the-approval-request-req-inav-003
	 */
	public function testAGatedRunStoresItsChangeSetAndWritesNothing(): void {
		$this->stubACaseTypeResync();
		$this->approvalService->method('findApprovedUnconsumedForSynchronization')->willReturn(null);

		$stored = null;
		$this->approvalService->expects($this->once())->method('suspendForSynchronization')
			->willReturnCallback(
				function (...$args) use (&$stored) {
					$stored = ($args[5] ?? null);
					return ObjectServiceMockBuilder::objectEntity($this, ['status' => 'pending'], 'approval-created');
				}
			);
		$this->service->expects($this->never())->method('updateTarget');

		$result = $this->service->synchronize(
			synchronization: $this->makeSyncPayload(['requiresApproval' => true, 'deletionRatioThreshold' => 0.5])
		);

		$this->assertSame('pending_approval', $result['message']);
		$this->assertIsArray($stored);
		$this->assertSame(['zt-new'], array_column($stored['created'], 'originId'));
		$this->assertSame(
			[['originId' => 'zt-changed', 'targetId' => 'target-2', 'fields' => [['field' => 'omschrijving', 'before' => 'Oud', 'after' => 'Nieuw']]]],
			$stored['changed']
		);
		$this->assertSame([['originId' => 'zt-gone', 'targetId' => 'target-9']], $stored['removed']);
		$this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $stored['fingerprint']);
	}//end testAGatedRunStoresItsChangeSetAndWritesNothing()

	/**
	 * REQ-INAV-003: an incremental run never deletes (REQ-018), so its
	 * change set lists no removals.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/connectors-inavigator-case-types/specs/synchronization-engine/spec.md#requirement-a-gated-run-stores-its-change-set-on-the-approval-request-req-inav-003
	 */
	public function testARunThatMayNotDeleteListsNoRemovals(): void {
		$this->stubACaseTypeResync();
		$this->approvalService->method('findApprovedUnconsumedForSynchronization')->willReturn(null);

		$stored = null;
		$this->approvalService->method('suspendForSynchronization')->willReturnCallback(
			function (...$args) use (&$stored) {
				$stored = ($args[5] ?? null);
				return ObjectServiceMockBuilder::objectEntity($this, ['status' => 'pending'], 'approval-created');
			}
		);

		$payload = $this->makeSyncPayload(['requiresApproval' => true]);
		$payload['syncMode'] = 'incremental';
		$this->service->synchronize(synchronization: $payload);

		$this->assertSame([], $stored['removed']);
		$this->assertCount(1, $stored['changed']);
	}//end testARunThatMayNotDeleteListsNoRemovals()

	/**
	 * REQ-INAV-004: the source changed after the preview, so the accept
	 * writes nothing, the request is superseded and a new one is opened.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/connectors-inavigator-case-types/specs/synchronization-engine/spec.md#requirement-accepting-writes-the-previewed-change-set-or-asks-again-req-inav-004
	 */
	public function testAnAcceptAfterTheSourceChangedWritesNothingAndAsksAgain(): void {
		$this->stubACaseTypeResync();
		$approved = ObjectServiceMockBuilder::objectEntity(
			$this,
			['status' => 'approved', 'synchronizationId' => self::SYNC_ID, 'fingerprint' => str_repeat('0', 64)],
			'approval-previewed'
		);
		$this->approvals->method('find')->willReturn($approved);

		$this->approvalService->expects($this->once())->method('suspendForSynchronization')
			->willReturn(ObjectServiceMockBuilder::objectEntity($this, ['status' => 'pending'], 'approval-new'));
		$this->approvalService->expects($this->once())->method('markSuperseded')
			->with($approved, 'approval-new');
		$this->approvalService->expects($this->never())->method('markConsumed');
		$this->service->expects($this->never())->method('updateTarget');

		$result = $this->service->synchronize(
			synchronization: $this->makeSyncPayload(['requiresApproval' => true]),
			force: true,
			approvalRequestId: 'approval-previewed'
		);

		$this->assertSame('approval_superseded', $result['message']);
		$this->assertSame('approval-new', $result['result']['approval']['supersededBy']);
		$this->assertSame(0, $result['result']['objects']['created']);
	}//end testAnAcceptAfterTheSourceChangedWritesNothingAndAsksAgain()

	/**
	 * REQ-INAV-004: the source did not change, so the accept passes the gate
	 * and the write phase runs.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/connectors-inavigator-case-types/specs/synchronization-engine/spec.md#requirement-accepting-writes-the-previewed-change-set-or-asks-again-req-inav-004
	 */
	public function testAnAcceptOfAnUnchangedSourceWrites(): void {
		$this->stubACaseTypeResync();
		$this->approvalService->method('findApprovedUnconsumedForSynchronization')->willReturn(null);

		$previewed = null;
		$this->approvalService->method('suspendForSynchronization')->willReturnCallback(
			function (...$args) use (&$previewed) {
				$previewed = ($args[5] ?? null);
				return ObjectServiceMockBuilder::objectEntity($this, ['status' => 'pending'], 'approval-previewed');
			}
		);
		$this->service->synchronize(synchronization: $this->makeSyncPayload(['requiresApproval' => true]));

		$approved = ObjectServiceMockBuilder::objectEntity(
			$this,
			['status' => 'approved', 'synchronizationId' => self::SYNC_ID, 'fingerprint' => $previewed['fingerprint']],
			'approval-previewed'
		);
		$this->approvals->method('find')->willReturn($approved);
		$this->approvalService->expects($this->never())->method('markSuperseded');
		$this->approvalService->expects($this->once())->method('markConsumed')->with($approved);

		$result = $this->service->synchronize(
			synchronization: $this->makeSyncPayload(['requiresApproval' => true]),
			force: true,
			approvalRequestId: 'approval-previewed'
		);

		$this->assertNotSame('approval_superseded', $result['message']);
		$this->assertNotSame('pending_approval', $result['message']);
	}//end testAnAcceptOfAnUnchangedSourceWrites()

	/**
	 * REQ-INAV-003: one of three source objects is gone, which the ratio guard
	 * stops. A forced run's request lists that removal and asks for the
	 * override; the accept runs with it and removes what was shown.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/connectors-inavigator-case-types/specs/synchronization-engine/spec.md#requirement-a-gated-run-stores-its-change-set-on-the-approval-request-req-inav-003
	 */
	public function testAForcedRunPreviewsWhatItsAcceptRemoves(): void {
		$this->stubACaseTypeResync();
		$this->approvalService->method('findApprovedUnconsumedForSynchronization')->willReturn(null);
		$stored = [];
		$this->approvalService->method('suspendForSynchronization')->willReturnCallback(
			function (...$args) use (&$stored) {
				$stored[] = ['changeSet' => $args[5], 'forceDeletion' => ($args[6] ?? false)];
				return ObjectServiceMockBuilder::objectEntity($this, ['status' => 'pending'], 'approval-created');
			}
		);
		$payload = $this->makeSyncPayload(['requiresApproval' => true]);
		$this->service->synchronize(synchronization: $payload, forceDeletion: true);
		$this->assertSame([['originId' => 'zt-gone', 'targetId' => 'target-9']], $stored[0]['changeSet']['removed']);
		$this->assertTrue($stored[0]['forceDeletion'], 'the request asks for the override');

		$this->approvals->method('find')->willReturn(
			ObjectServiceMockBuilder::objectEntity(
				$this,
				[
					'status' => 'approved',
					'synchronizationId' => self::SYNC_ID,
					'fingerprint' => $stored[0]['changeSet']['fingerprint'],
					'forceDeletion' => true,
				],
				'approval-previewed'
			)
		);

		$accepted = $this->service->synchronize(synchronization: $payload, force: true, approvalRequestId: 'approval-previewed');
		$this->assertNotSame('approval_superseded', $accepted['message']);
		$this->assertNotSame('pending_approval', $accepted['message']);
		$this->assertCount(1, $stored, 'no new request');
		$this->assertSame(1, $accepted['result']['objects']['deleted'], 'the accept removes what was shown');
	}//end testAForcedRunPreviewsWhatItsAcceptRemoves()

	/**
	 * Which approved requests let a run delete with the override.
	 *
	 * @return array<string, array{0: array, 1: string|null, 2: bool}>
	 */
	public static function overrideProvider(): array {
		$forced = ['status' => 'approved', 'forceDeletion' => true, 'fingerprint' => 'fp'];
		return [
			'the accept of a previewed forced request' => [$forced, 'approval-1', true],
			'a scheduled run, as anyone could store such a request' => [$forced, null, false],
			'the accept of another request' => [$forced, 'approval-2', false],
			'a request without the fingerprint of a preview' => [array_diff_key($forced, ['fingerprint' => true]), 'approval-1', false],
			'a request without the override' => [array_diff_key($forced, ['forceDeletion' => true]), 'approval-1', false],
		];
	}//end overrideProvider()

	/**
	 * REQ-INAV-003: only the accept of a previewed request that carries the override applies it.
	 *
	 * @param array       $request           The approved request.
	 * @param string|null $approvalRequestId The request the run resumes, if any.
	 * @param bool        $expected          Whether the run deletes with the override.
	 *
	 * @return void
	 *
	 * @dataProvider overrideProvider
	 *
	 * @spec openspec/changes/connectors-inavigator-case-types/specs/synchronization-engine/spec.md#requirement-a-gated-run-stores-its-change-set-on-the-approval-request-req-inav-003
	 */
	public function testOnlyAPreviewedAcceptCarriesTheOverride(array $request, ?string $approvalRequestId, bool $expected): void {
		$run = new ExternSyncRun();
		$run->gatedApprovalRequest = ObjectServiceMockBuilder::objectEntity($this, $request, 'approval-1');
		$run->approvalRequestId = $approvalRequestId;

		$this->assertSame($expected, (new \ReflectionMethod(SynchronizationService::class, 'acceptCarriesOverride'))->invoke($this->service, $run));
	}//end testOnlyAPreviewedAcceptCarriesTheOverride()

	/**
	 * REQ-INAV-003: without the override the request lists no removal the
	 * guard stops, and asks for no override.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/connectors-inavigator-case-types/specs/synchronization-engine/spec.md#requirement-a-gated-run-stores-its-change-set-on-the-approval-request-req-inav-003
	 */
	public function testARunWithoutTheOverridePreviewsNoGuardedRemoval(): void {
		$this->stubACaseTypeResync();
		$this->approvalService->method('findApprovedUnconsumedForSynchronization')->willReturn(null);
		$stored = [];
		$this->approvalService->method('suspendForSynchronization')->willReturnCallback(
			function (...$args) use (&$stored) {
				$stored[] = ['changeSet' => $args[5], 'forceDeletion' => ($args[6] ?? false)];
				return ObjectServiceMockBuilder::objectEntity($this, ['status' => 'pending'], 'approval-created');
			}
		);

		$this->service->synchronize(synchronization: $this->makeSyncPayload(['requiresApproval' => true]));

		$this->assertSame([], $stored[0]['changeSet']['removed']);
		$this->assertFalse($stored[0]['forceDeletion']);
	}//end testARunWithoutTheOverridePreviewsNoGuardedRemoval()

	/**
	 * REQ-INAV-003: a forced run that finds an approval given without the
	 * override asks again, because the approver did not see its removals.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/connectors-inavigator-case-types/specs/synchronization-engine/spec.md#requirement-a-gated-run-stores-its-change-set-on-the-approval-request-req-inav-003
	 */
	public function testAForcedRunAsksAgainWhenTheApprovalHadNoOverride(): void {
		$this->stubACaseTypeResync();
		$this->approvalService->method('findApprovedUnconsumedForSynchronization')->willReturn(null);
		$stored = [];
		$this->approvalService->method('suspendForSynchronization')->willReturnCallback(
			function (...$args) use (&$stored) {
				$stored[] = ['changeSet' => $args[5], 'forceDeletion' => ($args[6] ?? false)];
				return ObjectServiceMockBuilder::objectEntity($this, ['status' => 'pending'], 'approval-' . count($stored));
			}
		);
		$payload = $this->makeSyncPayload(['requiresApproval' => true]);
		$this->service->synchronize(synchronization: $payload);
		$this->approvals->method('find')->willReturn(
			ObjectServiceMockBuilder::objectEntity(
				$this,
				['status' => 'approved', 'synchronizationId' => self::SYNC_ID, 'fingerprint' => $stored[0]['changeSet']['fingerprint']],
				'approval-previewed'
			)
		);

		$forced = $this->service->synchronize(synchronization: $payload, approvalRequestId: 'approval-previewed', forceDeletion: true);

		$this->assertSame('approval_superseded', $forced['message'], 'a removal the approver did not see is not made');
		$this->assertSame([['originId' => 'zt-gone', 'targetId' => 'target-9']], $stored[1]['changeSet']['removed']);
		$this->assertTrue($stored[1]['forceDeletion']);
	}//end testAForcedRunAsksAgainWhenTheApprovalHadNoOverride()
}//end class

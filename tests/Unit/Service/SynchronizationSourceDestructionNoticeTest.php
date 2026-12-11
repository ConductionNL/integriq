<?php

/**
 * SynchronizationService: applying one source destruction notice (REQ-SDP-002).
 *
 * A destruction notice names one source record. applySourceDestruction() finds
 * the contract that maintains it and purges, deletes, ends or flags the one
 * object that contract points at — never a full run. These tests drive every
 * outcome the method can report.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-a-destruction-notice-purges-one-object-without-a-full-run-req-sdp-002
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\Ownership\DisappearanceApplier;
use OCA\Integriq\Service\Ownership\DisappearancePolicy;
use OCA\Integriq\Service\SynchronizationApprovalGate;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Every outcome of applySourceDestruction().
 */
#[CoversClass(SynchronizationService::class)]
#[UsesClass(DisappearanceApplier::class)]
#[UsesClass(DisappearancePolicy::class)]
#[UsesClass(RegisterSave::class)]
class SynchronizationSourceDestructionNoticeTest extends TestCase {

	private const SYNC_ID = 'sync-destruction';

	/**
	 * The OpenRegister object service double.
	 *
	 * @var OrObjectService&MockObject
	 */
	private $orObjectService;

	/**
	 * The logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private $logger;

	/**
	 * The service, with updateTarget() recorded.
	 *
	 * @var SynchronizationService&MockObject
	 */
	private $service;

	/**
	 * The actions updateTarget() was asked for.
	 *
	 * @var array<int, string>
	 */
	private array $updateTargetActions = [];

	/**
	 * When set, updateTarget() throws this.
	 *
	 * @var \Throwable|null
	 */
	private ?\Throwable $updateTargetThrows = null;

	/**
	 * The objects saveObject() received.
	 *
	 * @var array<int, array>
	 */
	private array $saved = [];

	/**
	 * Set up the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		$this->orObjectService->method('saveObject')->willReturnCallback(
			function (...$args) {
				$object = $args['object'] ?? $args[0];
				$this->saved[] = $object;
				return ObjectServiceMockBuilder::objectEntity($this, $object, 'saved-uuid');
			}
		);
		$this->logger = $this->createMock(LoggerInterface::class);

		$callService = $this->createMock(CallService::class);
		$callService->method('applyConfigDot')->willReturnArgument(0);

		$this->service = $this->getMockBuilder(SynchronizationService::class)
			->setConstructorArgs(
				[
					$callService,
					$this->createMock(MappingService::class),
					$this->createMock(ContainerInterface::class),
					$this->orObjectService,
					$this->createMock(ObjectService::class),
					$this->logger,
					$this->createMock(SynchronizationLogService::class),
					$this->createMock(IAppConfig::class),
					$this->createMock(SynchronizationApprovalGate::class),
				]
			)
			->onlyMethods(['updateTarget'])
			->getMock();

		$this->service->method('updateTarget')->willReturnCallback(
			function (array $contract, ?array $targetObject = [], ?string $action = 'save', ...$rest) {
				$this->updateTargetActions[] = (string)$action;
				if ($this->updateTargetThrows !== null) {
					throw $this->updateTargetThrows;
				}

				$contract['targetId'] = null;
				return $contract;
			}
		);

	}//end setUp()

	/**
	 * Seed the contracts findAll() returns, per origin id asked for.
	 *
	 * @param array<string, array<int, array>> $byOriginId Contract bodies per origin id.
	 *
	 * @return void
	 */
	private function seedContracts(array $byOriginId): void {
		$this->orObjectService->method('findAll')->willReturnCallback(
			function (...$args) use ($byOriginId) {
				$config = $args['config'] ?? $args[0];
				$originId = (string)($config['filters']['originId'] ?? '');
				$results = [];
				foreach (($byOriginId[$originId] ?? []) as $i => $body) {
					$results[] = ObjectServiceMockBuilder::objectEntity($this, $body, 'contract-' . $originId . '-' . $i);
				}

				return ['results' => $results, 'total' => count($results)];
			}
		);

	}//end seedContracts()

	/**
	 * A contract body of this synchronization.
	 *
	 * @param string      $originId The origin id.
	 * @param string|null $targetId The target id.
	 *
	 * @return array
	 */
	private function contract(string $originId, ?string $targetId = 'target-1'): array {
		return ['synchronizationId' => self::SYNC_ID, 'originId' => $originId, 'targetId' => $targetId];

	}//end contract()

	/**
	 * A register/schema synchronization.
	 *
	 * @param array $sourceConfig The source configuration.
	 *
	 * @return array
	 */
	private function synchronization(array $sourceConfig = []): array {
		return ['id' => self::SYNC_ID, 'targetType' => 'register/schema', 'targetId' => '5/7', 'sourceConfig' => $sourceConfig];

	}//end synchronization()

	/**
	 * A record no contract maintains leaves everything untouched.
	 *
	 * @return void
	 */
	public function testNoContractIsReportedAndNothingIsTouched(): void {
		$this->seedContracts([]);

		$outcome = $this->service->applySourceDestruction($this->synchronization(), ['a', 'b'], 'ref-1');

		$this->assertSame(
			['outcome' => 'no_contract', 'synchronizationId' => self::SYNC_ID, 'originId' => null, 'targetId' => null],
			$outcome
		);
		$this->assertSame([], $this->updateTargetActions);
		$this->assertSame([], $this->saved);

	}//end testNoContractIsReportedAndNothingIsTouched()

	/**
	 * A row of another synchronization, handed back by a lookup that ignored a filter,
	 * is not used; the next candidate's own contract is.
	 *
	 * @return void
	 */
	public function testForeignRowsAreSkippedAndCandidatesAreTriedInOrder(): void {
		$this->seedContracts(
			[
				'first' => [['synchronizationId' => 'other-sync', 'originId' => 'first', 'targetId' => 'foreign']],
				'second' => [['synchronizationId' => self::SYNC_ID, 'originId' => 'wrong', 'targetId' => 'x'], $this->contract('second', 'target-2')],
			]
		);

		$outcome = $this->service->applySourceDestruction($this->synchronization(), ['first', 'second'], null);

		$this->assertSame('deleted', $outcome['outcome']);
		$this->assertSame('second', $outcome['originId']);
		$this->assertSame('target-2', $outcome['targetId']);
		$this->assertSame(['delete'], $this->updateTargetActions);
		// The deleted contract is persisted with its cleared target.
		$this->assertCount(1, $this->saved);
		$this->assertNull($this->saved[0]['targetId']);

	}//end testForeignRowsAreSkippedAndCandidatesAreTriedInOrder()

	/**
	 * A contract whose object is already gone has nothing to remove.
	 *
	 * @return void
	 */
	public function testContractWithoutTargetHasNothingToRemove(): void {
		$this->seedContracts(['o' => [$this->contract('o', null)]]);

		$outcome = $this->service->applySourceDestruction($this->synchronization(), ['o'], null);

		$this->assertSame('nothing_to_remove', $outcome['outcome']);
		$this->assertSame('o', $outcome['originId']);
		$this->assertSame([], $this->updateTargetActions);

	}//end testContractWithoutTargetHasNothingToRemove()

	/**
	 * A target type this path does not act on has nothing to remove.
	 *
	 * @return void
	 */
	public function testNonRegisterTargetHasNothingToRemove(): void {
		$this->seedContracts(['o' => [$this->contract('o')]]);
		$synchronization = ['id' => self::SYNC_ID, 'targetType' => 'api', 'targetId' => 'src'];

		$outcome = $this->service->applySourceDestruction($synchronization, ['o'], null);

		$this->assertSame('nothing_to_remove', $outcome['outcome']);
		$this->assertSame('target-1', $outcome['targetId']);
		$this->assertSame([], $this->updateTargetActions);

	}//end testNonRegisterTargetHasNothingToRemove()

	/**
	 * A disappearance policy the engine does not know is refused, not read as delete.
	 *
	 * @return void
	 */
	public function testUnknownPolicyIsRefused(): void {
		$this->seedContracts(['o' => [$this->contract('o')]]);

		$outcome = $this->service->applySourceDestruction(
			$this->synchronization([DisappearancePolicy::CONFIG_KEY => 'shred']),
			['o'],
			null
		);

		$this->assertSame('unknown_disappearance_policy', $outcome['outcome']);
		$this->assertStringContainsString('"shred"', $outcome['reason']);
		$this->assertSame([], $this->updateTargetActions);

	}//end testUnknownPolicyIsRefused()

	/**
	 * `onSourceDestroyed: purge` purges even when the disappearance policy is markEnded.
	 *
	 * @return void
	 */
	public function testOnSourceDestroyedPurgeOverridesThePolicy(): void {
		$this->seedContracts(['o' => [$this->contract('o')]]);

		$outcome = $this->service->applySourceDestruction(
			$this->synchronization([DisappearancePolicy::CONFIG_KEY => DisappearancePolicy::MARK_ENDED, 'onSourceDestroyed' => 'purge']),
			['o'],
			'notice-9'
		);

		$this->assertSame('purged', $outcome['outcome']);
		$this->assertSame([DisappearancePolicy::PURGE], $this->updateTargetActions);
		$this->assertCount(1, $this->saved);

	}//end testOnSourceDestroyedPurgeOverridesThePolicy()

	/**
	 * A purge OpenRegister refuses is reported with its reason.
	 *
	 * @return void
	 */
	public function testRefusedPurgeReportsTheReason(): void {
		$this->seedContracts(['o' => [$this->contract('o')]]);
		$this->updateTargetThrows = new RuntimeException('object is under legal hold');

		$outcome = $this->service->applySourceDestruction(
			$this->synchronization(['onSourceDestroyed' => 'purge']),
			['o'],
			null
		);

		$this->assertSame('purge_refused', $outcome['outcome']);
		$this->assertSame('object is under legal hold', $outcome['reason']);
		$this->assertSame([], $this->saved);

	}//end testRefusedPurgeReportsTheReason()

	/**
	 * A delete that throws is reported as failed and logged, not thrown at the notice route.
	 *
	 * @return void
	 */
	public function testFailedDeleteIsReportedAndLogged(): void {
		$this->seedContracts(['o' => [$this->contract('o')]]);
		$this->updateTargetThrows = new RuntimeException('boom');
		$this->logger->expects($this->once())->method('warning')->with(
			'SynchronizationService: a destruction notice could not be applied',
			$this->callback(fn (array $context): bool => $context['error'] === 'boom' && $context['originId'] === 'o')
		);

		$outcome = $this->service->applySourceDestruction($this->synchronization(), ['o'], null);

		$this->assertSame('failed', $outcome['outcome']);
		$this->assertSame('boom', $outcome['reason']);
		$this->assertSame(self::SYNC_ID, $outcome['synchronizationId']);

	}//end testFailedDeleteIsReportedAndLogged()

	/**
	 * markEnded keeps the object, writes an end date on it and its contract.
	 *
	 * @return void
	 */
	public function testMarkEndedEndsTheObject(): void {
		$this->seedContracts(['o' => [$this->contract('o')]]);
		$this->orObjectService->method('find')->willReturnCallback(
			fn (...$args) => ObjectServiceMockBuilder::objectEntity($this, ['title' => 'kept'], 'target-1')
		);

		$outcome = $this->service->applySourceDestruction(
			$this->synchronization([DisappearancePolicy::CONFIG_KEY => DisappearancePolicy::MARK_ENDED, 'disappearanceValues' => ['status' => 'retired']]),
			['o'],
			null
		);

		$this->assertSame('ended', $outcome['outcome']);
		$this->assertSame([], $this->updateTargetActions);
		$this->assertCount(2, $this->saved);
		$this->assertSame('kept', $this->saved[0]['title']);
		$this->assertSame('retired', $this->saved[0]['status']);
		$this->assertTrue($this->saved[0][DisappearanceApplier::OBJECT_ABSENT]);
		$this->assertArrayHasKey(DisappearanceApplier::OBJECT_ENDED_AT, $this->saved[0]);
		$this->assertArrayHasKey('endedAt', $this->saved[1]);

	}//end testMarkEndedEndsTheObject()

	/**
	 * A target that no longer resolves has nothing to remove.
	 *
	 * @return void
	 */
	public function testKeepAndFlagWithoutTargetHasNothingToRemove(): void {
		$this->seedContracts(['o' => [$this->contract('o')]]);
		$this->orObjectService->method('find')->willReturn(null);

		$outcome = $this->service->applySourceDestruction(
			$this->synchronization([DisappearancePolicy::CONFIG_KEY => DisappearancePolicy::KEEP_AND_FLAG]),
			['o'],
			null
		);

		$this->assertSame('nothing_to_remove', $outcome['outcome']);
		$this->assertSame([], $this->saved);

	}//end testKeepAndFlagWithoutTargetHasNothingToRemove()

	/**
	 * A flag that cannot be saved is logged and reported as failed, with nothing counted.
	 *
	 * @return void
	 */
	public function testKeepAndFlagThatCannotBeSavedFails(): void {
		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		$this->setUpWithFailingSave();
		$this->logger->expects($this->once())->method('warning')->with(
			'deleteInvalidObjects: disappearance policy could not be applied',
			$this->callback(fn (array $context): bool => $context['policy'] === DisappearancePolicy::KEEP_AND_FLAG && $context['error'] === 'read-only')
		);

		$outcome = $this->service->applySourceDestruction(
			$this->synchronization([DisappearancePolicy::CONFIG_KEY => DisappearancePolicy::KEEP_AND_FLAG]),
			['o'],
			null
		);

		$this->assertSame(['outcome' => 'failed', 'reason' => 'the disappearance policy could not be applied'], array_intersect_key($outcome, ['outcome' => 1, 'reason' => 1]));

	}//end testKeepAndFlagThatCannotBeSavedFails()

	/**
	 * Rebuild the service on an object service whose saveObject() throws.
	 *
	 * @return void
	 */
	private function setUpWithFailingSave(): void {
		$this->orObjectService->method('findAll')->willReturn(
			['results' => [ObjectServiceMockBuilder::objectEntity($this, $this->contract('o'), 'c-1')], 'total' => 1]
		);
		$this->orObjectService->method('find')->willReturnCallback(
			fn (...$args) => ObjectServiceMockBuilder::objectEntity($this, ['title' => 'kept'], 'target-1')
		);
		$this->orObjectService->method('saveObject')->willThrowException(new RuntimeException('read-only'));

		$callService = $this->createMock(CallService::class);
		$callService->method('applyConfigDot')->willReturnArgument(0);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->service = new SynchronizationService(
			$callService,
			$this->createMock(MappingService::class),
			$this->createMock(ContainerInterface::class),
			$this->orObjectService,
			$this->createMock(ObjectService::class),
			$this->logger,
			$this->createMock(SynchronizationLogService::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(SynchronizationApprovalGate::class)
		);

	}//end setUpWithFailingSave()
}//end class

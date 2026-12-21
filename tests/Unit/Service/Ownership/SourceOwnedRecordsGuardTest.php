<?php

/**
 * The disappearance policies sit behind the same guards as a delete.
 *
 * markEnded and keepAndFlag change records the source stopped carrying. A
 * fetch that did not complete, or a pass that would touch more records than
 * the ratio allows, must change none of them; the run says why.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Ownership
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 *
 * @spec openspec/specs/source-owned-records/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Ownership;

use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationApprovalGate;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Guards before the policy.
 */
class SourceOwnedRecordsGuardTest extends TestCase {

	private const SYNC_ID = 'sync-owned';

	/**
	 * The OpenRegister object service double.
	 *
	 * @var ORObjectService&MockObject
	 */
	private $orObjectService;

	/**
	 * The logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private $logger;

	/**
	 * The objects handed to saveObject().
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $saved = [];

	/**
	 * The service under test; updateTarget() is a double so no delete can slip through.
	 *
	 * @var SynchronizationService&MockObject
	 */
	private $service;

	/**
	 * A hundred contracts and the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$contracts = [];
		for ($i = 1; $i <= 100; $i++) {
			$contracts[] = ObjectServiceMockBuilder::objectEntity(
				$this,
				['synchronizationId' => self::SYNC_ID, 'originId' => 'origin-' . $i, 'targetId' => 'target-' . $i],
				'contract-' . $i
			);
		}

		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		$this->orObjectService->method('findAll')->willReturn(['results' => $contracts, 'total' => 100]);
		$this->orObjectService->method('find')->willReturnCallback(
			fn (...$args) => ObjectServiceMockBuilder::objectEntity($this, ['name' => 'record'], (string)($args['id'] ?? $args[0]))
		);
		$this->orObjectService->method('saveObject')->willReturnCallback(
			function (...$args) {
				$object = ($args['object'] ?? $args[0]);
				$this->saved[] = $object;
				return ObjectServiceMockBuilder::objectEntity($this, (array)$object, 'saved');
			}
		);
		$this->logger = $this->createMock(LoggerInterface::class);

		$callService = $this->createMock(CallService::class);
		$callService->method('applyConfigDot')->willReturnArgument(0);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);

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
					$appConfig,
					$this->createMock(SynchronizationApprovalGate::class),
				]
			)
			->onlyMethods(['updateTarget'])
			->getMock();

	}//end setUp()

	/**
	 * A synchronisation with a disappearance policy.
	 *
	 * @param string $policy The policy.
	 *
	 * @return array<string,mixed>
	 */
	private function synchronization(string $policy): array {
		return [
			'id' => self::SYNC_ID,
			'targetType' => 'register/schema',
			'targetId' => '1/2',
			'sourceConfig' => ['disappearancePolicy' => $policy],
		];

	}//end synchronization()

	/**
	 * The first n target ids, the ones the source still carries.
	 *
	 * @param int $count How many are kept.
	 *
	 * @return array<int,string>
	 */
	private function kept(int $count): array {
		return array_map(fn (int $i): string => 'target-' . $i, range(1, $count));

	}//end kept()

	/**
	 * A markEnded synchronisation whose fetch was incomplete writes no end
	 * date, flags nothing, and records the skip and its reason.
	 *
	 * @spec openspec/specs/source-owned-records/spec.md#scenario-a-truncated-page-ends-nobody
	 *
	 * @return void
	 */
	public function testATruncatedPageEndsNobody(): void {
		$this->service->expects($this->never())->method('updateTarget');
		$this->logger->expects($this->once())->method('warning')->with(
			'deleteInvalidObjects: skipped — preceding fetch did not complete',
			['synchronizationId' => self::SYNC_ID]
		);

		$guardInfo = null;
		$changed = $this->service->deleteInvalidObjects($this->synchronization('markEnded'), $this->kept(40), false, [], false, false, $guardInfo);

		$this->assertSame(0, $changed);
		$this->assertSame([], $this->saved);
		$this->assertTrue($guardInfo['guarded']);
		$this->assertSame('fetch_incomplete', $guardInfo['reason']);

	}//end testATruncatedPageEndsNobody()

	/**
	 * A keepAndFlag pass that would flag 15 of 100 flags nothing and names the
	 * ratio it hit; only the override lets the same pass flag them.
	 *
	 * @spec openspec/specs/source-owned-records/spec.md#scenario-the-ratio-guard-stops-flagging-too
	 *
	 * @return void
	 */
	public function testTheRatioGuardStopsFlaggingToo(): void {
		$this->service->expects($this->never())->method('updateTarget');

		$guardInfo = null;
		$changed = $this->service->deleteInvalidObjects($this->synchronization('keepAndFlag'), $this->kept(85), false, [], true, false, $guardInfo);

		$this->assertSame(0, $changed);
		$this->assertSame([], $this->saved);
		$this->assertTrue($guardInfo['guarded']);
		$this->assertSame('ratio_threshold_exceeded', $guardInfo['reason']);
		$this->assertEqualsWithDelta(0.15, $guardInfo['ratio'], 0.0001);
		$this->assertSame(15, $guardInfo['candidateCount']);

		$forced = null;
		$this->service->deleteInvalidObjects($this->synchronization('keepAndFlag'), $this->kept(85), false, [], true, true, $forced);

		$this->assertFalse($forced['guarded']);
		$this->assertSame(15, $forced['flaggedCount']);
		$this->assertNotSame([], $this->saved);

	}//end testTheRatioGuardStopsFlaggingToo()
}

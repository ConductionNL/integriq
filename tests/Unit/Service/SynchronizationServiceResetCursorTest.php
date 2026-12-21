<?php

/**
 * Unit tests for `SynchronizationService::resetCursor()` (REQ-019).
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
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use OCA\Integriq\Tests\Support\LegacyObjectArgs;

/**
 * Tests REQ-019: the reset-cursor action clears the stored watermark only.
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-reset-cursor-action-clears-the-stored-watermark-req-019
 */
class SynchronizationServiceResetCursorTest extends TestCase {

	private const SYNC_ID = 'sync-uuid-reset';

	/**
	 * @var SynchronizationService&MockObject
	 */
	private $service;

	/**
	 * @var ORObjectService&MockObject
	 */
	private $orObjectService;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		$logger = $this->createMock(LoggerInterface::class);
		$callService = $this->createMock(CallService::class);
		$callService->method('applyConfigDot')->willReturnArgument(0);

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
					$callService,
					$mappingService,
					$container,
					$this->orObjectService,
					$objectService,
					$logger,
					$logService,
					$appConfig,
					$this->createMock(\OCA\Integriq\Service\SynchronizationApprovalGate::class),
				]
			)
			->onlyMethods([])
			->getMock();
	}//end setUp()

	/**
	 * Scenario: reset-cursor clears the watermark without touching syncMode.
	 *
	 * @return void
	 */
	public function testResetCursorClearsWatermarkWithoutTouchingSyncMode(): void {
		$synchronization = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'id' => self::SYNC_ID,
				'uuid' => self::SYNC_ID,
				'syncMode' => 'incremental',
				'cursorWatermark' => '2026-07-10T00:00:00Z',
			],
			self::SYNC_ID
		);

		$captured = null;
		$this->orObjectService->method('saveObject')->willReturnCallback(
			function (array $object, ...$rest) use (&$captured) {
				$rest = array_slice(LegacyObjectArgs::positional(method: 'saveObject', args: [$object, ...$rest]), 1);
				$captured = $object;
				return ObjectServiceMockBuilder::objectEntity($this, $object, self::SYNC_ID);
			}
		);

		$result = $this->service->resetCursor(synchronization: $synchronization);

		$this->assertNotNull($captured, 'resetCursor() must persist the cleared watermark.');
		$this->assertNull($captured['cursorWatermark']);
		$this->assertSame('incremental', $captured['syncMode']);

		$this->assertNull($result['cursorWatermark']);
		$this->assertSame('incremental', $result['syncMode']);
	}//end testResetCursorClearsWatermarkWithoutTouchingSyncMode()

	/**
	 * Scenario: the next run after a reset requests an unfiltered fetch —
	 * `{{ cursor }}` renders to an empty string once the watermark is
	 * cleared.
	 *
	 * @return void
	 */
	public function testNextRunAfterResetRequestsUnfilteredFetch(): void {
		$synchronization = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'id' => self::SYNC_ID,
				'uuid' => self::SYNC_ID,
				'syncMode' => 'incremental',
				'cursorWatermark' => '2026-07-10T00:00:00Z',
			],
			self::SYNC_ID
		);

		$this->orObjectService->method('saveObject')->willReturnCallback(
			fn (array $object, ...$rest) => ObjectServiceMockBuilder::objectEntity($this, $object, self::SYNC_ID)
		);

		$cleared = $this->service->resetCursor(synchronization: $synchronization);

		$this->assertNull($cleared['cursorWatermark']);
		// (Full endpoint-templating behavior after a reset is covered by
		// SynchronizationServiceIncrementalCursorTest::
		// testIncrementalRunWithNoWatermarkPassesEmptyCursor — an absent
		// cursorWatermark renders `{{ cursor }}` to an empty string.)
	}//end testNextRunAfterResetRequestsUnfilteredFetch()

	/**
	 * Resetting the cursor of an incremental synchronization with 100 contracts deletes
	 * nothing, and the run after it, though its fetch is complete, does not delete either:
	 * the deletion pass is still refused for incremental mode until syncMode is changed
	 * to full on purpose.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-reset-cursor-does-not-perform-or-re-enable-deletion
	 */
	public function testResetCursorDeletesNothingAndTheNextRunStillDoesNotDelete(): void {
		$synchronization = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'id' => self::SYNC_ID,
				'uuid' => self::SYNC_ID,
				'syncMode' => 'incremental',
				'cursorWatermark' => '2026-07-10T00:00:00Z',
			],
			self::SYNC_ID
		);

		$contracts = [];
		for ($i = 1; $i <= 100; $i++) {
			$contracts[] = ObjectServiceMockBuilder::objectEntity(
				$this,
				['synchronizationId' => self::SYNC_ID, 'originId' => 'origin-' . $i, 'targetId' => 'target-' . $i],
				'contract-uuid-' . $i
			);
		}

		$this->orObjectService->method('findAll')->willReturn(['results' => $contracts, 'total' => count($contracts)]);
		$this->orObjectService->expects($this->never())->method('deleteObject');
		$this->orObjectService->expects($this->never())->method('deleteObjects');

		$saves = [];
		$this->orObjectService->method('saveObject')->willReturnCallback(
			function (array $object, ...$rest) use (&$saves) {
				$saves[] = $object;

				return ObjectServiceMockBuilder::objectEntity($this, $object, self::SYNC_ID);
			}
		);

		$cleared = $this->service->resetCursor(synchronization: $synchronization);

		$this->assertCount(1, $saves, 'reset-cursor writes only the synchronization itself');
		$this->assertSame('incremental', $saves[0]['syncMode'], 'the saved row is the synchronization, its mode untouched');
		$this->assertNull($saves[0]['cursorWatermark']);

		// The next run refetched every source record: only 50 of the 100 still exist upstream.
		$seen = array_map(static fn (int $i): string => 'target-' . $i, range(1, 50));
		$guardInfo = null;
		$deleted = $this->service->deleteInvalidObjects($cleared, $seen, false, [], true, false, $guardInfo);

		$this->assertSame(0, $deleted, 'the run after the reset deletes nothing');
		$this->assertTrue($guardInfo['guarded']);
		$this->assertSame('incremental_mode', $guardInfo['reason'], 'deletion stays blocked while syncMode is incremental');
		$this->assertCount(1, $saves, 'the refused deletion pass writes nothing either');

		$guardInfo = null;
		$this->service->deleteInvalidObjects(array_merge($cleared, ['syncMode' => 'full']), $seen, false, [], true, false, $guardInfo);
		$this->assertNotSame('incremental_mode', ($guardInfo['reason'] ?? null), 'only an explicit change of syncMode to full lifts the incremental block');
	}//end testResetCursorDeletesNothingAndTheNextRunStillDoesNotDelete()
}//end class

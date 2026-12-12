<?php

/**
 * Unit tests for SynchronizationApprovalGate::findApprovedUnconsumedForSynchronization().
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
 * @spec openspec/specs/synchronization-engine/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\ApprovalService;
use OCA\Integriq\Service\SynchronizationApprovalGate;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Only an approved request that was not consumed yet is answered.
 */
#[CoversClass(SynchronizationApprovalGate::class)]
final class SynchronizationApprovalGateTest extends TestCase {

	/**
	 * The gate over an object store answering these approved requests.
	 *
	 * @param list<ObjectEntity> $approved The approved requests.
	 *
	 * @return SynchronizationApprovalGate
	 */
	private function gate(array $approved): SynchronizationApprovalGate {
		$objects = $this->createMock(ORObjectService::class);
		$objects->expects($this->once())->method('findAll')
			->with($this->callback(static fn (array $config): bool => $config['filters']['synchronizationId'] === 'sync-1' && $config['filters']['status'] === 'approved'))
			->willReturn(['results' => $approved]);

		return new SynchronizationApprovalGate(
			objectService: $objects,
			userSession: $this->createMock(IUserSession::class),
			approvalService: $this->createMock(ApprovalService::class),
		);
	}//end gate()

	/**
	 * An approval request with this data.
	 *
	 * @param array<string,mixed> $data The data.
	 *
	 * @return ObjectEntity
	 */
	private static function request(array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject($data);

		return $entity;
	}//end request()

	/**
	 * When every approved request was consumed already, there is none to use.
	 *
	 * @return void
	 */
	public function testOnlyConsumedRequestsAnswerNull(): void {
		$gate = $this->gate([self::request(['consumedAt' => '2026-12-01T10:00:00+00:00'])]);

		$this->assertNull($gate->findApprovedUnconsumedForSynchronization(synchronizationId: 'sync-1'));
	}//end testOnlyConsumedRequestsAnswerNull()

	/**
	 * The first unconsumed request is answered, skipping consumed ones.
	 *
	 * @return void
	 */
	public function testTheFirstUnconsumedRequestIsAnswered(): void {
		$open = self::request(['consumedAt' => null]);
		$gate = $this->gate([self::request(['consumedAt' => '2026-12-01T10:00:00+00:00']), $open]);

		$this->assertSame($open, $gate->findApprovedUnconsumedForSynchronization(synchronizationId: 'sync-1'));
	}//end testTheFirstUnconsumedRequestIsAnswered()
}//end class

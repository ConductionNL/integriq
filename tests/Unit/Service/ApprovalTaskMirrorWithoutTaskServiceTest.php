<?php

/**
 * Unit tests for ApprovalTaskMirror on an instance without the shared task service.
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

use OCA\Integriq\Service\ApprovalTaskMirror;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Without the shared task service nothing is mirrored and nothing is open.
 */
#[CoversClass(ApprovalTaskMirror::class)]
class ApprovalTaskMirrorWithoutTaskServiceTest extends TestCase {

	/**
	 * Every operation is a quiet no-op.
	 *
	 * @return void
	 */
	public function testNothingIsMirroredWithoutTheTaskService(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method($this->anything());
		$mirror = new ApprovalTaskMirror(null, null, $logger);

		$this->assertFalse($mirror->isOpen('task-1'));
		$this->assertNull($mirror->create(['requesterUserId' => 'jan'], 'req-1'));
		$this->assertFalse($mirror->offer(['taskUuid' => 'task-1', 'approverGroup' => 'g', 'requesterUserId' => 'jan']));
		$mirror->close(['taskUuid' => 'task-1'], 'transition:approved', 'jan');
		$this->assertTrue($mirror->isShared('skip'));
		$this->assertFalse($mirror->isShared('retry'));
	}//end testNothingIsMirroredWithoutTheTaskService()

	/**
	 * A request without a requester is mirrored as integriq.
	 *
	 * @return void
	 */
	public function testAMirrorWithoutRequesterActsAsIntegriq(): void {
		$tasks = $this->getMockBuilder(\OCA\OpenRegister\Service\Task\TaskService::class)->disableOriginalConstructor()->getMock();
		$tasks->expects($this->once())->method('import')
			->with($this->anything(), 'integriq')
			->willThrowException(new \RuntimeException('refused'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');

		$this->assertNull((new ApprovalTaskMirror($tasks, null, $logger))->create([], 'req-1'));
	}//end testAMirrorWithoutRequesterActsAsIntegriq()
}//end class

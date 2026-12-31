<?php

/**
 * Unit tests for FlowRunCursorListener.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-a-flow-advances-the-incremental-cursor-only-after-a-successful-run-req-fng-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\EventListener\FlowRunCursorListener;
use OCA\Integriq\Service\Synchronization\IncrementalCursorLedger;
use OCA\OpenRegister\Event\FlowRunTerminalEvent;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Only a completed run applies its proposal; a settling failure never reaches the run.
 */
class FlowRunCursorListenerTest extends TestCase {

	/**
	 * Each terminal status settles with the right verdict.
	 *
	 * @return void
	 */
	public function testOnlyACompletedRunApplies(): void {
		$calls = [];
		$ledger = $this->createMock(IncrementalCursorLedger::class);
		$ledger->method('settle')->willReturnCallback(
			static function (string $runUuid, bool $completed) use (&$calls): array {
				$calls[] = [$runUuid, $completed];
				return [];
			}
		);
		$listener = new FlowRunCursorListener(ledger: $ledger, logger: $this->createMock(LoggerInterface::class));

		foreach (['completed', 'failed', 'stopped', 'dead_letter'] as $status) {
			$listener->handle(new FlowRunTerminalEvent(runUuid: 'run-' . $status, status: $status));
		}

		$listener->handle(new Event());

		$this->assertSame(
			[['run-completed', true], ['run-failed', false], ['run-stopped', false], ['run-dead_letter', false]],
			$calls
		);

	}//end testOnlyACompletedRunApplies()

	/**
	 * A completed run in which item writes failed holds the cursor; one without applies it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-a-flow-advances-the-incremental-cursor-only-after-a-successful-run-req-fng-001
	 * @spec openspec/specs/flow-sync-steps/spec.md#scenario-a-failed-write-holds-the-cursor
	 */
	public function testACompletedRunWithFailedWritesHoldsTheCursor(): void {
		$calls = [];
		$ledger = $this->createMock(IncrementalCursorLedger::class);
		$ledger->method('settle')->willReturnCallback(
			static function (string $runUuid, bool $completed) use (&$calls): array {
				$calls[] = [$runUuid, $completed];
				return [];
			}
		);
		$listener = new FlowRunCursorListener(ledger: $ledger, logger: $this->createMock(LoggerInterface::class));

		$listener->handle((new FlowRunTerminalEvent(runUuid: 'run-all-failed', status: 'completed'))->withFailedWrites(count: 445));
		$listener->handle((new FlowRunTerminalEvent(runUuid: 'run-some-failed', status: 'completed'))->withFailedWrites(count: 1));
		$listener->handle((new FlowRunTerminalEvent(runUuid: 'run-clean', status: 'completed'))->withFailedWrites(count: 0));

		$this->assertSame([['run-all-failed', false], ['run-some-failed', false], ['run-clean', true]], $calls);

	}//end testACompletedRunWithFailedWritesHoldsTheCursor()

	/**
	 * A failure to settle is logged, not thrown into the run's own write.
	 *
	 * @return void
	 */
	public function testASettlingFailureIsLoggedNotThrown(): void {
		$ledger = $this->createMock(IncrementalCursorLedger::class);
		$ledger->method('settle')->willThrowException(new RuntimeException('database gone'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error');

		(new FlowRunCursorListener(ledger: $ledger, logger: $logger))->handle(new FlowRunTerminalEvent(runUuid: 'run-1', status: 'completed'));

	}//end testASettlingFailureIsLoggedNotThrown()
}//end class

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Tests\Unit\BackgroundJob;

use OCA\Integriq\BackgroundJob\ExecutionTracePersistJob;
use OCA\Integriq\Service\ExecutionTraceService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The job writes the trace persistLater() queued (integriq#5842).
 *
 * @spec openspec/changes/gateway-trace-save-after-response/specs/execution-trace/spec.md
 */
final class ExecutionTracePersistJobTest extends TestCase {

	/**
	 * The queued payload is handed to persistQueued() unchanged.
	 *
	 * @return void
	 */
	public function testTheQueuedPayloadIsWritten(): void {
		$payload = ['traceId' => 'trace-1', 'status' => 'success', 'steps' => []];
		$traces = $this->createMock(ExecutionTraceService::class);
		$traces->expects($this->once())->method('persistQueued')->with($payload)->willReturn(new ObjectEntity());

		$this->job($traces, $this->createStub(LoggerInterface::class))->run(['payload' => $payload]);
	}//end testTheQueuedPayloadIsWritten()

	/**
	 * An argument without a payload or a traceId is dropped with a log line.
	 *
	 * @return void
	 */
	public function testAMalformedArgumentIsDropped(): void {
		$traces = $this->createMock(ExecutionTraceService::class);
		$traces->expects($this->never())->method('persistQueued');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->exactly(3))->method('warning');

		$job = $this->job($traces, $logger);
		$job->run(null);
		$job->run(['payload' => ['status' => 'success']]);
		$job->run(['payload' => ['traceId' => '']]);
	}//end testAMalformedArgumentIsDropped()

	/**
	 * A failed write is logged with the trace id and does not throw.
	 *
	 * @return void
	 */
	public function testAFailedWriteIsLogged(): void {
		$traces = $this->createStub(ExecutionTraceService::class);
		$traces->method('persistQueued')->willThrowException(new RuntimeException('disk full'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'ExecutionTracePersistJob: failed to persist execution_trace.',
			['traceId' => 'trace-2', 'exception' => 'disk full']
		);

		$this->job($traces, $logger)->run(['payload' => ['traceId' => 'trace-2']]);
	}//end testAFailedWriteIsLogged()

	/**
	 * A small payload fits in a job argument; one larger than every server's
	 * limit does not.
	 *
	 * @return void
	 */
	public function testOnlyAPayloadWithinTheArgumentLimitFits(): void {
		$this->assertTrue(ExecutionTracePersistJob::fits(['traceId' => 'trace-3', 'steps' => []]));
		$this->assertFalse(ExecutionTracePersistJob::fits(['traceId' => 'trace-3', 'steps' => [['output' => str_repeat('x', 40000)]]]));
	}//end testOnlyAPayloadWithinTheArgumentLimitFits()

	/**
	 * The job under test.
	 *
	 * @param ExecutionTraceService $traces The trace service.
	 * @param LoggerInterface       $logger The logger.
	 *
	 * @return ExecutionTracePersistJob The job.
	 */
	private function job(ExecutionTraceService $traces, LoggerInterface $logger): ExecutionTracePersistJob {
		return new ExecutionTracePersistJob($this->createStub(ITimeFactory::class), $traces, $logger);
	}//end job()
}//end class

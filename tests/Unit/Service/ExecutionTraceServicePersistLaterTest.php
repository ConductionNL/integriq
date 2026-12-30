<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\ExecutionTracePersistJob;
use OCA\Integriq\Service\ExecutionTraceService;
use OCA\Integriq\Service\Helper\ExecutionTraceContext;
use OCA\Integriq\Service\Helper\ExecutionTraceContextInterface;
use OCA\Integriq\Service\Helper\TraceEnding;
use OCA\Integriq\Service\Otel\TraceExportQueue;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\Integriq\Tests\Support\LegacyObjectArgs;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * A finished gateway trace is written by a background job, not in the
 * request (integriq#5842); the cases that must stay in the request do.
 *
 * @spec openspec/changes/gateway-trace-save-after-response/specs/execution-trace/spec.md
 */
final class ExecutionTraceServicePersistLaterTest extends TestCase {

	/**
	 * A finished trace is queued with the payload persist() would write, and
	 * nothing is written or exported in the request.
	 *
	 * @return void
	 */
	public function testAFinishedTraceIsQueuedNotWritten(): void {
		$orObjectService = $this->createMock(ORObjectService::class);
		$orObjectService->expects($this->never())->method('saveObject');
		$exportQueue = $this->createMock(TraceExportQueue::class);
		$exportQueue->expects($this->never())->method('queue');

		$queued = [];
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->once())->method('add')->willReturnCallback(
			function (string $job, mixed $argument) use (&$queued): void {
				$queued = [$job, $argument];
			}
		);

		$trace = new ExecutionTraceContext(entryPoint: 'endpoint', entryPointId: 'ep-1', traceId: 'trace-later', triggeredBy: 'http');
		$trace->addStep(type: 'call', name: 'GET /zaken', status: 'success', detail: ['timing' => null]);
		$error = ['message' => 'boom', 'ruleType' => null, 'ruleName' => null];

		$result = $this->service($orObjectService, $jobList, $exportQueue)->persistLater(trace: $trace, ending: new TraceEnding(status: 'failed', error: $error));

		$this->assertTrue($result);
		$this->assertSame(ExecutionTracePersistJob::class, $queued[0]);
		$payload = $queued[1]['payload'];
		$this->assertSame('trace-later', $payload['traceId']);
		$this->assertSame('endpoint', $payload['entryPoint']);
		$this->assertSame('ep-1', $payload['entryPointId']);
		$this->assertSame('failed', $payload['status']);
		$this->assertSame($error, $payload['error']);
		$this->assertSame('http', $payload['triggeredBy']);
		$this->assertSame(['GET /zaken'], array_column($payload['steps'], 'name'));
	}//end testAFinishedTraceIsQueuedNotWritten()

	/**
	 * A running trace (a suspended approval) is written at once, so a later
	 * queued save can never overwrite the resume.
	 *
	 * @return void
	 */
	public function testARunningTraceIsWrittenInTheRequest(): void {
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->never())->method('add');

		$status = null;
		$service = $this->service($this->savingObjectService(status: $status), $jobList);
		$trace = new ExecutionTraceContext(entryPoint: 'endpoint', traceId: 'trace-running');

		$this->assertFalse($service->persistLater(trace: $trace, ending: new TraceEnding(status: 'running')));
		$this->assertSame('running', $status);
	}//end testARunningTraceIsWrittenInTheRequest()

	/**
	 * The approval resume is written in the request, as an update of the
	 * suspended trace.
	 *
	 * @return void
	 */
	public function testAResumeIsWrittenInTheRequest(): void {
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->never())->method('add');

		$status = null;
		$service = $this->service($this->savingObjectService(status: $status), $jobList);
		$trace = new ExecutionTraceContext(entryPoint: 'endpoint', traceId: 'trace-resumed');

		$this->assertFalse($service->persistLater(trace: $trace, ending: new TraceEnding(status: 'success', kind: TraceEnding::RESUME)));
		$this->assertSame('success', $status);
	}//end testAResumeIsWrittenInTheRequest()

	/**
	 * A trace too large for a job argument is written in the request, so no
	 * trace is lost.
	 *
	 * @return void
	 */
	public function testATraceTooLargeForAJobIsWrittenInTheRequest(): void {
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->never())->method('add');

		$status = null;
		$service = $this->service($this->savingObjectService(status: $status), $jobList);
		$trace = new ExecutionTraceContext(entryPoint: 'endpoint', traceId: 'trace-large');
		$trace->addStep(type: 'call', name: 'big', status: 'success', detail: ['output' => str_repeat('x', 40000)]);

		$this->assertFalse($service->persistLater(trace: $trace, ending: new TraceEnding(status: 'success')));
		$this->assertSame('success', $status);
	}//end testATraceTooLargeForAJobIsWrittenInTheRequest()

	/**
	 * Without a job list every trace is written in the request, as before.
	 *
	 * @return void
	 */
	public function testWithoutAJobListTheTraceIsWrittenInTheRequest(): void {
		$status = null;
		$service = $this->service($this->savingObjectService(status: $status), null);

		$this->assertFalse($service->persistLater(trace: new ExecutionTraceContext(entryPoint: 'endpoint'), ending: new TraceEnding(status: 'success')));
		$this->assertSame('success', $status);
	}//end testWithoutAJobListTheTraceIsWrittenInTheRequest()

	/**
	 * The job's write stores the queued payload under its traceId, then
	 * queues the export for that trace and status.
	 *
	 * @return void
	 */
	public function testAQueuedPayloadIsWrittenThenExported(): void {
		$order = [];
		$saved = null;
		$orObjectService = $this->createMock(ORObjectService::class);
		$orObjectService->expects($this->once())->method('saveObject')->willReturnCallback(
			function (...$args) use (&$order, &$saved) {
				$args = LegacyObjectArgs::positional(method: 'saveObject', args: $args);
				$order[] = 'save';
				$saved = $args;
				return ObjectServiceMockBuilder::objectEntity($this, $args[0], 'trace-q');
			}
		);
		$exported = null;
		$exportQueue = $this->createMock(TraceExportQueue::class);
		$exportQueue->expects($this->once())->method('queue')->willReturnCallback(
			function (ExecutionTraceContextInterface $trace, string $status) use (&$order, &$exported): bool {
				$order[] = 'export';
				$exported = [$trace->getTraceId(), $status, $trace->isReplay(), $trace->isDryRun()];
				return true;
			}
		);

		$payload = ['traceId' => 'trace-q', 'entryPoint' => 'endpoint', 'entryPointId' => 'ep-1', 'status' => 'success', 'steps' => [], 'isReplay' => false, 'dryRun' => false];
		$result = $this->service($orObjectService, null, $exportQueue)->persistQueued(payload: $payload);

		$this->assertSame('trace-q', $result->getUuid());
		$this->assertSame(['save', 'export'], $order);
		$this->assertSame($payload, $saved[0]);
		$this->assertContains('trace-q', $saved);
		$this->assertContains('execution_trace', $saved);
		$this->assertSame(['trace-q', 'success', false, false], $exported);
	}//end testAQueuedPayloadIsWrittenThenExported()

	/**
	 * An object service that records the status of the one trace it saves.
	 *
	 * @param string|null $status Receives the saved trace's status.
	 *
	 * @return ORObjectService The mock.
	 */
	private function savingObjectService(?string &$status): ORObjectService {
		$orObjectService = $this->createMock(ORObjectService::class);
		$orObjectService->expects($this->once())->method('saveObject')->willReturnCallback(
			function (...$args) use (&$status) {
				$args = LegacyObjectArgs::positional(method: 'saveObject', args: $args);
				$status = $args[0]['status'];
				return ObjectServiceMockBuilder::objectEntity($this, $args[0], $args[0]['traceId']);
			}
		);

		return $orObjectService;
	}//end savingObjectService()

	/**
	 * The service under test.
	 *
	 * @param ORObjectService       $orObjectService The object service.
	 * @param IJobList|null         $jobList         The job list, or none.
	 * @param TraceExportQueue|null $exportQueue     The export queue, or none.
	 *
	 * @return ExecutionTraceService The service.
	 */
	private function service(ORObjectService $orObjectService, ?IJobList $jobList, ?TraceExportQueue $exportQueue = null): ExecutionTraceService {
		return new ExecutionTraceService(
			$orObjectService,
			$this->createStub(ContainerInterface::class),
			$this->createStub(LoggerInterface::class),
			$exportQueue,
			$jobList
		);
	}//end service()
}//end class

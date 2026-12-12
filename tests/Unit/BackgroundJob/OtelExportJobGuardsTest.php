<?php

/**
 * Unit tests for the early returns of OtelExportJob.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\BackgroundJob
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\BackgroundJob;

use OCA\Integriq\BackgroundJob\OtelExportJob;
use OCA\Integriq\Observability\Otel\OtelExportBreakerInterface;
use OCA\Integriq\Observability\Otel\OtelSettingsInterface;
use OCA\Integriq\Observability\Otel\SpanMapperInterface;
use OCA\Integriq\Observability\Otel\TraceExporterInterface;
use OCA\Integriq\Service\ExecutionTraceServiceInterface;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A malformed argument and a vanished trace send nothing.
 */
#[CoversClass(OtelExportJob::class)]
class OtelExportJobGuardsTest extends TestCase {

	/**
	 * @var ExecutionTraceServiceInterface&MockObject
	 */
	private ExecutionTraceServiceInterface $traces;

	/**
	 * @var TraceExporterInterface&MockObject
	 */
	private TraceExporterInterface $exporter;

	/**
	 * @var OtelSettingsInterface&MockObject
	 */
	private OtelSettingsInterface $settings;

	/**
	 * @var OtelExportBreakerInterface&MockObject
	 */
	private OtelExportBreakerInterface $breaker;

	/**
	 * Build the job over mocks.
	 *
	 * @return OtelExportJob
	 */
	private function job(): OtelExportJob {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1000);

		return new OtelExportJob(
			$time,
			$this->traces,
			$this->createMock(SpanMapperInterface::class),
			$this->exporter,
			$this->settings,
			$this->createMock(IJobList::class),
			$this->createMock(LoggerInterface::class),
			$this->breaker
		);
	}//end job()

	/**
	 * Create the mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->traces   = $this->createMock(ExecutionTraceServiceInterface::class);
		$this->exporter = $this->createMock(TraceExporterInterface::class);
		$this->settings = $this->createMock(OtelSettingsInterface::class);
		$this->breaker  = $this->createMock(OtelExportBreakerInterface::class);
	}//end setUp()

	/**
	 * A non-array argument is read as empty and sends nothing.
	 *
	 * @return void
	 */
	public function testANonArrayArgumentSendsNothing(): void {
		$this->settings->expects($this->never())->method('isEnabled');
		$this->exporter->expects($this->never())->method('export');

		$this->job()->run('t-1');
	}//end testANonArrayArgumentSendsNothing()

	/**
	 * A trace that is gone by the time the job runs is not sent and counts as no failure.
	 *
	 * @return void
	 */
	public function testAVanishedTraceSendsNothing(): void {
		$this->settings->method('isEnabled')->willReturn(true);
		$this->breaker->method('openUntil')->willReturn(0);
		$this->traces->expects($this->once())->method('findForExport')->with('t-1')->willReturn(null);
		$this->exporter->expects($this->never())->method('export');
		$this->breaker->expects($this->never())->method('recordSuccess');
		$this->breaker->expects($this->never())->method('recordFailure');

		$this->job()->run(['traceId' => 't-1', 'attempt' => 0]);
	}//end testAVanishedTraceSendsNothing()
}//end class

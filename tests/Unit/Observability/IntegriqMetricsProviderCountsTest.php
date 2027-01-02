<?php

/**
 * Unit tests for the grouped count metrics of IntegriqMetricsProvider.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Observability
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/prometheus-metrics/spec.md#requirement-sources-gauge-by-type-req-prom-004
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Observability;

use OCA\Integriq\Observability\IntegriqMetricsProvider;
use OCA\OpenRegister\AppHost\Observability\MetricSample;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Tests for `sources_total` and `calls_total`: one sample per value, and a zero
 * placeholder when there is nothing to count.
 *
 * @spec openspec/specs/prometheus-metrics/spec.md#requirement-sources-gauge-by-type-req-prom-004
 */
class IntegriqMetricsProviderCountsTest extends TestCase {

	/**
	 * Build a provider over Source and CallLog objects.
	 *
	 * @param array<int, array<string, mixed>> $sources  The Source objects.
	 * @param array<int, array<string, mixed>> $callLogs The CallLog objects.
	 * @param array<int, array<string, mixed>> $syncLogs The SynchronizationLog objects.
	 *
	 * @return IntegriqMetricsProvider
	 */
	private function provider(array $sources, array $callLogs, array $syncLogs=[]): IntegriqMetricsProvider {
		$objectService = new class($sources, $callLogs, $syncLogs) {
			/**
			 * @param array $sources  Rows for the Source schema.
			 * @param array $callLogs Rows for the CallLog schema.
			 * @param array $syncLogs Rows for the SynchronizationLog schema.
			 */
			public function __construct(private array $sources, private array $callLogs, private array $syncLogs)
			{
			}

			public function searchObjects(array $query, bool $_rbac = true, bool $_multitenancy = true): array
			{
				return match ($query['@self']['schema'] ?? null) {
					10 => $this->sources,
					11 => $this->callLogs,
					12 => $this->syncLogs,
					default => [],
				};
			}
		};

		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('listSchemas')->willReturn([['id' => 10, 'title' => 'Source'], ['id' => 11, 'title' => 'CallLog'], ['id' => 12, 'title' => 'SynchronizationLog']]);
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('findAll')->willReturn([['id' => 3, 'schemas' => [10, 11, 12]]]);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			fn (string $id) => match ($id) {
				'OCA\OpenRegister\Service\ObjectService' => $objectService,
				'OCA\OpenRegister\Db\SchemaMapper' => $schemaMapper,
				'OCA\OpenRegister\Db\RegisterMapper' => $registerMapper,
				default => null,
			}
		);

		return new IntegriqMetricsProvider($container, $this->createMock(LoggerInterface::class));
	}//end provider()

	/**
	 * The label to value map of one metric.
	 *
	 * @param IntegriqMetricsProvider $provider The provider.
	 * @param string                  $name     The metric name.
	 * @param string                  $label    The label key.
	 *
	 * @return array<string, int|float>
	 */
	private function points(IntegriqMetricsProvider $provider, string $name, string $label): array {
		foreach ($provider->metrics() as $sample) {
			if ($sample instanceof MetricSample && $sample->name === $name) {
				$out = [];
				foreach ($sample->samples as $point) {
					$out[$point['labels'][$label]] = $point['value'];
				}

				return $out;
			}
		}

		$this->fail('No MetricSample named ' . $name);
	}//end points()

	/**
	 * Sources are counted per type.
	 *
	 * @spec openspec/specs/prometheus-metrics/spec.md#scenario-sources-counted-per-type
	 *
	 * @return void
	 */
	public function testSourcesAreCountedPerType(): void {
		$sources = [];
		foreach (['json', 'json', 'json', 'json', 'json', 'soap', 'soap', 'xml'] as $type) {
			$sources[] = ['type' => $type];
		}

		$points = $this->points($this->provider($sources, []), 'sources_total', 'type');

		$this->assertSame(['json' => 5, 'soap' => 2, 'xml' => 1], $points);
	}//end testSourcesAreCountedPerType()

	/**
	 * With no sources the family keeps one zero series.
	 *
	 * @spec openspec/specs/prometheus-metrics/spec.md#scenario-no-sources-emits-a-zero-placeholder
	 *
	 * @return void
	 */
	public function testNoSourcesEmitsAZeroPlaceholder(): void {
		$points = $this->points($this->provider([], []), 'sources_total', 'type');

		$this->assertSame(['rest' => 0], $points);
	}//end testNoSourcesEmitsAZeroPlaceholder()

	/**
	 * Calls are counted per status code, and a status seen for the first time appears.
	 *
	 * @spec openspec/specs/prometheus-metrics/spec.md#scenario-calls-counted-per-status-code
	 * @spec openspec/specs/prometheus-metrics/spec.md#scenario-new-status-appears-on-next-scrape
	 *
	 * @return void
	 */
	public function testCallsAreCountedPerStatusCode(): void {
		$calls = array_merge(
			array_fill(0, 3, ['statusCode' => 200]),
			array_fill(0, 2, ['statusCode' => 400]),
			[['statusCode' => 500]],
		);
		$this->assertSame(
			['200' => 3, '400' => 2, '500' => 1],
			$this->points($this->provider([], $calls), 'calls_total', 'status')
		);

		$calls[] = ['statusCode' => 429];
		$this->assertSame(
			['200' => 3, '400' => 2, '500' => 1, '429' => 1],
			$this->points($this->provider([], $calls), 'calls_total', 'status')
		);
	}//end testCallsAreCountedPerStatusCode()

	/**
	 * With no calls the family keeps one zero series.
	 *
	 * @spec openspec/specs/prometheus-metrics/spec.md#scenario-no-calls-emits-a-zero-placeholder
	 *
	 * @return void
	 */
	public function testNoCallsEmitsAZeroPlaceholder(): void {
		$points = $this->points($this->provider([], []), 'calls_total', 'status');

		$this->assertSame(['200' => 0], $points);
	}//end testNoCallsEmitsAZeroPlaceholder()

	/**
	 * Sync log entries are counted per result, and a new failed run adds to the error count.
	 *
	 * @spec openspec/specs/prometheus-metrics/spec.md#scenario-synchronization-counts-and-run-results-exposed
	 * @spec openspec/specs/prometheus-metrics/spec.md#scenario-failed-sync-run-increments-error-count
	 *
	 * @return void
	 */
	public function testSyncRunsAreCountedPerResult(): void {
		$logs = array_merge(
			array_fill(0, 4, ['result' => 'success']),
			array_fill(0, 2, ['result' => 'partial']),
			[['result' => 'error']],
		);
		$this->assertSame(
			['success' => 4, 'partial' => 2, 'error' => 1],
			$this->points($this->provider([], [], $logs), 'synchronization_runs_total', 'status')
		);

		$logs[] = ['result' => 'error'];
		$this->assertSame(
			2,
			$this->points($this->provider([], [], $logs), 'synchronization_runs_total', 'status')['error']
		);
	}//end testSyncRunsAreCountedPerResult()

	/**
	 * With no sync logs the family keeps one zero series.
	 *
	 * @spec openspec/specs/prometheus-metrics/spec.md#scenario-no-sync-logs-emit-a-zero-placeholder
	 *
	 * @return void
	 */
	public function testNoSyncLogsEmitAZeroPlaceholder(): void {
		$points = $this->points($this->provider([], []), 'synchronization_runs_total', 'status');

		$this->assertSame(['success' => 0], $points);
	}//end testNoSyncLogsEmitAZeroPlaceholder()
}//end class

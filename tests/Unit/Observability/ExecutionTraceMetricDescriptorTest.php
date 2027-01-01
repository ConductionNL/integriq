<?php

/**
 * The traces_total counter is declared in the manifest, grouped by trace status.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Observability
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/execution-trace/spec.md#requirement-traces_total-prometheus-counter-via-the-apphost-observability-engine-req-008
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Observability;

use PHPUnit\Framework\TestCase;

/**
 * The metrics endpoint is rendered by the shared AppHost engine from the
 * manifest, so the scenario "traces_total is emitted per status" holds exactly
 * when the manifest declares a counter that counts execution traces, grouped by
 * their status, and the status values the scenario counts exist on the schema.
 */
class ExecutionTraceMetricDescriptorTest extends TestCase {

	/**
	 * The metric descriptors the manifest declares, keyed by name.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function metrics(): array {
		$manifest = json_decode((string) file_get_contents(__DIR__ . '/../../../src/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
		$byName   = [];
		foreach ($manifest['observability']['metrics'] as $metric) {
			$byName[$metric['name']] = $metric;
		}

		return $byName;
	}

	/**
	 * A counter named traces_total counts execution_trace objects per status.
	 *
	 * @return void
	 */
	public function testTracesTotalCountsExecutionTracesByStatus(): void {
		$metrics = $this->metrics();

		$this->assertArrayHasKey('traces_total', $metrics);
		$this->assertSame('counter', $metrics['traces_total']['type']);
		$this->assertSame('execution_trace', $metrics['traces_total']['source']['schema']);
		$this->assertSame(['status'], $metrics['traces_total']['source']['groupBy']);
	}

	/**
	 * The statuses the scenario counts (success, failed, running) are real values of the schema.
	 *
	 * @return void
	 */
	public function testGroupedStatusValuesExistOnTheTraceSchema(): void {
		$fragment = json_decode((string) file_get_contents(__DIR__ . '/../../../lib/Settings/register.d/execution-trace-observability.json'), true, 512, JSON_THROW_ON_ERROR);
		$schema   = $fragment['components']['schemas']['execution_trace'];

		$statuses = $schema['properties']['status']['enum'];
		foreach (['success', 'failed', 'running'] as $status) {
			$this->assertContains($status, $statuses);
		}
	}

	/**
	 * Every other counter the manifest declares is not overwritten by traces_total.
	 *
	 * @return void
	 */
	public function testTracesTotalIsDeclaredOnce(): void {
		$manifest = json_decode((string) file_get_contents(__DIR__ . '/../../../src/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
		$names    = array_column($manifest['observability']['metrics'], 'name');

		$this->assertSame(1, count(array_keys($names, 'traces_total', true)));
	}
}

<?php

/**
 * The execution_trace retention rules, as the register declares them.
 *
 * OpenRegister's retention rebase evaluates `x-openregister-archival.retention`
 * per object: the first rule whose condition holds sets `expires`, else the
 * default. This test reads the merged descriptor and picks the rule the same
 * way for the two traces the scenarios name.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Settings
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
 * @spec openspec/specs/execution-trace/spec.md#requirement-retention-bounded-trace-persistence-req-009
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use OCA\Integriq\Tests\Helpers\RegisterSchemaValidator;
use PHPUnit\Framework\TestCase;

/**
 * Success traces keep 7 days, dry runs 1 day, the rest 30.
 */
class ExecutionTraceRetentionRulesTest extends TestCase {

	/**
	 * The declared retention block of execution_trace.
	 *
	 * @return array<string,mixed>
	 */
	private function retention(): array {
		$schema = RegisterSchemaValidator::descriptor()['components']['schemas']['execution_trace'];

		return $schema['x-openregister-archival']['retention'];
	}

	/**
	 * Whether a declared condition (`field == value` joined by AND) holds for a trace.
	 *
	 * @param string              $condition The condition.
	 * @param array<string,mixed> $trace     The trace.
	 *
	 * @return bool
	 */
	private function holds(string $condition, array $trace): bool {
		foreach (explode(' AND ', $condition) as $clause) {
			$this->assertMatchesRegularExpression('/^\w+ == (\'[^\']*\'|true|false)$/', $clause, 'A clause this test cannot read: ' . $clause);
			[$field, $literal] = explode(' == ', $clause);
			$expected = match ($literal) {
				'true' => true,
				'false' => false,
				default => trim($literal, "'"),
			};
			if (($trace[$field] ?? null) !== $expected) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The retention the declaration gives a trace: the first rule that holds, else the default.
	 *
	 * @param array<string,mixed> $trace The trace.
	 *
	 * @return string
	 */
	private function retentionFor(array $trace): string {
		$retention = $this->retention();
		foreach ($retention['rules'] as $rule) {
			if ($this->holds(condition: $rule['condition'], trace: $trace) === true) {
				return $rule['retention'];
			}
		}

		return $retention['default'];
	}

	/**
	 * A successful trace that is no dry run keeps 7 days; a failed one the 30-day default.
	 *
	 * @spec openspec/specs/execution-trace/spec.md#scenario-a-successful-non-replay-trace-expires-after-7-days
	 *
	 * @return void
	 */
	public function testASuccessfulNonReplayTraceKeepsSevenDays(): void {
		$this->assertSame('P7D', $this->retentionFor(trace: ['status' => 'success', 'dryRun' => false]));
		$this->assertSame('P30D', $this->retentionFor(trace: ['status' => 'failed', 'dryRun' => false]));
	}

	/**
	 * A dry-run trace keeps 1 day, whatever its status.
	 *
	 * @spec openspec/specs/execution-trace/spec.md#scenario-a-dry-run-preview-trace-expires-after-1-day
	 *
	 * @return void
	 */
	public function testADryRunTraceKeepsOneDay(): void {
		$this->assertSame('P1D', $this->retentionFor(trace: ['status' => 'success', 'dryRun' => true]));
		$this->assertSame('P1D', $this->retentionFor(trace: ['status' => 'failed', 'dryRun' => true]));
	}
}

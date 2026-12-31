<?php

/**
 * The execution_trace retention rules are ones OpenRegister can evaluate.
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
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use DateInterval;
use DateTimeImmutable;
use OCA\Integriq\Tests\Helpers\RegisterSchemaValidator;
use OCA\OpenRegister\Service\Archival\RetentionConditionEvaluator;
use PHPUnit\Framework\TestCase;

/**
 * OpenRegister's archival cron reads a retention rule's condition as ONE
 * comparison, `<field> <op> <literal>`, takes the first rule that matches and
 * skips a malformed one with a warning. A rule written as
 * `status == 'success' AND dryRun == false` is malformed under that grammar:
 * it never matched, so a successful trace kept the 30-day default instead of
 * the 7 days the execution-trace spec promises.
 */
class ExecutionTraceRetentionRulesTest extends TestCase {

	/**
	 * OpenRegister's condition grammar: one field, one operator, one literal.
	 *
	 * The literal is a quoted string, true, false, null or a number.
	 *
	 * @var string
	 */
	private const CONDITION = '/^\s*[A-Za-z_][A-Za-z0-9_]*\s*(<=|>=|==|!=|<|>)\s*'
		. '(\'[^\']*\'|"[^"]*"|true|false|null|-?\d+(\.\d+)?)\s*$/i';

	/**
	 * The retention block of the merged execution_trace schema.
	 *
	 * @return array<string, mixed> The `retention` block.
	 */
	private function retention(): array {
		$schemas = RegisterSchemaValidator::descriptor()['components']['schemas'];
		$this->assertArrayHasKey('execution_trace', $schemas);

		return $schemas['execution_trace']['x-openregister-archival']['retention'];
	}//end retention()

	/**
	 * Every rule condition is one comparison OpenRegister can parse.
	 *
	 * @return void
	 */
	public function testEveryRuleIsOneComparisonOpenRegisterCanParse(): void {
		$rules = $this->retention()['rules'];
		$this->assertNotEmpty($rules);

		foreach ($rules as $rule) {
			$this->assertMatchesRegularExpression(self::CONDITION, $rule['condition'], 'OpenRegister skips this rule as malformed');
		}

	}//end testEveryRuleIsOneComparisonOpenRegisterCanParse()

	/**
	 * The expiry a trace row gets, by OpenRegister's own condition evaluator and
	 * its first-match rule.
	 *
	 * @param array<string, mixed> $row The trace row.
	 * @param DateTimeImmutable $created When the trace was created.
	 *
	 * @return DateTimeImmutable The expiry.
	 */
	private function expiresAt(array $row, DateTimeImmutable $created): DateTimeImmutable {
		$retention = $this->retention();
		$evaluator = new RetentionConditionEvaluator();

		$duration = $retention['default'];
		foreach ($retention['rules'] as $rule) {
			if ($evaluator->evaluate($rule['condition'], $row) === true) {
				$duration = $rule['retention'];
				break;
			}
		}

		return $created->add(new DateInterval($duration));
	}//end expiresAt()

	/**
	 * A successful trace that is not a dry run expires 7 days after it was created.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/execution-trace/spec.md#scenario-a-successful-non-replay-trace-expires-after-7-days
	 */
	public function testASuccessfulNonDryRunTraceExpiresAfterSevenDays(): void {
		$this->requireEvaluator();
		$created = new DateTimeImmutable('2026-12-01T10:00:00+00:00');

		$this->assertEquals(
			new DateTimeImmutable('2026-12-08T10:00:00+00:00'),
			$this->expiresAt(['status' => 'success', 'dryRun' => false], $created)
		);
		// A failed trace keeps the longer default.
		$this->assertEquals(
			new DateTimeImmutable('2026-12-31T10:00:00+00:00'),
			$this->expiresAt(['status' => 'failed', 'dryRun' => false], $created)
		);

	}//end testASuccessfulNonDryRunTraceExpiresAfterSevenDays()

	/**
	 * A dry-run trace expires 1 day after it was created, whatever its status.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/execution-trace/spec.md#scenario-a-dry-run-preview-trace-expires-after-1-day
	 */
	public function testADryRunTraceExpiresAfterOneDay(): void {
		$this->requireEvaluator();
		$created = new DateTimeImmutable('2026-12-01T10:00:00+00:00');

		foreach (['success', 'failed'] as $status) {
			$this->assertEquals(
				new DateTimeImmutable('2026-12-02T10:00:00+00:00'),
				$this->expiresAt(['status' => $status, 'dryRun' => true], $created),
				$status
			);
		}

	}//end testADryRunTraceExpiresAfterOneDay()

	/**
	 * Load OpenRegister's condition evaluator from a checkout, or skip.
	 *
	 * The evaluator is a standalone class, so requiring its one file is enough.
	 *
	 * @return void
	 */
	private function requireEvaluator(): void {
		if (class_exists(RetentionConditionEvaluator::class) === true) {
			return;
		}

		foreach ([getenv('INTEGRIQ_OPENREGISTER_SRC'), dirname(__DIR__, 4) . '/openregister'] as $source) {
			$file = $source . '/lib/Service/Archival/RetentionConditionEvaluator.php';
			if (is_string($source) === true && $source !== '' && is_file($file) === true) {
				require_once $file;
				return;
			}
		}

		$this->markTestSkipped('OpenRegister\'s retention evaluator is needed: set INTEGRIQ_OPENREGISTER_SRC to an OpenRegister checkout.');
	}//end requireEvaluator()
}//end class

<?php

/**
 * ExchangeRecurrence and the run rule that lets a recurring job run again.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Exchange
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

namespace OCA\Integriq\Tests\Unit\Service\Exchange;

use OCA\Integriq\Service\Exchange\ExchangeJobRequest;
use OCA\Integriq\Service\Exchange\ExchangeRecurrence;
use OCA\Integriq\Service\Exchange\ExchangeRunRules;
use PHPUnit\Framework\TestCase;

/**
 * A class-roster import may run every day on its own.
 */
class ExchangeRecurrenceTest extends TestCase {

	/**
	 * Daily is accepted for a class-roster import only; no recurrence is always accepted.
	 *
	 * @return void
	 */
	public function testOnlyAClassRosterImportMayRunDaily(): void {
		$rules = new ExchangeRecurrence();

		$this->assertNull($rules->refusal(request: self::request(target: 'class-roster', direction: 'import', scope: ['recurrence' => 'daily'])));
		$this->assertNull($rules->refusal(request: self::request(target: 'bron-rod', direction: 'export', scope: ['berichtsoort' => 'schooladvies'])));
		$other = $rules->refusal(request: self::request(target: 'bron-rod', direction: 'export', scope: ['recurrence' => 'daily']));
		$this->assertSame('recurrence-unsupported', $other['code']);
		$hourly = $rules->refusal(request: self::request(target: 'class-roster', direction: 'import', scope: ['recurrence' => 'hourly']));
		$this->assertSame('recurrence-unsupported', $hourly['code']);
		$listed = $rules->refusal(request: self::request(target: 'class-roster', direction: 'import', scope: ['recurrence' => ['daily']]));
		$this->assertSame('recurrence-unsupported', $listed['code']);

	}//end testOnlyAClassRosterImportMayRunDaily()

	/**
	 * A daily scope makes a job that keeps running; any other scope a single run.
	 *
	 * @return void
	 */
	public function testTheJobFieldsFollowTheScope(): void {
		$rules = new ExchangeRecurrence();

		$this->assertSame(['interval' => 86400, 'singleRun' => false], $rules->jobFields(scope: ['recurrence' => 'daily']));
		$this->assertSame(['interval' => 0, 'singleRun' => true], $rules->jobFields(scope: []));

	}//end testTheJobFieldsFollowTheScope()

	/**
	 * A stored job recurs only when its scope says daily and it is not single-run.
	 *
	 * @return void
	 */
	public function testAJobRecursOnlyWhenScopeAndJobAgree(): void {
		$rules = new ExchangeRecurrence();

		$this->assertTrue($rules->recurs(data: ['exchangeScope' => ['recurrence' => 'daily'], 'singleRun' => false]));
		$this->assertFalse($rules->recurs(data: ['exchangeScope' => ['recurrence' => 'daily'], 'singleRun' => true]));
		$this->assertFalse($rules->recurs(data: ['exchangeScope' => ['recurrence' => 'daily']]));
		$this->assertFalse($rules->recurs(data: ['exchangeScope' => [], 'singleRun' => false]));

	}//end testAJobRecursOnlyWhenScopeAndJobAgree()

	/**
	 * A day later the recurring class-roster job runs again, whatever its last
	 * run ended in; a single-run job does not, and neither does a run still going.
	 *
	 * @return void
	 */
	public function testARecurringJobRunsAgainAfterItsLastRunEnded(): void {
		$rules = new ExchangeRunRules();
		$daily = ['exchangeScope' => ['recurrence' => 'daily'], 'singleRun' => false];

		foreach (['succeeded', 'partial', 'failed', 'refused'] as $status) {
			$this->assertNull($rules->notQueued(data: array_merge($daily, ['exchangeStatus' => $status])), $status);
		}

		$this->assertNotNull($rules->notQueued(data: array_merge($daily, ['exchangeStatus' => 'running'])));
		$this->assertNotNull($rules->notQueued(data: ['exchangeScope' => [], 'singleRun' => true, 'exchangeStatus' => 'succeeded']));

	}//end testARecurringJobRunsAgainAfterItsLastRunEnded()

	/**
	 * A recurring run that has been running for more than a day died; a fresh run, a single-run job and a job that is not running did not.
	 *
	 * @return void
	 */
	public function testOnlyARecurringRunOlderThanADayIsAbandoned(): void {
		$rules = new ExchangeRunRules();
		$now   = new \DateTimeImmutable('2026-12-28T12:00:00+00:00');
		$daily = ['exchangeScope' => ['recurrence' => 'daily'], 'singleRun' => false, 'exchangeStatus' => 'running'];

		$this->assertTrue($rules->abandoned(data: array_merge($daily, ['startedAt' => '2026-12-26T12:00:00+00:00']), now: $now));
		$this->assertFalse($rules->abandoned(data: array_merge($daily, ['startedAt' => '2026-12-28T11:00:00+00:00']), now: $now));
		$this->assertFalse($rules->abandoned(data: array_merge($daily, ['startedAt' => 'not a date']), now: $now));
		$this->assertFalse($rules->abandoned(data: array_merge($daily, ['singleRun' => true, 'startedAt' => '2026-12-26T12:00:00+00:00']), now: $now));
		$this->assertFalse($rules->abandoned(data: array_merge($daily, ['exchangeStatus' => 'failed', 'startedAt' => '2026-12-26T12:00:00+00:00']), now: $now));
		$this->assertNull($rules->notQueued(data: array_merge($daily, ['startedAt' => '2026-12-26T12:00:00+00:00']), now: $now));
		$this->assertNotNull($rules->notQueued(data: array_merge($daily, ['startedAt' => '2026-12-28T11:00:00+00:00']), now: $now));

	}//end testOnlyARecurringRunOlderThanADayIsAbandoned()

	/**
	 * The dead run is recorded as failed with a reason that names its start.
	 *
	 * @return void
	 */
	public function testTheDeadRunIsRecordedAsFailed(): void {
		$data = (new ExchangeRunRules())->recordedAsFailed(data: ['exchangeStatus' => 'running', 'startedAt' => '2026-12-26T12:00:00+00:00']);

		$this->assertSame('failed', $data['exchangeStatus']);
		$this->assertSame('The run that started at 2026-12-26T12:00:00+00:00 did not finish.', $data['exchangeError']);

	}//end testTheDeadRunIsRecordedAsFailed()

	/**
	 * A request for a target and direction with a scope.
	 *
	 * @param string              $target    The exchange target.
	 * @param string              $direction The direction.
	 * @param array<string,mixed> $scope     The scope.
	 *
	 * @return ExchangeJobRequest
	 */
	private static function request(string $target, string $direction, array $scope): ExchangeJobRequest {
		$request            = new ExchangeJobRequest();
		$request->target    = $target;
		$request->direction = $direction;
		$request->scope     = $scope;
		return $request;
	}//end request()
}//end class

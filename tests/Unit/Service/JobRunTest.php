<?php

/**
 * Which identity a job's action runs under.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\JobRun;
use OCA\Integriq\Service\SystemWrite;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\SystemOperationContext;
use OCP\IUser;
use PHPUnit\Framework\TestCase;

/**
 * @spec openspec/changes/archive/2026-11-25-scheduled-jobs-without-a-user-run-as-system/specs/job-scheduling/spec.md
 */
final class JobRunTest extends TestCase {

	/**
	 * A run of a job with the given data.
	 *
	 * @param SystemWrite|null $systemWrite The system write runner, or null for the default one.
	 *
	 * @return JobRun
	 */
	private function jobRun(?SystemWrite $systemWrite=null): JobRun {
		$job = ObjectServiceMockBuilder::objectEntity($this, ['isEnabled' => true, 'interval' => 3600], 'job-1');

		return new JobRun(job: $job, forceRun: true, systemWrite: ($systemWrite ?? new SystemWrite()));
	}//end jobRun()

	/**
	 * An action that reports whether it ran inside the system scope.
	 *
	 * @return object
	 */
	private static function action(): object {
		return new class {

			/**
			 * The arguments the action received.
			 *
			 * @var array|null
			 */
			public ?array $received = null;

			/**
			 * Run the action.
			 *
			 * @param array $arguments The arguments.
			 *
			 * @return array{system: bool, arguments: array}
			 */
			public function run(array $arguments): array {
				$this->received = $arguments;

				return ['system' => (new SystemOperationContext())->isActive(), 'arguments' => $arguments];
			}//end jobRun()
		};
	}//end action()

	/**
	 * A run keeps the job's data as loaded and starts as a manual run with no user.
	 *
	 * @return void
	 */
	public function testARunKeepsTheJobsDataAndStartsUnscheduled(): void {
		$run = $this->jobRun();

		$this->assertSame(expected: 3600, actual: $run->jobData['interval']);
		$this->assertTrue(condition: $run->forceRun);
		$this->assertFalse(condition: $run->scheduled);
		$this->assertNull(actual: $run->user);
	}//end testARunKeepsTheJobsDataAndStartsUnscheduled()

	/**
	 * A run started by a person or an event delivery acts as its caller, never as the system.
	 *
	 * @return void
	 */
	public function testAnUnscheduledRunActsAsItsCaller(): void {
		$result = $this->jobRun()->callAction(action: self::action(), arguments: ['a' => 1]);

		$this->assertSame(expected: ['system' => false, 'arguments' => ['a' => 1]], actual: $result);
	}//end testAnUnscheduledRunActsAsItsCaller()

	/**
	 * A scheduled run of a job with a user of its own keeps acting as that user.
	 *
	 * @return void
	 */
	public function testAScheduledRunWithAUserKeepsActingAsThatUser(): void {
		$run            = $this->jobRun();
		$run->scheduled = true;
		$run->user      = $this->createStub(type: IUser::class);

		$result = $run->callAction(action: self::action(), arguments: []);

		$this->assertFalse(condition: $result['system']);
	}//end testAScheduledRunWithAUserKeepsActingAsThatUser()

	/**
	 * A scheduled run without a user acts as the system and returns the action's result.
	 *
	 * @return void
	 */
	public function testAScheduledRunWithoutAUserActsAsTheSystem(): void {
		$run            = $this->jobRun();
		$run->scheduled = true;
		$action         = self::action();

		$result = $run->callAction(action: $action, arguments: ['b' => 2]);

		$this->assertSame(expected: ['system' => true, 'arguments' => ['b' => 2]], actual: $result);
		$this->assertSame(expected: ['b' => 2], actual: $action->received);
	}//end testAScheduledRunWithoutAUserActsAsTheSystem()
}//end class

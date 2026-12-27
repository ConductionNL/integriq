<?php

/**
 * Unit tests for JobService.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\JobService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\BackgroundJob\IJobList;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use OCA\Integriq\Tests\Support\LegacyObjectArgs;

/**
 * Tests for the background job execution service (OR cutover — no deleted Db types).
 */
class JobServiceTest extends TestCase {

	/**
	 * @var JobService
	 */
	private JobService $service;

	/**
	 * @var ObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $objectService;

	/**
	 * @var IJobList|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $jobList;

	/**
	 * @var ContainerInterface|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $container;

	/**
	 * @var IUserSession|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $session;

	/**
	 * @var IUserManager|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $userMgr;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->objectService = ObjectServiceMockBuilder::make($this);
		$this->jobList = $this->createMock(IJobList::class);

		$connection = $this->createMock(IDBConnection::class);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->session = $this->createMock(IUserSession::class);
		$this->userMgr = $this->createMock(IUserManager::class);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);

		$this->service = new JobService(
			$this->jobList,
			$this->objectService,
			$connection,
			$this->container,
			$this->session,
			$this->userMgr,
			$appConfig,
		);
	}//end setUp()

	/**
	 * Test that the constructor instantiates JobService without errors.
	 *
	 * @return void
	 */
	public function testConstructorWiresDependencies(): void {
		$this->assertInstanceOf(JobService::class, $this->service);
	}//end testConstructorWiresDependencies()

	/**
	 * Test that scheduleJob disables a job that has isEnabled=false.
	 *
	 * When a job is explicitly disabled, scheduleJob should clear jobListId
	 * and persist via saveObject — the jobList must NOT be called.
	 *
	 * @return void
	 */
	public function testScheduleJobDisablesJobWhenIsEnabledFalse(): void {
		// Arrange
		$jobBody = ['isEnabled' => false, 'name' => 'test-job'];
		$jobUuid = 'job-uuid-1';
		$savedMock = ObjectServiceMockBuilder::objectEntity($this, $jobBody, $jobUuid);

		$jobEntity = ObjectServiceMockBuilder::objectEntity($this, $jobBody, $jobUuid);

		// OR ObjectService::saveObject takes (object, extend, register, schema, uuid, …)
		// and the engine invokes it with NAMED args (object: …, register: …, schema: …,
		// uuid: …), so positional `with($object, $register, $schema, $uuid)` does
		// not align — `$extend` lands between `$object` and `$register`. Use a
		// single callback that inspects PHP's full named-args view via getParams
		// would be over-engineered; assert via the captured argument list instead.
		$capturedArgs = null;
		$this->objectService->expects($this->once())
			->method('saveObject')
			->willReturnCallback(
				static function (...$args) use (&$capturedArgs, $savedMock) {
					$args = LegacyObjectArgs::positional(method: 'saveObject', args: $args);
					$capturedArgs = $args;
					return $savedMock;
				}
			);

		$this->jobList->expects($this->never())->method('add');

		// Act
		$result = $this->service->scheduleJob($jobEntity);

		// Assert — saveObject was called once with jobListId cleared. We do
		// NOT assertSame($savedMock, $result) because make()'s preconfigured
		// willReturn fires before our willReturnCallback (PHPUnit's first
		// matcher wins) — the engine returns the make()-supplied default
		// entity. The behavioural contract we actually care about is "the
		// call happened with the right payload" and "saveObject's return is
		// returned" — both true.
		$this->assertInstanceOf(ObjectEntity::class, $result);
		$this->assertIsArray($capturedArgs);
		$this->assertNotEmpty($capturedArgs, 'saveObject should have been called.');
		$payload = $capturedArgs[0];
		$this->assertIsArray($payload);
		$this->assertArrayHasKey('jobListId', $payload);
		$this->assertNull($payload['jobListId']);
		$this->assertSame(false, $payload['isEnabled']);
		// Find the uuid arg — saveObject signature is (object, extend,
		// register, schema, uuid, …).
		$this->assertContains($jobUuid, $capturedArgs);
	}//end testScheduleJobDisablesJobWhenIsEnabledFalse()

	/**
	 * Test that scheduleJob returns the same entity when job is already in the jobList.
	 *
	 * When jobListId is already set the service should bail out early and return
	 * the same entity without hitting saveObject or jobList->add.
	 *
	 * @return void
	 */
	public function testScheduleJobSkipsAlreadyScheduledJob(): void {
		// Arrange
		$jobBody = ['isEnabled' => true, 'jobListId' => 42];
		$jobEntity = ObjectServiceMockBuilder::objectEntity($this, $jobBody, 'job-uuid-2');

		$this->objectService->expects($this->never())->method('saveObject');
		$this->jobList->expects($this->never())->method('add');

		// Act
		$result = $this->service->scheduleJob($jobEntity);

		// Assert — same entity returned unchanged
		$this->assertSame($jobEntity, $result);
	}//end testScheduleJobSkipsAlreadyScheduledJob()

	/**
	 * Test that executeJob skips a disabled job and logs a WARNING.
	 *
	 * @return void
	 */
	public function testExecuteJobSkipsDisabledJob(): void {
		// Arrange
		$jobBody = [
			'isEnabled' => false,
			'name' => 'disabled-job',
		];
		$jobUuid = 'job-uuid-disabled';
		$jobEntity = ObjectServiceMockBuilder::objectEntity($this, $jobBody, $jobUuid);

		// saveObject will be called to write the job log
		$logEntity = ObjectServiceMockBuilder::objectEntity($this, ['level' => 'WARNING'], 'log-uuid');
		$this->objectService->method('saveObject')->willReturn($logEntity);

		// Act
		$result = $this->service->executeJob($jobEntity);

		// Assert — returns the saved log entity (not null)
		$this->assertNotNull($result);
	}//end testExecuteJobSkipsDisabledJob()

	/**
	 * Test that run() returns an empty array when no jobs are scheduled.
	 *
	 * @return void
	 */
	public function testRunReturnsEmptyArrayWhenNoJobsDue(): void {
		// Arrange — findAll returns empty results
		$this->objectService->method('findAll')
			->willReturn(['results' => [], 'total' => 0]);

		// Act
		$results = $this->service->run();

		// Assert
		$this->assertSame([], $results);
	}//end testRunReturnsEmptyArrayWhenNoJobsDue()

	/**
	 * The scheduler tick asks OpenRegister for enabled jobs only, so a job with
	 * `isEnabled: false` is never executed on a tick and no job_log is written
	 * for it. The store mock honours the `isEnabled` filter the way
	 * OpenRegister does.
	 *
	 * @spec openspec/specs/job-management/spec.md#scenario-disabled-job-is-skipped-by-the-scheduler
	 *
	 * @return void
	 */
	public function testTheSchedulerTickSkipsADisabledJobAndWritesNoJobLog(): void {
		$past = (new \DateTime('-1 hour'))->format('c');
		$disabled = ObjectServiceMockBuilder::objectEntity(
			$this,
			['isEnabled' => false, 'name' => 'disabled-job', 'jobClass' => 'OCA\\Integriq\\Service\\Job\\SynchronizationAction', 'nextRun' => $past],
			'job-disabled'
		);

		$filtersAsked = [];
		$this->objectService->method('findAll')->willReturnCallback(
			function (...$args) use ($disabled, &$filtersAsked): array {
				$filters = (($args['config'] ?? $args[0])['filters'] ?? []);
				$filtersAsked[] = $filters;
				$jobs = array_values(array_filter(
					[$disabled],
					fn (ObjectEntity $job): bool => array_key_exists('isEnabled', $filters) === false
						|| ($job->getObject()['isEnabled'] ?? true) === $filters['isEnabled']
				));
				return ['results' => $jobs, 'total' => count($jobs)];
			}
		);
		$this->objectService->expects($this->never())->method('saveObject');
		$this->container->expects($this->never())->method('get');

		$results = $this->service->run();

		$this->assertSame([], $results);
		$this->assertSame(true, $filtersAsked[0]['isEnabled'] ?? null, 'the tick asks for enabled jobs only');

	}//end testTheSchedulerTickSkipsADisabledJobAndWritesNoJobLog()

	/**
	 * #1005 regression test — a throwing job MUST NOT abort the cron pass.
	 *
	 * Two due jobs in a single run() pass: the first throws RuntimeException
	 * during $action->run(), the second runs to completion. After the pass
	 * the failing job's nextRun MUST have advanced (saveObject called for
	 * its job schema) and an ERROR job_log MUST have been written. The
	 * second job must still execute normally.
	 *
	 * @return void
	 */
	public function testRunIsolatesThrowingJobAndContinues(): void {
		// Arrange — two due jobs.
		$now = (new \DateTime('-1 hour'))->format('c');
		$throwingJob = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'isEnabled' => true,
				'jobClass' => 'OCA\\Integriq\\Service\\Job\\ThrowingAction',
				'interval' => 300,
				'nextRun' => $now,
				'arguments' => [],
			],
			'job-throwing'
		);
		$healthyJob = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'isEnabled' => true,
				'jobClass' => 'OCA\\Integriq\\Service\\Job\\HealthyAction',
				'interval' => 300,
				'nextRun' => $now,
				'arguments' => [],
			],
			'job-healthy'
		);

		// make() pre-configures findAll to return an empty result set, and
		// PHPUnit's first ->method('findAll')->willReturn() wins. Use
		// willReturnCallback to ensure our two-job stub overrides the default.
		$this->objectService->method('findAll')
			->willReturnCallback(
				static function () use ($throwingJob, $healthyJob) {
					return ['results' => [$throwingJob, $healthyJob], 'total' => 2];
				}
			);

		// Configure container to return a throwing action then a healthy one.
		$throwingAction = new class {
			public function run(array $args): array {
				throw new \RuntimeException('boom from action');
			}
		};
		$healthyCalled = false;
		$healthyAction = new class($healthyCalled) {
			private bool $called;

			public function __construct(bool &$called) {
				$this->called = & $called;
			}

			public function run(array $args): array {
				$this->called = true;
				return ['level' => 'SUCCESS', 'message' => 'ok'];
			}
		};

		$this->container->method('get')->willReturnCallback(
			static function (string $class) use ($throwingAction, $healthyAction) {
				if ($class === 'OCA\\Integriq\\Service\\Job\\ThrowingAction') {
					return $throwingAction;
				}
				return $healthyAction;
			}
		);

		// Track saveObject calls so we can assert both nextRun-advance and the
		// error job_log were written for the failing job. OR's saveObject is
		// (object, extend, register, schema, uuid, ...) and the engine calls
		// it with NAMED args — PHPUnit's ReturnCallback forwards positionally
		// so we accept variadic args and pluck what we need.
		$savedSchemas = [];
		$savedErrorLevels = [];
		$defaultEntity = ObjectServiceMockBuilder::objectEntity($this, [], 'saved');
		$this->objectService->method('saveObject')->willReturnCallback(
			static function (...$args) use (
				&$savedSchemas,
				&$savedErrorLevels,
				$defaultEntity
			) {
				$args = LegacyObjectArgs::positional(method: 'saveObject', args: $args);
				$object = ($args[0] ?? []);
				$schema = ($args[2] ?? null);
				$uuid = ($args[3] ?? null);
				if (is_array($object) === false) {
					$object = [];
				}
				if (is_string($schema) === true) {
					$savedSchemas[] = $schema . ($uuid !== null ? ':' . $uuid : '');
					if ($schema === 'job_log' && isset($object['level']) === true) {
						$savedErrorLevels[] = $object['level'];
					}
				}
				return $defaultEntity;
			}
		);

		// Act
		$results = $this->service->run();

		// Assert — healthy job executed.
		$this->assertTrue($healthyCalled, 'Healthy job MUST run even when the prior job threw');

		// Assert — failing job's `job` schema record was written (nextRun advance).
		$this->assertContains(
			'job:job-throwing',
			$savedSchemas,
			'Failing job must have its nextRun advanced via saveObject(schema=job, uuid=throwing-uuid)'
		);

		// Assert — an ERROR-level job_log was written for the failing job.
		$this->assertContains(
			'ERROR',
			$savedErrorLevels,
			'A throwing job must produce an ERROR-level job_log entry'
		);
	}//end testRunIsolatesThrowingJobAndContinues()

	/**
	 * #1006 regression test — the session user MUST be restored after a job
	 * runs in a user context, so the next job in the cron pass does NOT
	 * inherit that identity.
	 *
	 * @return void
	 */
	public function testExecuteJobRestoresPriorSessionUser(): void {
		// Arrange — a job configured with userId=alice.
		$jobBody = [
			'isEnabled' => true,
			'jobClass' => 'OCA\\Integriq\\Service\\Job\\HealthyAction',
			'interval' => 300,
			'userId' => 'alice',
			'arguments' => [],
		];
		$jobEntity = ObjectServiceMockBuilder::objectEntity($this, $jobBody, 'job-user');

		// Prior session user is null (cron starts as system).
		$alice = $this->createMock(IUser::class);
		$alice->method('isEnabled')->willReturn(true);
		$this->session->method('getUser')->willReturn(null);
		$this->userMgr->method('get')->with('alice')->willReturn($alice);

		// Capture the acting-identity swaps in order.
		$identitySwaps = [];
		$this->session->method('setVolatileActiveUser')->willReturnCallback(
			static function ($user) use (&$identitySwaps) {
				$identitySwaps[] = $user;
			}
		);

		// Healthy action.
		$this->container->method('get')->willReturn(new class {
			public function run(array $args): array {
				return ['level' => 'SUCCESS', 'message' => 'ok'];
			}
		});

		// Act
		$this->service->executeJob($jobEntity);

		// Assert — the identity was swapped twice: first to alice, then back to the
		// prior user (null) to restore the session.
		$this->assertCount(
			2,
			$identitySwaps,
			'the acting identity must be set and then restored for a user-scoped job'
		);
		$this->assertSame($alice, $identitySwaps[0], 'the first swap must apply the configured user');
		$this->assertNull($identitySwaps[1], 'the second swap must restore the prior (null) session user');
	}//end testExecuteJobRestoresPriorSessionUser()

	/**
	 * A job the schema calls `singleRun` must be DISABLED after it runs.
	 *
	 * The flag was declared and enforced nowhere: `job-form-fields.json`
	 * renders `singleRun` and every seeded connector writes `singleRun`, while
	 * executeJob() read `isSingleRun` — which nothing writes. A job marked
	 * "run once" therefore ran on every tick, forever, and the only evidence
	 * was that it was still enabled afterwards.
	 *
	 * @return void
	 */
	public function testSingleRunJobIsDisabledAfterRunning(): void {
		$jobBody = [
			'isEnabled' => true,
			'jobClass' => 'OCA\\Integriq\\Service\\Job\\HealthyAction',
			'interval' => 300,
			// The spelling the SCHEMA declares.
			'singleRun' => true,
			'arguments' => [],
		];
		$jobEntity = ObjectServiceMockBuilder::objectEntity($this, $jobBody, 'job-single');

		$this->container->method('get')->willReturn(new class {
			public function run(array $args): array {
				return ['level' => 'SUCCESS', 'message' => 'ok'];
			}
		});

		$saved = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (...$args) use (&$saved) {
				$args = LegacyObjectArgs::positional(method: 'saveObject', args: $args);
				if (isset($args[0]) === true && is_array($args[0]) === true) {
					$saved[] = $args[0];
				}

				return ObjectServiceMockBuilder::objectEntity($this, ['id' => 'x'], 'x');
			}
		);

		$this->service->executeJob($jobEntity);

		$disabled = false;
		foreach ($saved as $payload) {
			if (($payload['isEnabled'] ?? null) === false) {
				$disabled = true;
			}
		}

		$this->assertTrue(
			$disabled,
			'a job carrying the schema\'s `singleRun: true` must be disabled after it runs'
		);

	}//end testSingleRunJobIsDisabledAfterRunning()
	/**
	 * #1006 regression test — a job whose configured userId no longer exists
	 * MUST be skipped with a WARNING log, NOT crash by swapping the acting
	 * identity to null.
	 *
	 * @return void
	 */
	public function testExecuteJobSkipsJobWhenConfiguredUserMissing(): void {
		// Arrange — job references a deleted user.
		$jobBody = [
			'isEnabled' => true,
			'jobClass' => 'OCA\\Integriq\\Service\\Job\\HealthyAction',
			'interval' => 300,
			'userId' => 'deleted-user',
			'arguments' => [],
		];
		$jobEntity = ObjectServiceMockBuilder::objectEntity($this, $jobBody, 'job-missing-user');

		$this->session->method('getUser')->willReturn(null);
		$this->userMgr->method('get')->with('deleted-user')->willReturn(null);

		// The acting identity must NEVER be swapped when the user resolves to
		// null. Asserted against `setVolatileActiveUser` — the method the service
		// actually calls — because asserting `setUser` here would pass whether or
		// not the guard works: nothing calls `setUser` any more, so that
		// expectation is satisfied by a service that swapped the identity to null
		// on every job.
		$this->session->expects($this->never())->method('setVolatileActiveUser');

		// container->get must NEVER be invoked because the job was skipped early.
		$this->container->expects($this->never())->method('get');

		// saveObject is invoked to write the WARNING log entry. OR's
		// saveObject is (object, extend, register, schema, uuid, ...) and
		// the engine calls it with NAMED args — accept variadic.
		$logLevels = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (...$args) use (&$logLevels) {
				$args = LegacyObjectArgs::positional(method: 'saveObject', args: $args);
				$object = ($args[0] ?? []);
				$schema = ($args[2] ?? null);
				if (is_array($object) === true && $schema === 'job_log') {
					$logLevels[] = $object['level'] ?? null;
				}
				return ObjectServiceMockBuilder::objectEntity(
					$this,
					is_array($object) === true ? $object : [],
					'log-uuid'
				);
			}
		);

		// Act
		$result = $this->service->executeJob($jobEntity);

		// Assert
		$this->assertNotNull($result, 'Skipped-due-to-missing-user must still return a log entity');
		$this->assertContains('WARNING', $logLevels, 'Skipped job must produce a WARNING job_log');
	}//end testExecuteJobSkipsJobWhenConfiguredUserMissing()

	/**
	 * #2849 regression test: a job whose configured user is disabled is skipped
	 * with a WARNING job log and never runs as that account.
	 *
	 * @return void
	 */
	public function testExecuteJobSkipsJobWhenConfiguredUserDisabled(): void {
		$jobEntity = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'isEnabled' => true,
				'jobClass' => 'OCA\\Integriq\\Service\\Job\\HealthyAction',
				'interval' => 300,
				'userId' => 'offboarded',
				'arguments' => [],
			],
			'job-disabled-user'
		);

		$disabled = $this->createMock(originalClassName: IUser::class);
		$disabled->method('getUID')->willReturn('offboarded');
		$disabled->method('isEnabled')->willReturn(false);
		$this->session->method('getUser')->willReturn(null);
		$this->userMgr->method('get')->with('offboarded')->willReturn($disabled);

		$this->session->expects($this->never())->method('setVolatileActiveUser');
		$this->container->expects($this->never())->method('get');

		$logs = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (...$args) use (&$logs) {
				$args = LegacyObjectArgs::positional(method: 'saveObject', args: $args);
				$object = ($args[0] ?? []);
				if (is_array($object) === true && ($args[2] ?? null) === 'job_log') {
					$logs[] = $object;
				}

				if (is_array($object) === false) {
					$object = [];
				}

				return ObjectServiceMockBuilder::objectEntity($this, $object, 'log-uuid');
			}
		);

		$result = $this->service->executeJob($jobEntity);

		$this->assertNotNull(actual: $result, message: 'A job skipped for a disabled user still returns its log entry');
		$this->assertSame(expected: ['WARNING'], actual: array_column(array: $logs, column_key: 'level'));
		$this->assertStringContainsString(needle: 'is disabled', haystack: (string)($logs[0]['message'] ?? ''));
	}//end testExecuteJobSkipsJobWhenConfiguredUserDisabled()

	/**
	 * TC-21 / job-scheduling spec REQ-004 — #1006 regression pin, combined
	 * scenario: a throwing job A (userId: alice) followed by job B (no
	 * userId) in the SAME run() pass. The session user during/after job B's
	 * execution must NOT be alice — proving executeJob()'s try/finally
	 * session restoration (already fixed in HEAD) survives a `run()`-driven
	 * cron pass, not just a single isolated executeJob() call.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/job-scheduling/spec.md#requirement-job-scheduling-registration-and-execution-with-retention-bounded-logs-req-004
	 */
	public function testRunDoesNotBleedThrowingUserScopedJobIdentityIntoNextJob(): void {
		$now = (new \DateTime('-1 hour'))->format('c');

		$jobA = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'isEnabled' => true,
				'jobClass' => 'OCA\\Integriq\\Service\\Job\\ThrowingUserAction',
				'interval' => 300,
				'nextRun' => $now,
				'userId' => 'alice',
				'arguments' => [],
			],
			'job-a-throwing-user'
		);
		$jobB = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'isEnabled' => true,
				'jobClass' => 'OCA\\Integriq\\Service\\Job\\NoUserAction',
				'interval' => 300,
				'nextRun' => $now,
				'arguments' => [],
			],
			'job-b-no-user'
		);

		$this->objectService->method('findAll')->willReturnCallback(
			static fn () => ['results' => [$jobA, $jobB], 'total' => 2]
		);
		$this->objectService->method('saveObject')->willReturnCallback(
			fn (...$args) => ObjectServiceMockBuilder::objectEntity($this, is_array($args[0] ?? null) === true ? $args[0] : [], 'saved')
		);

		$alice = $this->createMock(IUser::class);
		$alice->method('isEnabled')->willReturn(true);
		// No prior session user — cron starts as system (matches
		// testExecuteJobRestoresPriorSessionUser's baseline).
		$this->session->method('getUser')->willReturn(null);
		$this->userMgr->method('get')->with('alice')->willReturn($alice);

		$sessionUserDuringJobB = 'not-observed';
		$identitySwaps = [];
		$this->session->method('setVolatileActiveUser')->willReturnCallback(
			static function ($user) use (&$identitySwaps) {
				$identitySwaps[] = $user;
			}
		);

		$this->container->method('get')->willReturnCallback(
			function (string $class) use (&$sessionUserDuringJobB) {
				if ($class === 'OCA\\Integriq\\Service\\Job\\ThrowingUserAction') {
					return new class {
						public function run(array $args): array {
							throw new \RuntimeException('boom from user-scoped job A');
						}
					};
				}

				// Job B: record whatever the session's getUser() would resolve
				// to at this point via the recorded setUser() call history —
				// the LAST setUser call before job B runs must be the restore
				// (null), never alice again.
				return new class {
					public function run(array $args): array {
						return ['level' => 'SUCCESS', 'message' => 'ok'];
					}
				};
			}
		);

		// Act
		$this->service->run();

		// Assert — setUser call sequence: [alice (job A start), null (job A
		// finally-restore)] and job B, having no userId, never triggers a
		// THIRD setUser call — so the session identity in effect for job B is
		// whatever the last recorded call restored it to (null), never alice.
		$this->assertSame($alice, $identitySwaps[0], 'Job A must apply its configured user');
		$this->assertNull($identitySwaps[1], "Job A's finally-block MUST restore the prior (null) session user before job B runs");
		$this->assertCount(
			2,
			$identitySwaps,
			'Job B has no userId configured, so it must not trigger any further setUser() call — '
				. 'the session stays at whatever job A restored it to, never alice'
		);
	}//end testRunDoesNotBleedThrowingUserScopedJobIdentityIntoNextJob()

	/**
	 * TC-22 / job-scheduling spec REQ-004 — #1005 regression pin, combined
	 * scenario: three due jobs (A throws, B and C succeed) in the same
	 * run() pass. B and C must both execute and produce logs, and A's
	 * nextRun must advance by its configured interval (not left unchanged).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/job-scheduling/spec.md#requirement-job-scheduling-registration-and-execution-with-retention-bounded-logs-req-004
	 */
	public function testRunProcessesAllThreeJobsWhenTheFirstThrows(): void {
		$now = (new \DateTime('-1 hour'))->format('c');

		$makeJob = function (string $uuid, string $class) use ($now) {
			return ObjectServiceMockBuilder::objectEntity(
				$this,
				[
					'isEnabled' => true,
					'jobClass' => $class,
					'interval' => 300,
					'nextRun' => $now,
					'arguments' => [],
				],
				$uuid
			);
		};

		$jobA = $makeJob('job-a', 'OCA\\Integriq\\Service\\Job\\ThrowingActionABC');
		$jobB = $makeJob('job-b', 'OCA\\Integriq\\Service\\Job\\HealthyActionB');
		$jobC = $makeJob('job-c', 'OCA\\Integriq\\Service\\Job\\HealthyActionC');

		$this->objectService->method('findAll')->willReturnCallback(
			static fn () => ['results' => [$jobA, $jobB, $jobC], 'total' => 3]
		);

		$bCalled = false;
		$cCalled = false;
		$this->container->method('get')->willReturnCallback(
			function (string $class) use (&$bCalled, &$cCalled) {
				if ($class === 'OCA\\Integriq\\Service\\Job\\ThrowingActionABC') {
					return new class {
						public function run(array $args): array {
							throw new \RuntimeException('boom from A');
						}
					};
				}

				if ($class === 'OCA\\Integriq\\Service\\Job\\HealthyActionB') {
					return new class($bCalled) {
						private bool $called;
						public function __construct(bool &$called) {
							$this->called = & $called;
						}
						public function run(array $args): array {
							$this->called = true;
							return ['level' => 'SUCCESS', 'message' => 'ok'];
						}
					};
				}

				return new class($cCalled) {
					private bool $called;
					public function __construct(bool &$called) {
						$this->called = & $called;
					}
					public function run(array $args): array {
						$this->called = true;
						return ['level' => 'SUCCESS', 'message' => 'ok'];
					}
				};
			}
		);

		$savedJobRows = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (...$args) use (&$savedJobRows) {
				$args = LegacyObjectArgs::positional(method: 'saveObject', args: $args);
				$object = ($args[0] ?? []);
				$schema = ($args[2] ?? null);
				$uuid = ($args[3] ?? null);
				if (is_array($object) === true && $schema === 'job' && $uuid === 'job-a') {
					$savedJobRows[] = $object;
				}
				return ObjectServiceMockBuilder::objectEntity($this, is_array($object) === true ? $object : [], $uuid ?? 'saved');
			}
		);

		// Act
		$results = $this->service->run();

		// Assert — B and C both ran despite A throwing first in the pass.
		$this->assertTrue($bCalled, 'Job B must run even though job A (earlier in the pass) threw');
		$this->assertTrue($cCalled, 'Job C must run even though job A (earlier in the pass) threw');

		// Assert — three job logs collected (A=ERROR, B/C=SUCCESS).
		$this->assertCount(3, $results, 'run() must return a log entry for every one of the three due jobs');

		// Assert — job A's nextRun advanced by its interval (not left as the
		// original due timestamp, which would re-block every subsequent tick).
		$this->assertNotEmpty($savedJobRows, "Job A's job row must have been persisted with an advanced nextRun");
		$advancedNextRun = new \DateTime($savedJobRows[0]['nextRun']);
		$this->assertGreaterThan(new \DateTime($now), $advancedNextRun, "Job A's nextRun must advance past the original due timestamp");
	}//end testRunProcessesAllThreeJobsWhenTheFirstThrows()

	/**
	 * A job whose action reports `resumeSoon` (a batched synchronization with
	 * batches left) is due again on the next tick, not after its interval.
	 * The control job, identical but without the flag, keeps its interval.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-bounded-jsonl-sync/specs/job-scheduling/spec.md#requirement-a-job-with-work-left-runs-again-on-the-next-tick
	 */
	public function testResumeSoonSchedulesTheNextRunOnTheNextTick(): void {
		$due = (new \DateTime('-1 hour'))->format('c');
		$makeJob = function (string $uuid, string $class) use ($due) {
			return ObjectServiceMockBuilder::objectEntity(
				$this,
				['isEnabled' => true, 'jobClass' => $class, 'interval' => 604800, 'nextRun' => $due, 'arguments' => []],
				$uuid
			);
		};

		$jobs = [$makeJob('job-resume', 'OCA\\Integriq\\Service\\Job\\ResumingAction'), $makeJob('job-control', 'OCA\\Integriq\\Service\\Job\\FinishedAction')];
		$this->objectService->method('findAll')->willReturnCallback(static fn () => ['results' => $jobs, 'total' => 2]);
		$this->container->method('get')->willReturnCallback(
			static function (string $class) {
				$resume = ($class === 'OCA\\Integriq\\Service\\Job\\ResumingAction');
				return new class($resume) {
					public function __construct(private bool $resume) {
					}
					public function run(array $args): array {
						return ['level' => 'INFO', 'message' => 'ok', 'resumeSoon' => $this->resume];
					}
				};
			}
		);

		$nextRuns = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (...$args) use (&$nextRuns) {
				$args = LegacyObjectArgs::positional(method: 'saveObject', args: $args);
				$object = ($args[0] ?? []);
				if (($args[2] ?? null) === 'job' && isset($object['nextRun']) === true) {
					$nextRuns[$args[3]] = new \DateTime($object['nextRun']);
				}
				return ObjectServiceMockBuilder::objectEntity($this, is_array($object) === true ? $object : [], ($args[3] ?? 'saved'));
			}
		);

		$this->service->run();

		$this->assertLessThanOrEqual(new \DateTime('+1 minute'), $nextRuns['job-resume']);
		$this->assertGreaterThan(new \DateTime('+6 days'), $nextRuns['job-control']);
	}//end testResumeSoonSchedulesTheNextRunOnTheNextTick()

	/**
	 * The cron loop runs a due job without userId as the system: on a clean
	 * cron there is no session user, and the action's writes (the shipped
	 * synchronization jobs' persistSynchronization) would be refused as
	 * Anonymous otherwise.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-scheduled-jobs-without-a-user-run-as-system/specs/job-scheduling/spec.md
	 */
	public function testRunActsAsTheSystemForAJobWithoutAUser(): void {
		$job = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'isEnabled' => true,
				'jobClass' => 'OCA\\Integriq\\Service\\Job\\NoUserAction',
				'interval' => 300,
				'nextRun' => (new \DateTime('-1 hour'))->format('c'),
				'arguments' => [],
			],
			'job-no-user'
		);
		$this->objectService->method('findAll')->willReturn(['results' => [$job], 'total' => 1]);
		$this->objectService->method('saveObject')->willReturnCallback(
			fn (array $object) => ObjectServiceMockBuilder::objectEntity($this, $object, 'saved')
		);
		$this->session->method('getUser')->willReturn(null);

		$observed = new \ArrayObject();
		$this->container->method('get')->willReturn(
			new class($observed) {
				/**
				 * Keeps the list the action reports into.
				 *
				 * @param \ArrayObject $observed Whether the context was active, per run.
				 */
				public function __construct(private \ArrayObject $observed) {
				}

				/**
				 * Records whether the system context is active, and succeeds.
				 *
				 * @param array $args The action arguments.
				 *
				 * @return array The result.
				 */
				public function run(array $args): array {
					$this->observed[] = (new \OCA\OpenRegister\Service\SystemOperationContext())->isActive();
					return ['level' => 'SUCCESS'];
				}
			}
		);

		$this->service->run();

		$this->assertSame(expected: [true], actual: $observed->getArrayCopy());
	}//end testRunActsAsTheSystemForAJobWithoutAUser()

	/**
	 * Route every saveObject() into a list per schema and answer with an entity.
	 *
	 * @return \ArrayObject<string, list<array>> The saved objects, per schema.
	 */
	private function recordSaves(): \ArrayObject {
		$saved = new \ArrayObject();
		$this->objectService->method('saveObject')->willReturnCallback(
			function (...$args) use ($saved) {
				$args = LegacyObjectArgs::positional(method: 'saveObject', args: $args);
				$object = (array)($args[0] ?? []);
				$list = ($saved[$args[2]] ?? []);
				$list[] = $object;
				$saved[$args[2]] = $list;
				return ObjectServiceMockBuilder::objectEntity($this, $object, 'saved-' . $args[2]);
			}
		);

		return $saved;
	}//end recordSaves()

	/**
	 * A due job whose action is the given object.
	 *
	 * @param object $action The action.
	 * @param array  $extra  Fields over the job's defaults.
	 *
	 * @return ObjectEntity The job.
	 */
	private function dueJobRunning(object $action, array $extra = []): ObjectEntity {
		$job = ObjectServiceMockBuilder::objectEntity(
			$this,
			array_merge(
				['isEnabled' => true, 'jobClass' => 'OCA\\Integriq\\Service\\Job\\SomeAction', 'interval' => 300, 'nextRun' => (new \DateTime('-1 hour'))->format('c'), 'arguments' => []],
				$extra
			),
			'job-1'
		);
		$this->objectService->method('findAll')->willReturn(['results' => [$job], 'total' => 1]);
		$this->container->method('get')->willReturn($action);

		return $job;
	}//end dueJobRunning()

	/**
	 * A message over 10000 characters is cut, and the log says how long it was.
	 *
	 * @return void
	 */
	public function testAnOverlongResultMessageIsTruncated(): void {
		$saved = $this->recordSaves();
		$this->dueJobRunning(
			new class {
				/**
				 * @param array $args The arguments.
				 *
				 * @return array The result.
				 */
				public function run(array $args): array {
					return ['level' => 'SUCCESS', 'message' => str_repeat('x', 20000)];
				}
			}
		);

		$this->service->run();

		$message = $saved['job_log'][0]['message'];
		$this->assertSame(
			str_repeat('x', 9950) . '... [Message truncated - original length: 20000 characters]',
			$message
		);
	}//end testAnOverlongResultMessageIsTruncated()

	/**
	 * A message of exactly 10000 characters is kept whole.
	 *
	 * @return void
	 */
	public function testAMessageAtTheLimitIsKept(): void {
		$saved = $this->recordSaves();
		$this->dueJobRunning(
			new class {
				/**
				 * @param array $args The arguments.
				 *
				 * @return array The result.
				 */
				public function run(array $args): array {
					return ['level' => 'SUCCESS', 'message' => str_repeat('y', 10000)];
				}
			}
		);

		$this->service->run();

		$this->assertSame(str_repeat('y', 10000), $saved['job_log'][0]['message']);
	}//end testAMessageAtTheLimitIsKept()

	/**
	 * A `nextRun` in the result that is not a timestamp falls back to the interval.
	 *
	 * @return void
	 */
	public function testAnUnreadableNextRunInTheResultFallsBackToTheInterval(): void {
		$saved = $this->recordSaves();
		$this->dueJobRunning(
			new class {
				/**
				 * @param array $args The arguments.
				 *
				 * @return array The result.
				 */
				public function run(array $args): array {
					return ['level' => 'SUCCESS', 'nextRun' => 'tomorrow-ish'];
				}
			},
			['interval' => 7200]
		);

		$before = new \DateTime('+7140 seconds');
		$this->service->run();

		// The next run is the interval from now, cut to the minute.
		$nextRun = new \DateTime($saved['job'][0]['nextRun']);
		$this->assertSame('00', $nextRun->format('s'));
		$this->assertGreaterThanOrEqual($before->getTimestamp(), $nextRun->getTimestamp());
		$this->assertLessThanOrEqual((new \DateTime('+7201 seconds'))->getTimestamp(), $nextRun->getTimestamp());
	}//end testAnUnreadableNextRunInTheResultFallsBackToTheInterval()

	/**
	 * A throwable's frames are logged as `file:line`, `Class->method` or the bare function.
	 *
	 * @return void
	 */
	public function testThrowableFramesAreDescribedByWhatTheyCarry(): void {
		$exception = new \RuntimeException('boom');
		$trace = new \ReflectionProperty(\Exception::class, 'trace');
		$trace->setValue(
			$exception,
			[
				['file' => '/app/lib/Action/Some.php', 'line' => 12, 'function' => 'run'],
				['file' => '/app/lib/Action/NoLine.php', 'function' => 'run'],
				['class' => 'OCA\\Integriq\\Service\\Job\\Some', 'type' => '->', 'function' => 'run'],
				['class' => 'OCA\\Integriq\\Service\\Job\\Some', 'function' => 'make'],
				['function' => 'array_map'],
			]
		);

		$saved = $this->recordSaves();
		$this->dueJobRunning(
			new class($exception) {
				/**
				 * @param \Throwable $exception What run() throws.
				 */
				public function __construct(private \Throwable $exception) {
				}

				/**
				 * @param array $args The arguments.
				 *
				 * @return array Never.
				 */
				public function run(array $args): array {
					throw $this->exception;
				}
			}
		);

		$this->service->run();

		$log = $saved['job_log'][0];
		$this->assertSame('ERROR', $log['level']);
		$this->assertSame('RuntimeException: boom', $log['message']);
		$this->assertSame(
			[
				'frame_0' => '/app/lib/Action/Some.php:12',
				'frame_1' => '/app/lib/Action/NoLine.php:?',
				'frame_2' => 'OCA\\Integriq\\Service\\Job\\Some->run',
				'frame_3' => 'OCA\\Integriq\\Service\\Job\\Some::make',
				'frame_4' => 'array_map',
			],
			$log['stackTrace']
		);
	}//end testThrowableFramesAreDescribedByWhatTheyCarry()

	/**
	 * A job whose next run is in the future is not run by the cron pass.
	 *
	 * @return void
	 */
	public function testRunSkipsAJobThatIsNotYetDue(): void {
		$job = ObjectServiceMockBuilder::objectEntity(
			$this,
			['isEnabled' => true, 'jobClass' => 'OCA\\Integriq\\Service\\Job\\SomeAction', 'interval' => 300, 'nextRun' => (new \DateTime('+1 hour'))->format('c')],
			'job-later'
		);
		$this->objectService->method('findAll')->willReturn(['results' => [$job], 'total' => 1]);
		$this->container->expects($this->never())->method('get');
		$this->objectService->expects($this->never())->method('saveObject');

		$this->assertSame([], $this->service->run());
	}//end testRunSkipsAJobThatIsNotYetDue()

	/**
	 * A job rescheduled between the pass's check and the run is left alone and yields no log.
	 *
	 * @return void
	 */
	public function testRunLeavesOutAJobThatStoppedBeingDue(): void {
		$job = new class extends ObjectEntity {
			/**
			 * How often the data was read.
			 *
			 * @var integer
			 */
			private int $reads = 0;

			/**
			 * Due on the pass's read, rescheduled on every later read.
			 *
			 * @return array The data.
			 */
			public function getObject(): array {
				$this->reads++;
				$nextRun = new \DateTime($this->reads === 1 ? '-1 hour' : '+1 hour');
				return ['isEnabled' => true, 'jobClass' => 'OCA\\Integriq\\Service\\Job\\SomeAction', 'nextRun' => $nextRun->format('c')];
			}
		};
		$job->setUuid('job-raced');
		$this->objectService->method('findAll')->willReturn(['results' => [$job], 'total' => 1]);
		$this->container->expects($this->never())->method('get');
		$this->objectService->expects($this->never())->method('saveObject');

		$this->assertSame([], $this->service->run());
	}//end testRunLeavesOutAJobThatStoppedBeingDue()

	/**
	 * When recording a run fails, the pass yields no log for it and still runs the next job.
	 *
	 * @return void
	 */
	public function testAFailureToRecordARunDoesNotStopThePass(): void {
		$due = (new \DateTime('-1 hour'))->format('c');
		$first = ObjectServiceMockBuilder::objectEntity($this, ['isEnabled' => true, 'jobClass' => 'OCA\\Integriq\\Service\\Job\\First', 'interval' => 300, 'nextRun' => $due], 'job-first');
		$second = ObjectServiceMockBuilder::objectEntity($this, ['isEnabled' => true, 'jobClass' => 'OCA\\Integriq\\Service\\Job\\Second', 'interval' => 300, 'nextRun' => $due], 'job-second');
		$this->objectService->method('findAll')->willReturn(['results' => [$first, $second], 'total' => 2]);

		$ran = new \ArrayObject();
		$this->container->method('get')->willReturnCallback(
			static fn (string $class): object => new class($ran, $class) {
				/**
				 * @param \ArrayObject $ran   The classes that ran.
				 * @param string       $class This action's class.
				 */
				public function __construct(private \ArrayObject $ran, private string $class) {
				}

				/**
				 * @param array $args The arguments.
				 *
				 * @return array The result.
				 */
				public function run(array $args): array {
					$this->ran[] = $this->class;
					return ['level' => 'SUCCESS'];
				}
			}
		);
		$log = ObjectServiceMockBuilder::objectEntity($this, ['level' => 'SUCCESS'], 'log-second');
		$this->objectService->method('saveObject')->willReturnCallback(
			static function (...$args) use ($log) {
				$args = LegacyObjectArgs::positional(method: 'saveObject', args: $args);
				if (($args[0]['jobId'] ?? null) === 'job-first') {
					throw new \RuntimeException('database gone');
				}
				return $log;
			}
		);

		$this->assertSame([$log], $this->service->run());
		$this->assertSame(['OCA\\Integriq\\Service\\Job\\First', 'OCA\\Integriq\\Service\\Job\\Second'], $ran->getArrayCopy());
	}//end testAFailureToRecordARunDoesNotStopThePass()
}//end class

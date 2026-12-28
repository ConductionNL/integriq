<?php

/**
 * Characterization tests for JobService::executeJob.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use DateTime;
use OCA\Integriq\Service\ExecutionTraceService;
use OCA\Integriq\Service\Helper\ExecutionTraceContext;
use OCA\Integriq\Service\JobService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\ObjectService;
use OCA\OpenRegister\Service\SystemOperationContext;
use OCP\IUser;
use OCP\BackgroundJob\IJobList;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use OCA\Integriq\Tests\Support\LegacyObjectArgs;

/**
 * Pins the job log, the job timeline and the trace that executeJob writes.
 */
class JobServiceExecuteJobTest extends TestCase {

	/**
	 * @var JobService
	 */
	private JobService $service;

	/**
	 * @var ObjectService&MockObject
	 */
	private $objectService;

	/**
	 * @var ContainerInterface&MockObject
	 */
	private $container;

	/**
	 * @var ExecutionTraceService&MockObject
	 */
	private $traceService;

	/**
	 * Saved objects keyed by schema, in call order.
	 *
	 * @var array<string, list<array>>
	 */
	private array $saved = [];

	/**
	 * The `_rbac` and `_multitenancy` flags of each save, keyed by schema, in call order.
	 *
	 * @var array<string, list<array{0: bool, 1: bool}>>
	 */
	private array $saveFlags = [];

	/**
	 * Arguments the job action received.
	 *
	 * @var array|null
	 */
	private ?array $receivedArguments = null;

	/**
	 * The value the job action returns, or the exception it throws.
	 *
	 * @var mixed
	 */
	private mixed $actionOutcome = null;

	/**
	 * Whether the system-operation context was active while the action ran.
	 *
	 * @var bool|null
	 */
	private ?bool $actionRanAsSystem = null;

	/**
	 * @var IUserManager&MockObject
	 */
	private $userManager;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->objectService = ObjectServiceMockBuilder::make($this);
		$this->objectService->method('saveObject')->willReturnCallback(
			function (...$args) {
				$args = LegacyObjectArgs::positional(method: 'saveObject', args: $args);
				$this->saved[$args[2]][] = $args[0];
				$this->saveFlags[$args[2]][] = [$args[4], $args[5]];
				return ObjectServiceMockBuilder::objectEntity($this, $args[0], 'saved-' . $args[2]);
			}
		);

		$this->traceService = $this->createMock(ExecutionTraceService::class);
		$action = new class($this) {
			public function __construct(private JobServiceExecuteJobTest $test) {
			}
			public function run(array $args): mixed {
				return $this->test->runAction($args);
			}
		};

		$this->container = $this->createMock(ContainerInterface::class);
		$this->container->method('get')->willReturnCallback(
			fn (string $class) => $class === ExecutionTraceService::class ? $this->traceService : $action
		);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);

		$this->userManager = $this->createMock(originalClassName: IUserManager::class);

		$this->service = new JobService(
			$this->createMock(IJobList::class),
			$this->objectService,
			$this->createMock(IDBConnection::class),
			$this->container,
			$this->createMock(IUserSession::class),
			$this->userManager,
			$appConfig,
		);
	}//end setUp()

	/**
	 * The fake job action: records its arguments and returns or throws the configured outcome.
	 *
	 * @param array $args The action arguments.
	 *
	 * @return mixed The configured outcome.
	 */
	public function runAction(array $args): mixed {
		$this->receivedArguments = $args;
		$this->actionRanAsSystem = (new SystemOperationContext())->isActive();
		if ($this->actionOutcome instanceof \Throwable) {
			throw $this->actionOutcome;
		}

		return $this->actionOutcome;
	}//end runAction()

	/**
	 * Builds a job entity.
	 *
	 * @param array $overrides Job fields to override.
	 *
	 * @return \OCA\OpenRegister\Db\ObjectEntity The job.
	 */
	private function job(array $overrides = []): \OCA\OpenRegister\Db\ObjectEntity {
		$body = array_merge(
			['isEnabled' => true, 'jobClass' => 'OCA\\Integriq\\Service\\Job\\SynchronizationAction', 'interval' => 3600, 'arguments' => ['a' => 1]],
			$overrides
		);

		return ObjectServiceMockBuilder::objectEntity($this, $body, 'job-1');
	}//end job()

	/**
	 * A disabled SynchronizationAction job does not run its synchronization on a cron pass.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-a-disabled-job-leaves-the-source-alone
	 *
	 * @return void
	 */
	public function testADisabledSynchronizationJobDoesNotRun(): void {
		$this->actionOutcome = ['level' => 'SUCCESS'];

		$this->service->executeJob($this->job(['isEnabled' => false, 'arguments' => ['synchronizationId' => 'sync-1']]));

		$this->assertNull($this->receivedArguments, 'the synchronization action must not be called');
	}//end testADisabledSynchronizationJobDoesNotRun()

	/**
	 * Test that a job whose next run lies in the future is skipped without a log.
	 *
	 * @return void
	 * @spec openspec/specs/job-scheduling/spec.md#scenario-executejob-honours-nextrun-unless-forced
	 *
	 */
	public function testJobNotDueReturnsNullAndWritesNothing(): void {
		$result = $this->service->executeJob($this->job(['nextRun' => (new DateTime('+1 day'))->format('c')]));

		$this->assertNull($result);
		$this->assertSame([], $this->saved);
		$this->assertNull($this->receivedArguments);
	}//end testJobNotDueReturnsNullAndWritesNothing()

	/**
	 * A 50,000-character message is cut to 9,950 characters plus a marker naming the original length.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md#scenario-truncatemessage-truncates-with-marker
	 *
	 * @return void
	 */
	public function testTruncateMessageKeepsTheHeadAndNamesTheOriginalLength(): void {
		$message = str_repeat('a', 50000);

		$result = (new \ReflectionMethod($this->service, 'truncateMessage'))->invoke($this->service, $message, 10000);

		$this->assertSame(str_repeat('a', 9950).'... [Message truncated - original length: 50000 characters]', $result);
		$this->assertSame($message, (new \ReflectionMethod($this->service, 'truncateMessage'))->invoke($this->service, $message, 50000));
	}//end testTruncateMessageKeepsTheHeadAndNamesTheOriginalLength()

	/**
	 * An indefinite retention gives no expiry, any other retention gives the longest one.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md#scenario-calculateexpires-returns-null-on-indefinite
	 *
	 * @return void
	 */
	public function testCalculateExpiresIsNullForIndefiniteRetention(): void {
		$method = new \ReflectionMethod($this->service, 'calculateExpires');

		$this->assertNull($method->invoke($this->service, 3600000, 0));

		$expires = $method->invoke($this->service, 1000, 7200000);
		$this->assertEqualsWithDelta(time() + 7200, $expires->getTimestamp(), 5);
	}//end testCalculateExpiresIsNullForIndefiniteRetention()

	/**
	 * Test that the action receives the job arguments plus the trace and job id.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/job-management/spec.md#scenario-a-job-configured-with-flowaction-runs-the-referenced-flow
	 */
	public function testActionReceivesArgumentsWithTraceAndJobId(): void {
		$this->actionOutcome = ['level' => 'SUCCESS'];
		$this->service->executeJob($this->job());

		$this->assertSame(1, $this->receivedArguments['a']);
		$this->assertSame('job-1', $this->receivedArguments['_jobId']);
		$this->assertInstanceOf(ExecutionTraceContext::class, $this->receivedArguments['_executionTrace']);
	}//end testActionReceivesArgumentsWithTraceAndJobId()

	/**
	 * Test that a non-array argument field is replaced by an empty list.
	 *
	 * @return void
	 */
	public function testNonArrayArgumentsAreReplaced(): void {
		$this->service->executeJob($this->job(['arguments' => 'oops']));

		$this->assertSame(['_executionTrace', '_jobId'], array_keys($this->receivedArguments));
	}//end testNonArrayArgumentsAreReplaced()

	/**
	 * Test the log and timeline of a plain successful run.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/job-management/spec.md#scenario-scheduled-job-runs-and-persists-a-job-log
	 */
	public function testSuccessfulRunWritesSuccessLogAndAdvancesTimeline(): void {
		$this->actionOutcome = 'not-an-array';
		$this->traceService->expects($this->once())->method('persist')
			->with($this->isInstanceOf(ExecutionTraceContext::class), 'success', null);

		$before = new DateTime('now + 3540 seconds');
		$this->service->executeJob($this->job(['logRetention' => 5]));

		$log = $this->saved['job_log'][0];
		$this->assertSame('job-1', $log['jobId']);
		$this->assertEqualsWithDelta(time(), (new DateTime($log['created']))->getTimestamp(), 60);
		$this->assertSame('SUCCESS', $log['level']);
		$this->assertSame('Success', $log['message']);
		$this->assertIsInt($log['executionTime']);
		$this->assertNull($log['stackTrace']);
		$this->assertNotNull($log['expires']);

		$job = $this->saved['job'][0];
		$this->assertArrayHasKey('lastRun', $job);
		$nextRun = new DateTime($job['nextRun']);
		$this->assertSame('00', $nextRun->format('s'));
		$this->assertGreaterThan($before, $nextRun);
		$this->assertTrue($job['isEnabled']);
		$this->assertSame(['job_log', 'job'], array_keys($this->saved));
	}//end testSuccessfulRunWritesSuccessLogAndAdvancesTimeline()

	/**
	 * A cron run has no user, so its log and its new schedule are system writes.
	 *
	 * Without them OpenRegister refuses the anonymous cron process ("User
	 * 'Anonymous' does not have permission to 'create' objects in schema
	 * 'JobLog'"), the job never records a run and runs again on every tick.
	 *
	 * @return void
	 */
	public function testACronRunRecordsItsLogAndScheduleAsSystemWrites(): void {
		$this->actionOutcome = ['level' => 'INFO'];
		$this->service->executeJob($this->job());

		$this->assertSame([[false, false]], $this->saveFlags['job_log']);
		$this->assertSame([[false, false]], $this->saveFlags['job']);
	}//end testACronRunRecordsItsLogAndScheduleAsSystemWrites()

	/**
	 * Test that the result level, message and stack trace end up in the log.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/job-management/spec.md#scenario-a-job-configured-with-flowaction-runs-the-referenced-flow
	 * @spec openspec/specs/job-management/spec.md#scenario-a-failing-flow-run-is-reflected-as-an-error-level-job-log
	 */
	public function testResultLevelMessageAndStackTraceAreLogged(): void {
		$this->actionOutcome = ['level' => 'WARNING', 'message' => 'careful', 'stackTrace' => ['one', 'two']];
		$this->service->executeJob($this->job(['errorRetention' => 0]));

		$log = $this->saved['job_log'][0];
		$this->assertSame('WARNING', $log['level']);
		$this->assertSame('careful', $log['message']);
		$this->assertSame(['frame_0' => 'one', 'frame_1' => 'two'], $log['stackTrace']);
		$expires = new DateTime($log['expires']);
		$this->assertGreaterThan(new DateTime('+2 days'), $expires);
		$this->assertLessThan(new DateTime('+4 days'), $expires);
	}//end testResultLevelMessageAndStackTraceAreLogged()

	/**
	 * Test that a non-success level uses the error retention for its expiry.
	 *
	 * @return void
	 */
	public function testNonSuccessLevelUsesErrorRetention(): void {
		$this->actionOutcome = ['level' => 'INFO'];
		$this->service->executeJob($this->job(['errorRetention' => 1]));

		$expires = new DateTime($this->saved['job_log'][0]['expires']);
		$this->assertGreaterThan(new DateTime('+29 days'), $expires);
	}//end testNonSuccessLevelUsesErrorRetention()

	/**
	 * Test that a single-run job is disabled after a successful run.
	 *
	 * @return void
	 */
	public function testIsSingleRunSpellingDisablesTheJob(): void {
		$this->service->executeJob($this->job(['isSingleRun' => true]));

		$this->assertFalse($this->saved['job'][0]['isEnabled']);
	}//end testIsSingleRunSpellingDisablesTheJob()

	/**
	 * Test that a resumeSoon result schedules the next run now.
	 *
	 * @return void
	 */
	public function testResumeSoonSchedulesNow(): void {
		$this->actionOutcome = ['resumeSoon' => true];
		$this->service->executeJob($this->job(['interval' => 86400]));

		$nextRun = new DateTime($this->saved['job'][0]['nextRun']);
		$this->assertLessThanOrEqual(new DateTime(), $nextRun);
	}//end testResumeSoonSchedulesNow()

	/**
	 * Test that a later rate-limit nextRun wins and is rounded up to the minute.
	 *
	 * @return void
	 * @spec openspec/specs/job-scheduling/spec.md#scenario-rate-limit-nextrun-is-honoured-if-later-than-the-interval-based-one
	 *
	 */
	public function testRateLimitNextRunWinsWhenLater(): void {
		$limit = (time() + 7200);
		if ($limit % 60 === 0) {
			$limit++;
		}

		$this->actionOutcome = ['nextRun' => $limit];
		$this->service->executeJob($this->job(['interval' => 60]));

		$nextRun = new DateTime($this->saved['job'][0]['nextRun']);
		$this->assertSame((int) (ceil($limit / 60) * 60), $nextRun->getTimestamp());
	}//end testRateLimitNextRunWinsWhenLater()

	/**
	 * Test that an earlier rate-limit nextRun is ignored.
	 *
	 * @return void
	 */
	public function testRateLimitNextRunIgnoredWhenEarlier(): void {
		$this->actionOutcome = ['nextRun' => (time() - 7200)];
		$this->service->executeJob($this->job(['interval' => 3600]));

		$nextRun = new DateTime($this->saved['job'][0]['nextRun']);
		$this->assertGreaterThan(new DateTime('+3500 seconds'), $nextRun);
	}//end testRateLimitNextRunIgnoredWhenEarlier()

	/**
	 * Test the log, timeline and trace of a run whose action throws.
	 *
	 * @return void
	 */
	public function testThrowingActionWritesErrorLogAndFailedTrace(): void {
		$this->actionOutcome = new RuntimeException('boom');
		$this->traceService->expects($this->once())->method('persist')
			->with(
				$this->isInstanceOf(ExecutionTraceContext::class),
				'failed',
				['message' => 'boom', 'ruleType' => null, 'ruleName' => null]
			);

		$this->service->executeJob($this->job(['singleRun' => true, 'errorRetention' => 1, 'interval' => 7200]));

		$log = $this->saved['job_log'][0];
		$this->assertSame('ERROR', $log['level']);
		$this->assertSame('RuntimeException: boom', $log['message']);
		$this->assertNotEmpty($log['stackTrace']);
		$this->assertLessThanOrEqual(50, count($log['stackTrace']));
		$this->assertGreaterThan(new DateTime('+29 days'), new DateTime($log['expires']));

		$job = $this->saved['job'][0];
		$this->assertTrue($job['isEnabled']);
		$this->assertGreaterThan(new DateTime('+7100 seconds'), new DateTime($job['nextRun']));
	}//end testThrowingActionWritesErrorLogAndFailedTrace()

	/**
	 * Test that a force run logs the force-run note, keeps the timeline and ignores disabled.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/job-scheduling/spec.md#scenario-forcerun-bypasses-both-isenabled-and-nextrun
	 * @spec openspec/specs/job-management/spec.md#scenario-forced-test-run-executes-the-flow-regardless-of-schedule
	 */
	public function testForceRunKeepsTimelineAndNotesTheForceRun(): void {
		$this->actionOutcome = ['stackTrace' => ['step']];
		$future = (new DateTime('+1 day'))->format('c');
		$this->service->executeJob($this->job(['isEnabled' => false, 'nextRun' => $future, 'singleRun' => true]), true);

		$log = $this->saved['job_log'][0];
		$this->assertSame(
			['frame_0' => 'Doing a force run for this job, ignoring "enabled" & "nextRun" check...', 'frame_1' => 'step'],
			$log['stackTrace']
		);
		$job = $this->saved['job'][0];
		$this->assertSame($future, $job['nextRun']);
		$this->assertFalse($job['isEnabled']);
	}//end testForceRunKeepsTimelineAndNotesTheForceRun()

	/**
	 * Test that a supplied trace is reused and not persisted by executeJob.
	 *
	 * @return void
	 */
	public function testSuppliedTraceIsReusedAndNotPersisted(): void {
		$trace = new ExecutionTraceContext(entryPoint: 'job', entryPointId: 'job-1', triggeredBy: 'replay');
		$this->traceService->expects($this->never())->method('persist');

		$this->service->executeJob($this->job(), false, $trace);

		$this->assertSame($trace, $this->receivedArguments['_executionTrace']);
	}//end testSuppliedTraceIsReusedAndNotPersisted()

	/**
	 * Test that a failing trace persistence does not fail the run.
	 *
	 * @return void
	 */
	public function testTracePersistenceFailureIsSwallowed(): void {
		$this->traceService->method('persist')->willThrowException(new RuntimeException('db down'));

		$result = $this->service->executeJob($this->job());

		$this->assertNotNull($result);
	}//end testTracePersistenceFailureIsSwallowed()

	/**
	 * A cron run of a job without userId acts as the system, so a clean cron
	 * (no session user) can write integriq's bookkeeping and its targets.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-scheduled-jobs-without-a-user-run-as-system/specs/job-scheduling/spec.md
	 */
	public function testAScheduledRunWithoutAUserActsAsTheSystem(): void {
		$this->actionOutcome = ['level' => 'SUCCESS'];
		$this->service->executeJob(job: $this->job(), scheduled: true);

		$this->assertTrue(condition: $this->actionRanAsSystem);
		$this->assertFalse(condition: (new SystemOperationContext())->isActive(), message: 'the context ends with the action');
		$this->assertNull(actual: $this->saved['job_log'][0]['userId'], message: 'a system run logs no run-as user (#2853)');
	}//end testAScheduledRunWithoutAUserActsAsTheSystem()

	/**
	 * A cron run of a job with userId keeps acting as that user.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-scheduled-jobs-without-a-user-run-as-system/specs/job-scheduling/spec.md
	 */
	public function testAScheduledRunWithAUserActsAsThatUser(): void {
		$this->userManager->method('get')->with('alice')->willReturn($this->enabledUser());
		$this->actionOutcome = ['level' => 'SUCCESS'];
		$this->service->executeJob(job: $this->job(overrides: ['userId' => 'alice']), scheduled: true);

		$this->assertFalse(condition: $this->actionRanAsSystem);
		$this->assertSame(expected: 'alice', actual: $this->saved['job_log'][0]['userId'], message: 'the log names the run-as user (#2853)');
	}//end testAScheduledRunWithAUserActsAsThatUser()

	/**
	 * A run started by a person (the run/test endpoints) or an event delivery
	 * never acts as the system, even for a job without userId.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-scheduled-jobs-without-a-user-run-as-system/specs/job-scheduling/spec.md
	 */
	public function testAManualRunWithoutAUserActsAsTheCaller(): void {
		$this->actionOutcome = ['level' => 'SUCCESS'];
		$this->service->executeJob(job: $this->job(), forceRun: true);
		$this->assertFalse(condition: $this->actionRanAsSystem);

		$this->actionRanAsSystem = null;
		$this->service->executeJob(job: $this->job());
		$this->assertFalse(condition: $this->actionRanAsSystem);
	}//end testAManualRunWithoutAUserActsAsTheCaller()

	/**
	 * A scheduled action that throws inside the system context is logged as an
	 * error like any other, and leaves no context behind.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-scheduled-jobs-without-a-user-run-as-system/specs/job-scheduling/spec.md
	 */
	public function testAThrowingScheduledActionIsLoggedAndLeavesNoContext(): void {
		$this->actionOutcome = new RuntimeException('boom');
		$this->service->executeJob(job: $this->job(), scheduled: true);

		$this->assertTrue(condition: $this->actionRanAsSystem);
		$this->assertFalse(condition: (new SystemOperationContext())->isActive());
		$this->assertSame(expected: 'ERROR', actual: $this->saved['job_log'][0]['level']);
	}//end testAThrowingScheduledActionIsLoggedAndLeavesNoContext()

	/**
	 * The service with a group manager that knows `beheer` as the only administrator.
	 *
	 * @return JobService
	 */
	private function serviceWithAdmins(): JobService {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('isAdmin')->willReturnCallback(fn (string $uid): bool => $uid === 'beheer');

		return new JobService(
			$this->createMock(IJobList::class),
			$this->objectService,
			$this->createMock(IDBConnection::class),
			$this->container,
			$this->createMock(IUserSession::class),
			$this->userManager,
			$appConfig,
			null,
			null,
			$groupManager,
		);
	}//end serviceWithAdmins()

	/**
	 * A job owned by the given account.
	 *
	 * @param string|null $owner     The owner.
	 * @param array       $overrides Job fields to override.
	 *
	 * @return \OCA\OpenRegister\Db\ObjectEntity
	 */
	private function ownedJob(?string $owner, array $overrides = []): \OCA\OpenRegister\Db\ObjectEntity {
		$job = $this->job($overrides);
		$job->setOwner($owner);

		return $job;
	}//end ownedJob()

	/**
	 * Only integriq's own job actions run; any other container class is
	 * skipped with a WARNING and never resolved.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	public function testAJobClassOutsideTheJobActionsIsSkipped(): void {
		foreach (['OCP\\IConfig', 'OCA\\Integriq\\Service\\SettingsService', 'OCA\\Integriq\\Service\\Job\\Sub\\Thing', ''] as $class) {
			$this->saved = [];
			$this->receivedArguments = null;
			$this->serviceWithAdmins()->executeJob($this->job(['jobClass' => $class]), true);

			$this->assertNull($this->receivedArguments, $class . ' must not run');
			$this->assertSame('WARNING', $this->saved['job_log'][0]['level']);
		}

		$this->serviceWithAdmins()->executeJob($this->job(['jobClass' => 'OCA\\Integriq\\Action\\SynchronizationAction']), true);
		$this->assertNotNull($this->receivedArguments, 'an old name MovedJobClasses maps to a job action still runs');
	}//end testAJobClassOutsideTheJobActionsIsSkipped()

	/**
	 * A non-admin owner cannot make a job run as someone else, nor as the
	 * system through a scheduled run without userId.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	public function testANonAdminOwnerCannotRunAJobAsAnotherIdentity(): void {
		$this->userManager->method('get')->willReturn($this->enabledUser());

		$this->serviceWithAdmins()->executeJob($this->ownedJob('mallory', ['userId' => 'admin']), true);
		$this->assertNull($this->receivedArguments);
		$this->assertSame('WARNING', $this->saved['job_log'][0]['level']);
		$this->assertStringContainsString('"mallory" may not run this job as "admin"', $this->saved['job_log'][0]['message']);

		$this->saved = [];
		$this->serviceWithAdmins()->executeJob(job: $this->ownedJob('mallory'), scheduled: true);
		$this->assertNull($this->receivedArguments);
		$this->assertStringContainsString('as "the system"', $this->saved['job_log'][0]['message']);
	}//end testANonAdminOwnerCannotRunAJobAsAnotherIdentity()

	/**
	 * The owner itself, an administrator owner and an app-seeded job without
	 * owner keep running as configured.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	public function testOwnAdminAndUnownedJobsRun(): void {
		$this->userManager->method('get')->willReturn($this->enabledUser());
		$jobs = [
			'self' => $this->ownedJob('alice', ['userId' => 'alice']),
			'admin owner' => $this->ownedJob('beheer', ['userId' => 'alice']),
			'admin owner, system' => $this->ownedJob('beheer'),
			'no owner' => $this->ownedJob(null, ['userId' => 'alice']),
			'manual run without user' => $this->ownedJob('mallory'),
		];
		foreach ($jobs as $label => $job) {
			$this->receivedArguments = null;
			$this->serviceWithAdmins()->executeJob(job: $job, forceRun: true, scheduled: $label === 'admin owner, system');
			$this->assertNotNull($this->receivedArguments, $label . ' must run');
		}
	}//end testOwnAdminAndUnownedJobsRun()

	/**
	 * A user account that is enabled (a bare IUser mock answers isEnabled() false).
	 *
	 * @return IUser
	 */
	private function enabledUser(): IUser {
		$user = $this->createMock(originalClassName: IUser::class);
		$user->method('isEnabled')->willReturn(true);

		return $user;
	}//end enabledUser()

	/**
	 * A jobClass that is not a string is skipped with a WARNING naming it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	public function testANonStringJobClassIsSkipped(): void {
		$this->saved = [];
		$this->receivedArguments = null;
		$this->serviceWithAdmins()->executeJob($this->job(['jobClass' => ['OCA\\Integriq\\Service\\Job\\SynchronizationAction']]), true);

		$this->assertNull($this->receivedArguments);
		$this->assertSame('WARNING', $this->saved['job_log'][0]['level']);
		$this->assertStringContainsString('is not an integriq job action', $this->saved['job_log'][0]['message']);
	}//end testANonStringJobClassIsSkipped()
}//end class

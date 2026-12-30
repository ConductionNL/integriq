<?php

/**
 * Integriq JobService.
 *
 * Service class for handling job execution logic in the Integriq application.
 * This service manages job retrieval, validation, execution, and logging.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Service;

use DateTime;
use DateTimeImmutable;
use Exception;
use OCA\Integriq\Service\Helper\ExecutionTraceContext;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Service\Job\MovedJobClasses;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\BackgroundJob\IJob;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;

/**
 * Service class for handling job execution and management
 *
 * This service provides methods for executing jobs, managing job states,
 * and handling job logging. It encapsulates the complex business logic
 * that was previously in the JobTask cron job.
 *
 * @psalm-api
 * @phpstan-type JobArgument array{jobId?: string, forceRun?: bool}
 * @phpstan-type JobResult array{level?: string, message?: string, stackTrace?: array<string>, nextRun?: int}
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.CyclomaticComplexity)
 * @SuppressWarnings(PHPMD.NPathComplexity)
 * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
 * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
 * @SuppressWarnings(PHPMD.MissingImport)
 * @SuppressWarnings(PHPMD.StaticAccess)
 * @SuppressWarnings(PHPMD.CamelCaseVariableName)
 *
 * @spec openspec/specs/job-scheduling/spec.md
 * @spec openspec/specs/execution-trace/spec.md#requirement-execution-id-minted-at-every-entry-point-and-propagated-through-the-pipeline-req-001
 */
class JobService implements JobServiceInterface {

	/**
	 * Retention (ms) applied to error JobLogs.
	 *
	 * Declared once on job_log schema (x-openregister-archival P30D).
	 * See openspec/architecture/adr-004-retention-constants-migrating-to-or-archival.md.
	 *
	 * @var integer
	 */
	private int $errorRetention;

	/**
	 * Retention (ms) applied to successful JobLogs.
	 *
	 * Declared once on job_log schema (x-openregister-archival PT1H).
	 * See openspec/architecture/adr-004-retention-constants-migrating-to-or-archival.md.
	 *
	 * @var integer
	 */
	private int $successRetention;

	/**
	 * The calendar calculator for jobs whose `schedule.type` is `calendar`.
	 *
	 * @var JobCalendarSchedule
	 */
	private JobCalendarSchedule $calendar;

	/**
	 * The clock a calendar job's next slot is measured from; the system clock when null.
	 *
	 * @var ITimeFactory|null
	 */
	private ?ITimeFactory $timeFactory;

	/**
	 * JobService constructor.
	 *
	 * Initializes the job service with required dependencies for job execution
	 * and management operations.
	 *
	 * @param IJobList $jobList The job list manager for background jobs.
	 * @param ORObjectService $objectService The OR ObjectService for data access.
	 * @param IDBConnection $connection Database connection for direct queries.
	 * @param ContainerInterface $containerInterface Container for dependency injection.
	 * @param IUserSession $userSession User session manager.
	 * @param IUserManager $userManager User manager for user operations.
	 * @param IAppConfig $appConfig App config used to read global retention overrides.
	 * @param JobCalendarSchedule|null $calendar The calendar calculator for calendar-scheduled jobs.
	 * @param ITimeFactory|null $timeFactory The clock a calendar job's next slot is measured from.
	 * @param IGroupManager|null $groupManager Decides whether a job's owner is an administrator.
	 *
	 * @psalm-param IJobList $jobList
	 * @psalm-param ORObjectService $objectService
	 * @psalm-param IDBConnection $connection
	 * @psalm-param ContainerInterface $containerInterface
	 * @psalm-param IUserSession $userSession
	 * @psalm-param IUserManager $userManager
	 */
	public function __construct(
		private readonly IJobList $jobList,
		private readonly ORObjectService $objectService,
		private readonly IDBConnection $connection,
		private readonly ContainerInterface $containerInterface,
		private readonly IUserSession $userSession,
		private readonly IUserManager $userManager,
		IAppConfig $appConfig,
		?JobCalendarSchedule $calendar = null,
		?ITimeFactory $timeFactory = null,
		private readonly ?IGroupManager $groupManager = null,
	) {
		$this->calendar = ($calendar ?? new JobCalendarSchedule());
		$this->timeFactory = $timeFactory;
		// One resolver for every log writer: the configured value, else the
		// default the job_log schema declares (platform-admin-defaults).
		[$this->errorRetention, $this->successRetention] = (new RetentionSettings(appConfig: $appConfig))->errorAndSuccess(kind: 'jobLog');

	}//end __construct()

	/**
	 * Calculates the used retention for created logs.
	 *
	 * Consists of the maximum of the retention from the source and the global
	 * retention, unless either is 0 (indefinite retention).
	 *
	 * @param integer ...$retentions The list of retentions in milliseconds to find the maximum duration for.
	 *
	 * @return \DateTime|null The calculated expiry.
	 *
	 * @throws \DateMalformedStringException On invalid datetime composition.
	 *
	 * @TODO: At a later point in time this should be changed to using the most specific source for expiration
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function calculateExpires(...$retentions): ?\DateTime {
		if (in_array(0, $retentions, true) === true) {
			return null;
		}

		return new \DateTime('now +' . max($retentions) . 'milliseconds');
	}//end calculateExpires()

	/**
	 * Truncate message if it exceeds safe database limits
	 *
	 * This method ensures that job log messages don't exceed reasonable length
	 * limits that could cause database performance issues or memory problems.
	 * While the database column is now TEXT type, very long messages should
	 * still be truncated for performance and readability.
	 *
	 * @param string $message The original message to truncate
	 * @param int $maxLength Maximum allowed message length (default: 10000 characters)
	 *
	 * @return string The truncated message with truncation indicator if needed
	 *
	 * @psalm-param    string $message
	 * @psalm-param    int $maxLength
	 * @psalm-return   string
	 * @phpstan-param  string $message
	 * @phpstan-param  int $maxLength
	 * @phpstan-return string
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function truncateMessage(string $message, int $maxLength = 10000): string {
		// If message is within limits, return as-is.
		if (strlen($message) <= $maxLength) {
			return $message;
		}

		// Truncate and add indicator.
		$truncated = substr($message, 0, ($maxLength - 50));
		$truncated .= '... [Message truncated - original length: ' . strlen($message) . ' characters]';

		return $truncated;
	}//end truncateMessage()

	/**
	 * Schedule a job for execution
	 *
	 * This method handles the scheduling of jobs in the background job list.
	 * It checks if the job should be enabled/disabled and schedules it accordingly.
	 *
	 * @param ObjectEntity $job The job ObjectEntity to schedule
	 *
	 * @return ObjectEntity The updated job ObjectEntity
	 *
	 * @psalm-param    ObjectEntity $job
	 * @psalm-return   ObjectEntity
	 * @phpstan-param  ObjectEntity $job
	 * @phpstan-return ObjectEntity
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 *
	 * @orphaned-write-capability exclude Deferred, NOT dismissed — tracked in
	 * ConductionNL/integriq#1534. This method genuinely has zero production
	 * callers, verified on both `origin/development` and the app-id rename
	 * branch, so the finding is pre-existing and real rather than rename damage.
	 * If it is what it looks like, jobs never get their `jobListId` stamped and
	 * so never reach Nextcloud's scheduler — failing silently, the same family
	 * as the stored-jobClass defect. Wiring or removing it is unrelated
	 * behaviour change that does not belong in an app-id rename; #1534 carries
	 * the symptoms to check.
	 */
	public function scheduleJob(ObjectEntity $job): ObjectEntity {
		$jobData = $job->getObject();

		// First: if the job is already scheduled (carries a non-null jobListId)
		// we bail out unchanged. This branch MUST run before the disable check
		// — the previous condition `isEnabled === false || jobListId !== null`
		// ate the early-return at the bottom of the method (already-scheduled
		// jobs had their jobListId cleared on every call). Surfaced by the
		// JobServiceTest::testScheduleJobSkipsAlreadyScheduledJob suite once
		// #1015 unblocked it from running.
		if (isset($jobData['jobListId']) === true
			&& ($jobData['isEnabled'] ?? true) !== false
		) {
			return $job;
		}

		// Now check if the job should be disabled.
		if (($jobData['isEnabled'] ?? true) === false) {
			// @todo fix this (call to protected method).
			// $this->jobList->removeById($jobData['jobListId']);
			$jobData['jobListId'] = null;
			return $this->objectService->saveObject(
				object: $jobData,
				options: RegisterSave::options(register: 'integriq', schema: 'job', uuid: $job->getUuid()),
				// Engine bookkeeping on admin-only config; the caller supplies none of it (99-engine-config-lockdown).
				_rbac: false
			);
		}

		// Oke this is a new job let's schedule it.
		$arguments = ($jobData['arguments'] ?? []);
		$arguments['jobId'] = $job->getUuid();

		// Schedule the job using the new JobTask class.
		$scheduleAfter = ($jobData['scheduleAfter'] ?? null);
		if ($scheduleAfter !== null) {
			$runAfter = (new DateTime($scheduleAfter))->getTimestamp();
			$this->jobList->scheduleAfter(\OCA\Integriq\BackgroundJob\JobTask::class, $runAfter, $arguments);
		}

		if ($scheduleAfter === null) {
			$this->jobList->add(\OCA\Integriq\BackgroundJob\JobTask::class, $arguments);
		}

		// Set the job list id.
		$jobData['jobListId'] = $this->getJobListId(job: \OCA\Integriq\BackgroundJob\JobTask::class);
		// Save the job to the database.
		return $this->objectService->saveObject(
			object: $jobData,
			options: RegisterSave::options(register: 'integriq', schema: 'job', uuid: $job->getUuid()),
			// Engine bookkeeping on admin-only config; the caller supplies none of it (99-engine-config-lockdown).
			_rbac: false
		);

	}//end scheduleJob()

	/**
	 * Get the job list ID of the last job in the list.
	 *
	 * This function retrieves the database ID of the most recently added job
	 * of a specific class from the background job list. This is needed because
	 * the Nextcloud job list doesn't provide a better way to get the last job ID.
	 *
	 * @param class-string<IJob>|IJob $job The job class or instance to find the ID for.
	 *
	 * @return integer|null The job list ID if found, null otherwise.
	 *
	 * @see https://github.com/nextcloud/server/blob/master/lib/private/BackgroundJob/JobList.php#L134
	 *
	 * @psalm-param    class-string<IJob>|IJob $job
	 * @psalm-return   int|null
	 * @phpstan-param  class-string<IJob>|IJob $job
	 * @phpstan-return int|null
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	public function getJobListId(IJob|string $job): ?int {
		// Extract the class name from either string or object.
		$class = $job;
		if ($job instanceof IJob) {
			$class = get_class($job);
		}

		// Build query to find the most recent job of this class.
		$query = $this->connection->getQueryBuilder();
		$query->select('id')
			->from('jobs')
			->where($query->expr()->eq('class', $query->createNamedParameter($class)))
			->orderBy('id', 'DESC')
			->setMaxResults(1);

		// Execute query and fetch result.
		$result = $query->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();

		return ($row['id'] ?? null);
	}//end getJobListId()

	/**
	 * Execute a job based on the provided job ObjectEntity and optional forceRun flag
	 *
	 * This method handles the complete job execution process including:
	 * - Job validation and retrieval
	 * - User session management
	 * - Job execution timing
	 * - Result processing and logging
	 * - Next run scheduling
	 *
	 * @param ObjectEntity $job The job ObjectEntity to be executed
	 * @param bool $forceRun Optional flag to force run the job
	 * @param ExecutionTraceContext|null $trace The active execution trace context. When null (the common
	 *                                          cron/manual-run case), a fresh `job`-entryPoint context
	 *                                          is minted here and its persistence owned by this method
	 *                                          (execution-trace REQ-001/REQ-004). When supplied
	 *                                          (`ExecutionTraceService::replay()`'s job-entryPoint
	 *                                          dispatch), reused instead.
	 * @param bool $scheduled Whether the cron loop (`run()`) started this run. A scheduled run of
	 *                        a job without `userId` acts as the system (SystemWrite); a run
	 *                        started by a person or an event delivery never does.
	 *
	 * @return ObjectEntity|null The job log entry created for this execution
	 *
	 * @throws \OCP\DB\Exception Database operation exceptions
	 * @throws ContainerExceptionInterface Container operation exceptions
	 * @throws NotFoundExceptionInterface When required services are not found
	 *
	 * @psalm-param    ObjectEntity $job
	 * @psalm-return   ObjectEntity|null
	 * @phpstan-param  ObjectEntity $job
	 * @phpstan-return ObjectEntity|null
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 * @spec openspec/specs/execution-trace/spec.md#requirement-execution-id-minted-at-every-entry-point-and-propagated-through-the-pipeline-req-001
	 * @spec openspec/changes/archive/2026-11-25-scheduled-jobs-without-a-user-run-as-system/specs/job-scheduling/spec.md
	 */
	public function executeJob(
		ObjectEntity $job,
		bool $forceRun = false,
		?ExecutionTraceContext $trace = null,
		bool $scheduled = false
	): ?ObjectEntity {
		$run  = new JobRun(job: $job, forceRun: $forceRun, systemWrite: new SystemWrite(container: $this->containerInterface));
		$run->scheduled = $scheduled;
		$gate = $this->checkJobMayRun(run: $run);
		if ($gate['run'] === false) {
			return $gate['log'];
		}

		// Execution-trace REQ-001: minted only once the job is confirmed to run,
		// so a cron tick that finds nothing due produces no trace noise. A trace
		// supplied by `ExecutionTraceService::replay()` is reused instead and
		// persisted by its owner.
		$ownsJobTrace = ($trace === null);
		$run->trace   = ($trace ?? $this->mintJobTrace(job: $job, forceRun: $forceRun));

		$outcome  = $this->runJobAction(run: $run);
		$logEntry = $this->recordJobRun(job: $job, jobData: $run->jobData, forceRun: $forceRun, outcome: $outcome);

		if ($ownsJobTrace === true) {
			$this->persistJobTrace(trace: $run->trace, exception: $outcome['exception']);
		}

		return $logEntry;
	}//end executeJob()

	/**
	 * Decides whether a job may run now, and resolves the user it runs as.
	 *
	 * A disabled job and a job whose configured user is missing or disabled are
	 * skipped with a WARNING log; a job that is not yet due is skipped silently. A force run
	 * ignores the enabled flag and the schedule.
	 *
	 * @param JobRun $run The run.
	 *
	 * @return array{run: bool, log: ObjectEntity|null, user: IUser|null}
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function checkJobMayRun(JobRun $run): array {
		if ($run->forceRun === false && ($run->jobData['isEnabled'] ?? true) === false) {
			return $this->skipJob(run: $run, message: 'This job is disabled');
		}

		if ($this->isJobDue(jobData: $run->jobData, forceRun: $run->forceRun) === false) {
			return ['run' => false, 'log' => null, 'user' => null];
		}

		$refusal = $this->refuseUnsafeJob(run: $run);
		if ($refusal !== null) {
			return $this->skipJob(run: $run, message: $refusal);
		}

		return $this->resolveJobUser(run: $run);
	}//end checkJobMayRun()

	/**
	 * Why a job must not run at all, or null when it may.
	 *
	 * Defence in depth behind the admin-only `job` schema (security review
	 * #3043, iq-b-f3). `jobClass` is resolved from the container and its
	 * `run()` called, so it is limited to integriq's own job actions
	 * (a class in `OCA\Integriq\Service\Job`, or an old name MovedJobClasses
	 * maps there) instead of any container-resolvable class. And a job runs as
	 * its `userId`, which every OpenRegister check in the action sees, while a
	 * scheduled job without one acts as the system; either is honoured only
	 * when the job's owner is that user or an administrator, or when the job has
	 * no owner (a job the app seeded itself). Without a group manager the
	 * administrator question cannot be answered and the job is refused.
	 *
	 * @param JobRun $run The run.
	 *
	 * @return string|null The refusal message for the job log, or null.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function refuseUnsafeJob(JobRun $run): ?string {
		$jobClass = ($run->jobData['jobClass'] ?? null);
		if ($this->isJobActionClass(jobClass: $jobClass) === false) {
			return sprintf('jobClass "%s" is not an integriq job action; skipping job.', json_encode($jobClass));
		}

		$owner = (string)($run->job->getOwner() ?? '');
		$runAs = $this->runAsName(run: $run);
		if ($this->ownerMayRunAs(owner: $owner, runAs: $runAs, run: $run) === true) {
			return null;
		}

		return sprintf(
			'Job owner "%s" may not run this job as "%s"; only an administrator may set another user. Skipping job.',
			$owner,
			$runAs
		);
	}//end refuseUnsafeJob()

	/**
	 * Who a run acts as: its `userId`, or 'the system' for a scheduled run
	 * without one (REQ-JSYS-001). Empty for a manual run without a user.
	 *
	 * @param JobRun $run The run.
	 *
	 * @return string The run-as name.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function runAsName(JobRun $run): string {
		$userId = (string)($run->jobData['userId'] ?? '');
		if ($userId === '' && $run->scheduled === true) {
			return 'the system';
		}

		return $userId;
	}//end runAsName()

	/**
	 * Whether a job's owner may let it run as $runAs: a job without an owner
	 * (seeded by the app), a run with no run-as identity, a run as the owner
	 * itself, or an owner who is an administrator. Without a group manager the
	 * administrator question cannot be answered and the answer is no.
	 *
	 * @param string $owner The job's owner, empty when it has none.
	 * @param string $runAs The run-as name from runAsName().
	 * @param JobRun $run   The run.
	 *
	 * @return bool True when the run may go ahead.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function ownerMayRunAs(string $owner, string $runAs, JobRun $run): bool {
		$userId = (string)($run->jobData['userId'] ?? '');
		if ($owner === '' || $runAs === '' || ($userId !== '' && $owner === $userId)) {
			return true;
		}

		return ($this->groupManager !== null && $this->groupManager->isAdmin($owner) === true);
	}//end ownerMayRunAs()

	/**
	 * Whether a stored jobClass names one of integriq's own job actions.
	 *
	 * @param mixed $jobClass The stored jobClass.
	 *
	 * @return bool True for a class directly in `OCA\Integriq\Service\Job`, also under an old name.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function isJobActionClass(mixed $jobClass): bool {
		if (is_string($jobClass) === false) {
			return false;
		}

		$jobClass = ltrim($jobClass, '\\');
		$jobClass = (MovedJobClasses::NEW_NAMES[$jobClass] ?? $jobClass);

		return str_starts_with($jobClass, 'OCA\\Integriq\\Service\\Job\\') === true
			&& str_contains(substr($jobClass, strlen('OCA\\Integriq\\Service\\Job\\')), '\\') === false;
	}//end isJobActionClass()

	/**
	 * Resolves the user a due job runs as and keeps it on the run; a
	 * configured user that no longer exists skips the job.
	 *
	 * @param JobRun $run The run.
	 *
	 * @return array{run: bool, log: ObjectEntity|null, user: IUser|null}
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function resolveJobUser(JobRun $run): array {
		$userId = ($run->jobData['userId'] ?? null);
		if (empty($userId) === true) {
			return ['run' => true, 'log' => null, 'user' => null];
		}

		$user = $this->userManager->get($userId);
		if ($user === null) {
			// A deleted user is skipped rather than crashing the identity swap.
			return $this->skipJob(run: $run, message: sprintf('Configured userId "%s" does not exist; skipping job.', $userId));
		}

		if ($user->isEnabled() === false) {
			// Disabling an account (offboarding, incident response) stops the jobs that run as it (#2849).
			return $this->skipJob(run: $run, message: sprintf('Configured userId "%s" is disabled; skipping job.', $userId));
		}

		$run->user = $user;
		return ['run' => true, 'log' => null, 'user' => $user];
	}//end resolveJobUser()

	/**
	 * Skips a job with a WARNING log.
	 *
	 * @param JobRun $run     The run.
	 * @param string $message Why the job is skipped.
	 *
	 * @return array{run: bool, log: ObjectEntity|null, user: IUser|null}
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function skipJob(JobRun $run, string $message): array {
		$log = $this->saveJobLog(job: $run->job, jobData: $run->jobData, logData: ['level' => 'WARNING', 'message' => $message]);
		return ['run' => false, 'log' => $log, 'user' => null];
	}//end skipJob()

	/**
	 * Checks whether a job's next run has arrived.
	 *
	 * @param array $jobData The job's data.
	 * @param bool $forceRun Whether this is a force run, which is always due.
	 *
	 * @return bool True when the job is due.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function isJobDue(array $jobData, bool $forceRun): bool {
		$nextRunStr = ($jobData['nextRun'] ?? null);
		if ($forceRun === true || $nextRunStr === null) {
			return true;
		}

		return (new DateTime($nextRunStr) > new DateTime()) === false;
	}//end isJobDue()

	/**
	 * Mints the `job`-entryPoint trace context for a job run.
	 *
	 * @param ObjectEntity $job The job.
	 * @param bool $forceRun Whether this is a force (manual) run.
	 *
	 * @return ExecutionTraceContext The new trace context.
	 *
	 * @spec openspec/specs/execution-trace/spec.md#requirement-execution-id-minted-at-every-entry-point-and-propagated-through-the-pipeline-req-001
	 */
	private function mintJobTrace(ObjectEntity $job, bool $forceRun): ExecutionTraceContext {
		$triggeredBy = 'cron';
		if ($forceRun === true) {
			$triggeredBy = 'manual';
		}

		return new ExecutionTraceContext(
			entryPoint: 'job',
			entryPointId: $job->getUuid(),
			triggeredBy: $triggeredBy
		);
	}//end mintJobTrace()

	/**
	 * Runs the job's action, as the job's user when one is configured.
	 *
	 * The prior session user is always restored, so identity does not bleed across
	 * jobs in the same cron pass (#1006). A thrown exception is captured, not
	 * rethrown, so the caller can log it.
	 *
	 * @param JobRun $run The run, with its trace and user.
	 *
	 * @return array{result: mixed, exception: \Throwable|null, executionTime: int}
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function runJobAction(JobRun $run): array {
		$this->actAsJobUser(run: $run);

		$timeStart = microtime(true);
		$action    = $this->containerInterface->get($run->jobData['jobClass']);
		$outcome   = $this->invokeJobAction(run: $run, action: $action);

		// The job_log schema requires an integer number of milliseconds.
		$outcome['executionTime'] = (int)round((microtime(true) - $timeStart) * 1000);

		return $outcome;
	}//end runJobAction()

	/**
	 * Remember the session user and act as the job's run-as user, if it has one.
	 *
	 * @param JobRun $run The run.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function actAsJobUser(JobRun $run): void {
		$run->priorSessionUser = $this->userSession->getUser();
		if ($run->user !== null) {
			// Volatile: setUser() would also write the session, and a fatal skips
			// the restore in invokeJobAction(). See ADR-099.
			$this->userSession->setVolatileActiveUser($run->user);
		}

	}//end actAsJobUser()

	/**
	 * Calls the job's action, capturing what it throws, and restores the prior
	 * session user afterwards.
	 *
	 * @param JobRun $run    The run.
	 * @param mixed  $action The job's action, from the container.
	 *
	 * @return array{result: mixed, exception: \Throwable|null} The action's result or exception.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function invokeJobAction(JobRun $run, mixed $action): array {
		$arguments = $this->buildJobArguments(run: $run);

		$result = null;
		$exception = null;
		try {
			$result = $run->callAction(action: $action, arguments: $arguments);
		} catch (\Throwable $e) {
			$exception = $e;
		} finally {
			$this->restoreSessionUser(run: $run);
		}

		return ['result' => $result, 'exception' => $exception];
	}//end invokeJobAction()

	/**
	 * Put the prior session user back after a run that acted as its run-as user.
	 *
	 * @param JobRun $run The run.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function restoreSessionUser(JobRun $run): void {
		if ($run->user !== null) {
			$this->userSession->setVolatileActiveUser($run->priorSessionUser);
		}

	}//end restoreSessionUser()

	/**
	 * Builds the arguments passed to a job's action.
	 *
	 * Adds the active trace context and the job's own uuid; neither is persisted
	 * as part of the job's `arguments` field.
	 *
	 * @param JobRun $run The run.
	 *
	 * @return array The action arguments.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function buildJobArguments(JobRun $run): array {
		$arguments = ($run->jobData['arguments'] ?? []);
		if (is_array($arguments) === false) {
			$arguments = [];
		}

		$arguments['_executionTrace'] = $run->trace;
		$arguments['_jobId'] = $run->job->getUuid();

		return $arguments;
	}//end buildJobArguments()

	/**
	 * Writes the job log for a run, then advances the job's timeline.
	 *
	 * The log is written first so a failure saving the job row cannot leave the
	 * timeline advanced with no log entry as evidence.
	 *
	 * @param ObjectEntity $job The job.
	 * @param array $jobData The job's data as loaded.
	 * @param bool $forceRun Whether this is a force run, which keeps the schedule.
	 * @param array{result: mixed, exception: \Throwable|null, executionTime: int} $outcome The run outcome.
	 *
	 * @return ObjectEntity The job log entry.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function recordJobRun(ObjectEntity $job, array $jobData, bool $forceRun, array $outcome): ObjectEntity {
		$jobConfig = $jobData;
		$jobData['lastRun'] = (new DateTime())->format('c');
		if ($forceRun === false) {
			$jobData = $this->scheduleAfterRun(jobData: $jobData, jobConfig: $jobConfig, outcome: $outcome);
		}

		$stackTrace = [];
		if ($forceRun === true) {
			$stackTrace[] = 'Doing a force run for this job, ignoring "enabled" & "nextRun" check...';
		}

		$logData = $this->buildJobLogData(jobConfig: $jobConfig, outcome: $outcome, stackTrace: $stackTrace);
		$logEntry = $this->saveJobLog(job: $job, jobData: $jobData, logData: $logData);

		// System write, unscoped: a cron run has no user, and the run itself was already allowed.
		$this->objectService->saveObject(
			object: $jobData,
			options: RegisterSave::options(register: 'integriq', schema: 'job', uuid: $job->getUuid()),
			_rbac: false,
			_multitenancy: false
		);

		return $logEntry;
	}//end recordJobRun()

	/**
	 * A calendar job's data with its next slot and the fingerprint of the
	 * schedule that slot was computed from.
	 *
	 * After a success and after a failure alike the next run is the first
	 * calendar slot after now (D4): retrying on the next tick would turn a job
	 * meant for seven o'clock into one that runs every five minutes. A calendar
	 * with no slot at all leaves `nextRun` absent: the schema types it as a date-time.
	 *
	 * @param array $jobData The job's data.
	 *
	 * @return array The job's data with `nextRun` and `scheduleFingerprint` set.
	 *
	 * @spec openspec/changes/archive/2026-11-24-automation-job-calendar-schedules/specs/job-scheduling/spec.md#requirement-the-next-run-follows-the-calendar-after-success-and-after-failure-req-jcal-002
	 */
	private function withCalendarNextRun(array $jobData): array {
		$schedule = $jobData['schedule'];
		$next = $this->calendar->nextRunAfter(after: $this->now(), calendar: $schedule);

		unset($jobData['nextRun']);
		if ($next !== null) {
			$jobData['nextRun'] = $next->format('c');
		}

		$jobData['scheduleFingerprint'] = $this->calendar->fingerprint(schedule: $schedule);

		return $jobData;
	}//end withCalendarNextRun()

	/**
	 * Whether a calendar job's stored next run has to be computed first.
	 *
	 * True when the next run was never computed from this schedule: the job
	 * has no fingerprint yet (created through OpenRegister's objects endpoint
	 * or imported) or its schedule changed since (D3). A job whose fingerprint
	 * matches and whose `nextRun` is empty has a calendar with no slot.
	 *
	 * @param array $jobData The job's data.
	 *
	 * @return boolean True when the next run must be computed before the job may run.
	 *
	 * @spec openspec/changes/archive/2026-11-24-automation-job-calendar-schedules/specs/job-scheduling/spec.md#requirement-the-next-run-follows-the-calendar-after-success-and-after-failure-req-jcal-002
	 */
	private function calendarNeedsNextRun(array $jobData): bool {
		return ($jobData['scheduleFingerprint'] ?? null) !== $this->calendar->fingerprint(schedule: $jobData['schedule']);
	}//end calendarNeedsNextRun()

	/**
	 * Computes and saves a calendar job's next run without running it.
	 *
	 * @param ObjectEntity $job The job.
	 * @param array $jobData The job's data.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-automation-job-calendar-schedules/specs/job-scheduling/spec.md#requirement-the-next-run-follows-the-calendar-after-success-and-after-failure-req-jcal-002
	 */
	private function scheduleCalendarJob(ObjectEntity $job, array $jobData): void {
		// System write, unscoped: the cron pass that schedules it has no user.
		$this->objectService->saveObject(
			object: $this->withCalendarNextRun(jobData: $jobData),
			options: RegisterSave::options(register: 'integriq', schema: 'job', uuid: $job->getUuid()),
			_rbac: false,
			_multitenancy: false
		);
	}//end scheduleCalendarJob()

	/**
	 * The current moment.
	 *
	 * @return DateTimeImmutable Now, from the injected clock when there is one.
	 *
	 * @spec openspec/changes/archive/2026-11-24-automation-job-calendar-schedules/specs/job-scheduling/spec.md#requirement-the-next-run-follows-the-calendar-after-success-and-after-failure-req-jcal-002
	 */
	private function now(): DateTimeImmutable {
		if ($this->timeFactory !== null) {
			return $this->timeFactory->now();
		}

		return new DateTimeImmutable();
	}//end now()

	/**
	 * Checks whether a job runs only once.
	 *
	 * The schema declares `singleRun`; `isSingleRun` is still accepted as the
	 * spelling this service read before.
	 *
	 * @param array $jobConfig The job's data as loaded.
	 *
	 * @return bool True for a single-run job.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function isSingleRunJob(array $jobConfig): bool {
		return ($jobConfig['singleRun'] ?? null) === true || ($jobConfig['isSingleRun'] ?? null) === true;
	}//end isSingleRunJob()

	/**
	 * Calculates a job's next run, truncated to the minute.
	 *
	 * After a failure the job advances by its interval, so it doesn't block the
	 * next cron tick.
	 *
	 * @param array $jobConfig The job's data as loaded.
	 * @param array{result: mixed, exception: \Throwable|null, executionTime: int} $outcome The run outcome.
	 *
	 * @return DateTime The next run.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function calculateNextRun(array $jobConfig, array $outcome): DateTime {
		$nextRunDt = $this->calculateNextRunAfterResult(jobConfig: $jobConfig, result: $outcome['result']);
		if ($outcome['exception'] !== null) {
			$nextRunDt = new DateTime('now + ' . ((int)($jobConfig['interval'] ?? 0)) . ' seconds');
		}

		$nextRunDt->setTime(hour: (int)$nextRunDt->format('H'), minute: (int)$nextRunDt->format('i'));

		return $nextRunDt;
	}//end calculateNextRun()

	/**
	 * Sets the next run of a scheduled (not forced) run, and disables a single-run job that succeeded.
	 *
	 * @param array $jobData The job data being saved.
	 * @param array $jobConfig The job's data as loaded.
	 * @param array{result: mixed, exception: \Throwable|null, executionTime: int} $outcome The run outcome.
	 *
	 * @return array The job data with its next run.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function scheduleAfterRun(array $jobData, array $jobConfig, array $outcome): array {
		$isCalendar = $this->calendar->isCalendar(jobData: $jobConfig);
		if ($isCalendar === true) {
			$jobData = $this->withCalendarNextRun(jobData: $jobData);
		}

		if ($isCalendar === false) {
			$jobData['nextRun'] = $this->calculateNextRun(jobConfig: $jobConfig, outcome: $outcome)->format('c');
		}

		if ($this->isSingleRunJob(jobConfig: $jobConfig) === true && $outcome['exception'] === null) {
			$jobData['isEnabled'] = false;
		}

		return $jobData;
	}//end scheduleAfterRun()

	/**
	 * Calculates the next run after a run that returned normally.
	 *
	 * A batched action with work left (`resumeSoon`) runs again on the next tick;
	 * a later rate-limit `nextRun` in the result, rounded up to the minute, wins.
	 *
	 * @param array $jobConfig The job's data as loaded.
	 * @param mixed $result The action's result.
	 *
	 * @return DateTime The next run.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function calculateNextRunAfterResult(array $jobConfig, mixed $result): DateTime {
		$nextRunDt = new DateTime('now + ' . ($jobConfig['interval'] ?? 0) . ' seconds');
		if (($result['resumeSoon'] ?? false) === true) {
			$nextRunDt = new DateTime();
		}

		if (isset($result['nextRun']) === false) {
			return $nextRunDt;
		}

		$nextRunRateLimit = DateTime::createFromFormat('U', (string)$result['nextRun'], $nextRunDt->getTimezone());
		if ($nextRunRateLimit === false) {
			return $nextRunDt;
		}

		if ($nextRunRateLimit->format('s') !== '00') {
			$nextRunRateLimit->modify('next minute');
		}

		if ($nextRunRateLimit > $nextRunDt) {
			return $nextRunRateLimit;
		}

		return $nextRunDt;
	}//end calculateNextRunAfterResult()

	/**
	 * Builds the job log data for a run.
	 *
	 * @param array $jobConfig The job's data as loaded.
	 * @param array{result: mixed, exception: \Throwable|null, executionTime: int} $outcome The run outcome.
	 * @param string[] $stackTrace The stack trace collected so far.
	 *
	 * @return array The log data.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function buildJobLogData(array $jobConfig, array $outcome, array $stackTrace): array {
		if ($outcome['exception'] !== null) {
			return $this->buildJobErrorLogData(jobConfig: $jobConfig, outcome: $outcome, stackTrace: $stackTrace);
		}

		$expiry = $this->calculateExpires(...[((int)($jobConfig['logRetention'] ?? 0) * 1000), $this->successRetention]);
		$logData = [
			'level' => 'SUCCESS',
			'message' => 'Success',
			'executionTime' => $outcome['executionTime'],
			'expires' => $expiry?->format('c'),
		];

		$result = $outcome['result'];
		if (is_array($result) === true) {
			$logData = $this->applyJobResultToLogData(logData: $logData, result: $result, jobConfig: $jobConfig);
			if (isset($result['stackTrace']) === true) {
				$stackTrace = array_merge($stackTrace, $result['stackTrace']);
			}
		}

		$logData['stackTrace'] = $stackTrace;

		return $logData;
	}//end buildJobLogData()

	/**
	 * Applies the level and message an action returned to the log data.
	 *
	 * A level other than SUCCESS takes the error retention for its expiry.
	 *
	 * @param array $logData The log data so far.
	 * @param array $result The action's result.
	 * @param array $jobConfig The job's data as loaded.
	 *
	 * @return array The updated log data.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function applyJobResultToLogData(array $logData, array $result, array $jobConfig): array {
		if (isset($result['level']) === true) {
			$logData['level'] = $result['level'];
			if ($result['level'] !== 'SUCCESS') {
				$logData['expires'] = $this->calculateErrorExpiry(jobConfig: $jobConfig)?->format('c');
			}
		}

		if (isset($result['message']) === true) {
			$logData['message'] = $this->truncateMessage(message: $result['message']);
		}

		return $logData;
	}//end applyJobResultToLogData()

	/**
	 * Builds the job log data for a run whose action threw.
	 *
	 * @param array $jobConfig The job's data as loaded.
	 * @param array{result: mixed, exception: \Throwable, executionTime: int} $outcome The run outcome.
	 * @param string[] $stackTrace The stack trace collected so far.
	 *
	 * @return array The log data.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function buildJobErrorLogData(array $jobConfig, array $outcome, array $stackTrace): array {
		$exception = $outcome['exception'];
		$stackTrace = array_merge($stackTrace, $this->describeThrowableFrames(exception: $exception));
		$expiresDate = $this->calculateErrorExpiry(jobConfig: $jobConfig);

		return [
			'level' => 'ERROR',
			'message' => $this->truncateMessage(
				message: sprintf('%s: %s', get_class($exception), $exception->getMessage())
			),
			'executionTime' => $outcome['executionTime'],
			'stackTrace' => $stackTrace,
			'expires' => $expiresDate?->format('c'),
		];
	}//end buildJobErrorLogData()

	/**
	 * Calculates the expiry of an error log for a job.
	 *
	 * @param array $jobConfig The job's data as loaded.
	 *
	 * @return \DateTime|null The expiry, or null to keep the log indefinitely.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function calculateErrorExpiry(array $jobConfig): ?\DateTime {
		$errorRetention = (int)($jobConfig['errorRetention'] ?? 0);

		return $this->calculateExpires(...[($errorRetention * 1000), $this->errorRetention]);
	}//end calculateErrorExpiry()

	/**
	 * Describes up to 50 frames of a throwable's trace as `file:line` or `Class::function`.
	 *
	 * @param \Throwable $exception The throwable.
	 *
	 * @return string[] The frame descriptions.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function describeThrowableFrames(\Throwable $exception): array {
		$frames = [];
		foreach (array_slice($exception->getTrace(), 0, 50) as $frame) {
			$frames[] = $this->describeFrame(frame: $frame);
		}

		return $frames;
	}//end describeThrowableFrames()

	/**
	 * Describes one stack frame: its file and line, else its class and function, else its function.
	 *
	 * @param array $frame One frame of a throwable's trace.
	 *
	 * @return string The frame description.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function describeFrame(array $frame): string {
		if (isset($frame['file']) === true) {
			return $frame['file'] . ':' . ($frame['line'] ?? '?');
		}

		if (isset($frame['class']) === true) {
			return $frame['class'] . ($frame['type'] ?? '::') . $frame['function'];
		}

		return $frame['function'];
	}//end describeFrame()

	/**
	 * Persists a self-minted job trace once the run completes (execution-trace REQ-004).
	 *
	 * Best-effort: a persistence failure must not fail the job run it observes.
	 *
	 * @param ExecutionTraceContext $trace The trace context.
	 * @param \Throwable|null $exception The exception the action threw, if any.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/execution-trace/spec.md#requirement-execution-id-minted-at-every-entry-point-and-propagated-through-the-pipeline-req-001
	 */
	private function persistJobTrace(ExecutionTraceContext $trace, ?\Throwable $exception): void {
		$status = 'success';
		$error = null;
		if ($exception !== null) {
			$status = 'failed';
			$error = ['message' => $exception->getMessage(), 'ruleType' => null, 'ruleName' => null];
		}

		try {
			$this->containerInterface->get(ExecutionTraceService::class)->persist(
				trace: $trace,
				status: $status,
				error: $error
			);
		} catch (\Throwable $persistError) {
			// JobService has no injected logger; the job_log entry already
			// captures the run's own outcome.
			unset($persistError);
		}
	}//end persistJobTrace()

	/**
	 * Turns a list of frame strings into the string-keyed object the job_log schema accepts, or null when empty.
	 *
	 * @param mixed $frames The frames of the log entry.
	 *
	 * @return array<string, mixed>|null The frames keyed `frame_0`, `frame_1`, and so on.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function normaliseStackTrace(mixed $frames): ?array {
		if (empty($frames) === true) {
			return null;
		}

		$normalised = [];
		foreach (array_values((array)$frames) as $frameIndex => $frameValue) {
			$normalised['frame_' . $frameIndex] = $frameValue;
		}

		return $normalised;
	}//end normaliseStackTrace()

	/**
	 * Save a job log entry via ObjectService.
	 *
	 * @param ObjectEntity $job The job ObjectEntity.
	 * @param array $jobData The job data array.
	 * @param array $logData The log fields to store.
	 *
	 * @return ObjectEntity The saved job_log ObjectEntity.
	 * @throws \OCP\DB\Exception
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private function saveJobLog(ObjectEntity $job, array $jobData, array $logData): ObjectEntity {
		$logObject = array_merge(
			[
				'jobId' => $job->getUuid(),
				'jobClass' => $jobData['jobClass'] ?? null,
				'jobListId' => $jobData['jobListId'] ?? null,
				// The user the job runs as, null for a system job (#2853).
				'userId' => self::runAsUserId(jobData: $jobData),
				'arguments' => $jobData['arguments'] ?? [],
				'lastRun' => $jobData['lastRun'] ?? null,
				'nextRun' => $jobData['nextRun'] ?? null,
				'created' => (new DateTime())->format('c'),
			],
			$logData
		);

		// The job_log schema types `stackTrace` as 'object or null', but it is built
		// as a numerically-indexed list of frame strings (which JSON-encodes to an
		// array). Normalise it to a string-keyed object (or null when empty) so it
		// passes OpenRegister object validation instead of failing with a 500.
		$logObject['stackTrace'] = $this->normaliseStackTrace(frames: ($logObject['stackTrace'] ?? []));

		// Default expiry per level if not already set.
		if (isset($logObject['expires']) === false) {
			switch ($logObject['level'] ?? '') {
				case 'INFO':
					$logObject['expires'] = (new DateTime('+1 hour'))->format('c');
					break;
				case 'WARNING':
				case 'ERROR':
					$logObject['expires'] = (new DateTime('+3 days'))->format('c');
					break;
				default:
					$logObject['expires'] = (new DateTime('+30 days'))->format('c');
			}
		}

		// System write, unscoped: a cron run has no user, and the run itself was already allowed.
		return $this->objectService->saveObject(
			object: $logObject,
			options: RegisterSave::options(register: 'integriq', schema: 'job_log'),
			_rbac: false,
			_multitenancy: false
		);
	}//end saveJobLog()

	/**
	 * The user a job runs as, or null when it runs as the system.
	 *
	 * @param array $jobData The job's data.
	 *
	 * @return string|null The run-as user id.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	private static function runAsUserId(array $jobData): ?string {
		$userId = ($jobData['userId'] ?? null);
		if (is_string($userId) === false || $userId === '') {
			return null;
		}

		return $userId;
	}//end runAsUserId()

	/**
	 * Whether a scheduled job runs on this tick; a calendar job without a slot gets one saved instead.
	 *
	 * @param ObjectEntity $job The job to judge.
	 *
	 * @return bool True when the job must be executed now.
	 */
	private function isDueToRun(ObjectEntity $job): bool {
		$jobData = $job->getObject();
		$nextRun = ($jobData['nextRun'] ?? null);
		$isCalendar = $this->calendar->isCalendar(jobData: $jobData) === true;

		// A calendar job without a next run, or whose calendar was edited,
		// gets its next slot computed and saved; it does not run on this tick.
		if ($isCalendar === true && $this->calendarNeedsNextRun(jobData: $jobData) === true) {
			try {
				$this->scheduleCalendarJob(job: $job, jobData: $jobData);
			} catch (\Throwable $e) {
				// A malformed calendar or a failed save must not stop the
				// remaining jobs of this pass.
				unset($e);
			}

			return false;
		}

		// A calendar job whose calendar has no slot never runs on its own.
		if ($isCalendar === true && empty($nextRun) === true) {
			return false;
		}

		// Skip jobs that are not yet due.
		return ($nextRun === null || (new DateTime($nextRun)) <= new DateTime());
	}//end isDueToRun()

	/**
	 * Run all jobs that are scheduled to run (nextRun <= now).
	 *
	 * @return ObjectEntity[] Array of job log results.
	 *
	 * @psalm-return   array<ObjectEntity>
	 * @phpstan-return ObjectEntity[]
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	public function run(): array {
		// Fetch all jobs that are enabled and whose nextRun is in the past or null.
		$matches = $this->objectService->findAll(
			config: [
				'filters' => [
					'register' => 'integriq',
					'schema' => 'job',
					'isEnabled' => true,
				],
			],
			// Engine read: a cron run or an anonymous caller has no user (99-engine-config-lockdown).
			_rbac: false
		);
		$jobs = ($matches['results'] ?? $matches);
		$results = [];

		foreach ($jobs as $job) {
			if ($this->isDueToRun(job: $job) === false) {
				continue;
			}

			// Per-job isolation (#1005): a throw inside executeJob must NOT
			// skip remaining due jobs in this cron pass, and must NOT leave
			// the failing job's nextRun unchanged (otherwise it stays "due
			// immediately" and re-blocks every subsequent tick).
			try {
				$log = $this->executeJob(job: $job, scheduled: true);
				if ($log !== null) {
					$results[] = $log;
				}
			} catch (\Throwable $e) {
				// ExecuteJob() handles its own error logging and timeline advancement
				// (H3 fix). This catch only fires if executeJob itself throws due to
				// an infrastructure failure (e.g. saveObject/saveJobLog DB error).
				// Swallow and continue so remaining jobs still execute this cron pass.
				unset($e);
				continue;
			}//end try
		}//end foreach

		return $results;
	}//end run()
}//end class

<?php

/**
 * Integriq Job → Flow migration generator.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Task 3.3 of `flow-native-synchronization` ("Jobs → trigger-schedule flows"):
 * renders an existing Job entity into a GENERATED FLOW DOCUMENT whose start node
 * is `openregister.trigger-schedule`, followed by the one step that does what
 * the job's action does.
 *
 * It writes a document and nothing else. It creates no flow, deletes no job,
 * touches no `oc_jobs` row, and never enables anything: `enabled` is `false` on
 * every document it produces, exactly like `SynchronizationFlowGenerator`.
 *
 * WHAT IT EMITS
 * -------------
 *   openregister.trigger-schedule       (cron, derived from the job's interval)
 *     → openconnector.synchronization-run   (SynchronizationAction jobs)
 *       or openregister.sub-flow            (FlowAction jobs)
 *     → openregister.end
 *
 * THE ITEM SHAPE AT EACH STEP
 * ---------------------------
 * A scheduled run is queued by `FlowScheduleService::fire()` with an EMPTY
 * subject, and `FlowItems::fromSubject()` turns any subject into exactly ONE
 * item. So the step after the trigger is handed a single item whose `json` is
 * empty — which is what makes this shape safe: `SynchronizationRunNode::execute()`
 * returns `[]` for an empty item list, so a step reached with zero items would
 * run the synchronization ZERO times while reporting success. One item means it
 * runs exactly once, which is what the job did. It then emits one item per
 * synchronised object, and `openregister.end` accepts any list, so nothing
 * downstream depends on that count. `openregister.sub-flow` with `fanOut: false`
 * likewise invokes the child flow ONCE for the whole item list — matching
 * `FlowAction`, which runs the flow once per job tick, not once per anything.
 *
 * A JOB HAS NO CRON EXPRESSION
 * ----------------------------
 * The job schema carries `interval` — a number of SECONDS — and `JobService`
 * computes `nextRun = now + interval` AFTER each run: a relative cadence that
 * drifts by however long the run took. `openregister.trigger-schedule` takes a
 * five-field cron: an ABSOLUTE wall-clock cadence. The two only coincide when
 * the interval divides the hour (or the day) evenly, so the generator translates
 * exactly those intervals and REFUSES the rest by name. Rounding 7 minutes to 5
 * or 10 would change how often the job runs, silently, which is the one thing a
 * migration generator must never do.
 *
 * KNOWN DEVIATIONS FROM THE LEGACY RUNNER (deliberate, not hidden)
 * ---------------------------------------------------------------
 *  - `allowParallelRuns` is NOT a refusal even when true. Nothing reads it:
 *    `JobService` never looks at it, and `JobTask` hard-codes
 *    `setAllowParallelRuns(false)`, so the legacy runner is already singleton.
 *    `FlowScheduleService` is singleton too (it skips a due flow whose previous
 *    run has not finished), so the generated flow behaves the same. Refusing
 *    here would block a migration to preserve behaviour that does not exist.
 *  - `timeSensitive` is likewise inert in `JobService`; the poll cadence is
 *    `JobTask`'s fixed 300s either way, and `FlowScheduleWorker` also ticks at
 *    300s. Same resolution, so no refusal.
 *  - The generated document sets `trigger: schedule` and `cron` at the TOP
 *    level as well as on the trigger node. `FlowScheduleService::scheduleOf()`
 *    reads the flow's own columns, not the node's config, so a document that
 *    only configured the node would validate, save, and never fire.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use InvalidArgumentException;
use OCA\Integriq\Exception\EntityNotMigratableException;
use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Kernel\FlowNodeIds;
use OCA\Integriq\Service\Job\MovedJobClasses;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IUserManager;

/**
 * Renders a Job into a disabled, reviewable trigger-schedule flow document.
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/tasks.md#3-migration--deprecation
 */
class JobToFlowGenerator implements JobToFlowGeneratorInterface {

	/**
	 * The item key the synchronization result is written under.
	 *
	 * @var string
	 */
	public const KEY_SYNC_RESULT = 'syncResult';

	/**
	 * The job action that runs a synchronization.
	 *
	 * @var string
	 */
	private const ACTION_SYNCHRONIZATION = 'OCA\Integriq\Service\Job\SynchronizationAction';

	/**
	 * The job action that runs a flow.
	 *
	 * @var string
	 */
	private const ACTION_FLOW = 'OCA\Integriq\Service\Job\FlowAction';

	/**
	 * The job action that pings a source.
	 *
	 * @var string
	 */
	private const ACTION_PING = 'OCA\Integriq\Service\Job\PingAction';

	/**
	 * The job action that emits a CloudEvent.
	 *
	 * @var string
	 */
	private const ACTION_EVENT = 'OCA\Integriq\Service\Job\EventAction';

	/**
	 * The job arguments each supported action's node actually consumes.
	 *
	 * `jobId` is on every list: `JobService::scheduleJob()` injects it into the
	 * arguments it hands the background job, so a stored copy names the job
	 * itself — which the generated flow already records in its description.
	 *
	 * @var array<string, array<int, string>>
	 */
	private const CONSUMED_ARGUMENTS = [
		self::ACTION_SYNCHRONIZATION => ['jobId', 'synchronizationId', 'force'],
		self::ACTION_FLOW => ['jobId', 'flowId'],
	];

	/**
	 * The app-config key naming the account converted jobs run as.
	 *
	 * A background job has no session and no owner worth inheriting, so the
	 * identity its converted flow acts as is an administrative decision rather
	 * than something derivable from the job. It is configured once per instance
	 * and read here; there is deliberately no default, because every candidate
	 * default is a guess about consent (see `actingIdentityRefusals()`).
	 *
	 * @var string
	 */
	public const RUN_AS_CONFIG_KEY = 'job_flow_run_as';

	/**
	 * Constructor.
	 *
	 * @param MigrationEntityReader $reader Reads the Job entity out of OpenRegister.
	 * @param JobIntervalCron $cadence Translates the job's interval into a cron expression.
	 * @param MigrationSubject $subject Reads the job's identity for names and traceability.
	 * @param IL10N $l10n Translations.
	 * @param IAppConfig $appConfig Reads the configured acting account.
	 * @param IUserManager $userManager Proves that account exists before a flow claims it.
	 * @param JobCalendarSchedule|null $calendar Translates a calendar schedule into a cron expression.
	 */
	public function __construct(
		private readonly MigrationEntityReader $reader,
		private readonly JobIntervalCron $cadence,
		private readonly MigrationSubject $subject,
		private readonly IL10N $l10n,
		private readonly IAppConfig $appConfig,
		private readonly IUserManager $userManager,
		private readonly ?JobCalendarSchedule $calendar = null,
	) {

	}//end __construct()

	/**
	 * The account converted jobs act as, or an empty string when unconfigured.
	 *
	 * @return string The uid.
	 */
	private function runAsUid(): string {
		return trim(
			$this->appConfig->getValueString(
				app: AppIdentity::APP_ID,
				key: self::RUN_AS_CONFIG_KEY,
				default: ''
			)
		);

	}//end runAsUid()

	/**
	 * Generate the flow document for a job named by reference.
	 *
	 * @param string $reference The job's uuid, slug or reference.
	 *
	 * @return array The flow document.
	 *
	 * @throws EntityNotMigratableException When the job cannot be read, or uses a
	 *                                      feature the flow vocabulary cannot express.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function generateFor(string $reference): array {
		return $this->generateFrom(
			job: $this->reader->read(reference: $reference, schema: 'job', subject: 'job')
		);

	}//end generateFor()

	/**
	 * Generate the flow document for an already-read job.
	 *
	 * Nothing is persisted: the caller decides what to do with the document, and
	 * the document itself is disabled.
	 *
	 * @param array $job The job's serialised record.
	 *
	 * @return array The flow document.
	 *
	 * @throws EntityNotMigratableException When the job uses a feature the flow
	 *                                      vocabulary cannot express.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function generateFrom(array $job): array {
		$reasons = $this->refusalsFor(job: $job);
		if ($reasons !== []) {
			throw new EntityNotMigratableException(
				subject: 'job',
				message: $this->l10n->t(
					'The job "%1$s" cannot be migrated to a flow yet: %2$s unsupported feature(s).',
					[$this->subject->labelOf(entity: $job), (string)count($reasons)]
				),
				reasons: $reasons
			);
		}

		$reference = $this->subject->referenceOf(entity: $job);
		$cron = $this->cronOf(job: $job);
		$nodes = $this->nodesFor(job: $job, cron: $cron);

		return [
			'name' => $this->l10n->t('%1$s (generated from job)', [$this->subject->labelOf(entity: $job)]),
			'description' => $this->describe(job: $job, reference: $reference, cron: $cron),
			'enabled' => false,
			'trigger' => 'schedule',
			'cron' => $cron,
			'nodes' => $nodes,
			'edges' => $this->edgesFor(nodes: $nodes),
		];

	}//end generateFrom()

	/**
	 * Every feature of this job the flow vocabulary cannot express.
	 *
	 * An empty list means the job is migratable. A non-empty one is the refusal:
	 * emitting a flow anyway would replace a scheduled action with silence.
	 *
	 * @param array $job The job's serialised record.
	 *
	 * @return array<int, string> One sentence per unsupported feature.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function refusalsFor(array $job): array {
		return array_merge(
			$this->identityRefusals(job: $job),
			$this->actingIdentityRefusals(),
			$this->scheduleRefusals(job: $job),
			$this->actionRefusals(job: $job)
		);

	}//end refusalsFor()

	/**
	 * Refusals about WHO the generated flow runs as.
	 *
	 * OpenRegister's `trigger-schedule` requires a `runAs` naming an existing
	 * account and refuses to fall back to the flow's owner: nobody is present
	 * when a schedule fires, and authoring a flow is not consent to unattended
	 * execution as its author.
	 *
	 * A background job carries no such identity either — it has no session, and
	 * the user it happens to be associated with (when it has one at all) never
	 * agreed to a converted flow running indefinitely under their name. So the
	 * account is configured per instance rather than derived, and generation is
	 * REFUSED when it is missing.
	 *
	 * Refusing is the point. The alternative — generating a flow without a
	 * `runAs` — produces a document openregister rejects on save, so the
	 * failure would surface later, further away, and as somebody else's error.
	 *
	 * @return array<int, string> The refusal reasons.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function actingIdentityRefusals(): array {
		$runAs = $this->runAsUid();

		if ($runAs === '') {
			return [
				$this->l10n->t(
					'No acting account is configured, so a converted job would have no identity to run as. '
					. 'A schedule fires with nobody present, and the job\'s own owner is not used as a '
					. 'fallback. Set the "%1$s" setting to an existing account first.',
					[self::RUN_AS_CONFIG_KEY]
				),
			];
		}

		if ($this->userManager->get($runAs) === null) {
			return [
				$this->l10n->t(
					'The configured acting account "%1$s" is not an existing user, so every flow generated '
					. 'from a job would be refused when saved. Point "%2$s" at an account that exists.',
					[$runAs, self::RUN_AS_CONFIG_KEY]
				),
			];
		}

		return [];

	}//end actingIdentityRefusals()

	/**
	 * Refusals about naming the job at all.
	 *
	 * @param array $job The job's serialised record.
	 *
	 * @return array<int, string> The refusal reasons.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function identityRefusals(array $job): array {
		if ($this->subject->referenceOf(entity: $job) !== '') {
			return [];
		}

		return [
			$this->l10n->t(
				'The job carries no uuid, slug or reference, so the generated flow could not record what it '
				. 'was generated from and nobody could trace it back.'
			),
		];

	}//end identityRefusals()

	/**
	 * Refusals about WHEN the job runs.
	 *
	 * @param array $job The job's serialised record.
	 *
	 * @return array<int, string> The refusal reasons.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function scheduleRefusals(array $job): array {
		$cadence = $this->intervalRefusals(job: $job);
		if ($this->calendar()->isCalendar(jobData: $job) === true) {
			$cadence = $this->calendarRefusals(job: $job);
		}

		return array_merge(
			$cadence,
			$this->delayedStartRefusals(job: $job),
			$this->singleRunRefusals(job: $job),
			$this->runIdentityRefusals(job: $job)
		);
	}//end scheduleRefusals()

	/**
	 * Refusals about a calendar schedule a cron would have to say.
	 *
	 * A calendar with weekdays and whole times becomes `m h * * d`. Every other
	 * field is refused by name and never rounded or dropped: a flow that ran on
	 * the 31st instead of the last working day would be a different job.
	 *
	 * @param array $job The job's serialised record.
	 *
	 * @return array<int, string> The refusal reasons.
	 *
	 * @spec openspec/changes/archive/2026-11-24-automation-job-calendar-schedules/specs/job-scheduling/spec.md#requirement-a-calendar-job-migrates-to-a-flow-only-when-a-cron-can-say-it-req-jcal-004
	 */
	private function calendarRefusals(array $job): array {
		try {
			$fields = $this->calendar()->cronRefusals(calendar: $job['schedule'], serverZone: date_default_timezone_get());
		} catch (InvalidArgumentException $e) {
			return [$this->l10n->t('schedule: the calendar is not valid (%1$s).', [$e->getMessage()])];
		}

		return array_map(
			fn (string $field): string => $this->l10n->t(
				'%1$s: a five-field cron says weekdays and times of day in the server\'s time zone, with one '
				. 'minute for all times; it cannot say this part of the calendar, and dropping it would change '
				. 'when the job runs.',
				[$field]
			),
			$fields
		);
	}//end calendarRefusals()

	/**
	 * The cron the generated flow runs on.
	 *
	 * @param array $job The job's serialised record, already free of refusals.
	 *
	 * @return string The five-field cron.
	 *
	 * @spec openspec/changes/archive/2026-11-24-automation-job-calendar-schedules/specs/job-scheduling/spec.md#requirement-a-calendar-job-migrates-to-a-flow-only-when-a-cron-can-say-it-req-jcal-004
	 */
	private function cronOf(array $job): string {
		if ($this->calendar()->isCalendar(jobData: $job) === true) {
			return $this->calendar()->cronFor(calendar: $job['schedule']);
		}

		return (string)$this->cadence->cronFor(seconds: $this->intervalOf(job: $job));
	}//end cronOf()

	/**
	 * The calendar calculator.
	 *
	 * @return JobCalendarSchedule The calculator.
	 */
	private function calendar(): JobCalendarSchedule {
		return ($this->calendar ?? new JobCalendarSchedule());
	}//end calendar()

	/**
	 * Refusals about the interval a schedule trigger would need as a cron.
	 *
	 * @param array $job The job's serialised record.
	 *
	 * @return array<int, string> The refusal reasons.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function intervalRefusals(array $job): array {
		$interval = $this->intervalOf(job: $job);

		if ($interval <= 0) {
			return [
				$this->l10n->t(
					'interval "%1$s": a schedule trigger needs a cadence, and a job with no positive interval '
					. 'has none to translate.',
					[(string)($job['interval'] ?? '')]
				),
			];
		}

		if ($this->cadence->cronFor(seconds: $interval) !== null) {
			return [];
		}

		return [
			$this->l10n->t(
				'interval %1$s seconds: a five-field cron is absolute wall-clock time, so only an interval '
				. 'that divides the hour or the day evenly is the same cadence. The expressible intervals '
				. 'are: %2$s. Rounding to the nearest one would change how often this job runs.',
				[
					(string)$interval,
					implode(', ', array_map('strval', $this->cadence->expressibleIntervals())),
				]
			),
		];
	}//end intervalRefusals()

	/**
	 * The refusal for a delayed-start job, which a cron cannot bound.
	 *
	 * @param array $job The job's serialised record.
	 *
	 * @return array<int, string> The refusal reasons.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function delayedStartRefusals(array $job): array {
		if (trim((string)($job['scheduleAfter'] ?? '')) === '') {
			return [];
		}

		return [
			$this->l10n->t(
				'scheduleAfter "%1$s": a cron expression has no "not before" bound, so a delayed-start job '
				. 'would begin firing on the next tick instead.',
				[trim((string)$job['scheduleAfter'])]
			),
		];
	}//end delayedStartRefusals()

	/**
	 * The refusal for a job that runs once, which a schedule trigger cannot do.
	 *
	 * @param array $job The job's serialised record.
	 *
	 * @return array<int, string> The refusal reasons.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function singleRunRefusals(array $job): array {
		if ($this->isSingleRun(job: $job) === false) {
			return [];
		}

		return [
			$this->l10n->t(
				'singleRun: a schedule trigger fires for as long as the flow is enabled; there is no '
				. '"run once and disable myself" in the cron vocabulary.'
			),
		];
	}//end singleRunRefusals()

	/**
	 * The refusal for a job that runs as a user, which a generated flow cannot keep.
	 *
	 * @param array $job The job's serialised record.
	 *
	 * @return array<int, string> The refusal reasons.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function runIdentityRefusals(array $job): array {
		if (trim((string)($job['userId'] ?? '')) === '') {
			return [];
		}

		return [
			$this->l10n->t(
				'userId "%1$s": a scheduled flow runs as its OWNER — the account that creates it — and a '
				. 'generated document cannot set an owner, so the run identity would silently change.',
				[trim((string)$job['userId'])]
			),
		];
	}//end runIdentityRefusals()

	/**
	 * Refusals about WHAT the job does.
	 *
	 * @param array $job The job's serialised record.
	 *
	 * @return array<int, string> The refusal reasons.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function actionRefusals(array $job): array {
		$jobClass = $this->jobClassOf(job: $job);

		if ($jobClass === '') {
			return [
				$this->l10n->t('jobClass is not set, so there is no action for a flow step to stand in for.'),
			];
		}

		$unsupported = $this->unsupportedActionRefusals(jobClass: $jobClass);
		if ($unsupported !== []) {
			return $unsupported;
		}

		return array_merge(
			$this->targetRefusals(job: $job, jobClass: $jobClass),
			$this->argumentRefusals(job: $job, jobClass: $jobClass)
		);

	}//end actionRefusals()

	/**
	 * The refusal for an action no flow node stands in for: a ping, an event,
	 * or any class without decomposed arguments.
	 *
	 * @param string $jobClass The normalised job action class.
	 *
	 * @return array<int, string> The refusal reasons; empty for a supported action.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function unsupportedActionRefusals(string $jobClass): array {
		$nodeless = $this->nodelessActionRefusals(jobClass: $jobClass);
		if ($nodeless !== []) {
			return $nodeless;
		}

		if (isset(self::CONSUMED_ARGUMENTS[$jobClass]) === false) {
			return [
				$this->l10n->t(
					'jobClass "%1$s": no flow node stands in for this action. Only "%2$s" and "%3$s" have '
					. 'decomposed equivalents.',
					[$jobClass, self::ACTION_SYNCHRONIZATION, self::ACTION_FLOW]
				),
			];
		}

		return [];
	}//end unsupportedActionRefusals()

	/**
	 * The refusal for a ping or an event action, which no flow step reproduces.
	 *
	 * @param string $jobClass The normalised job action class.
	 *
	 * @return array<int, string> The refusal reasons; empty for any other action.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function nodelessActionRefusals(string $jobClass): array {
		if ($jobClass === self::ACTION_PING) {
			return [
				$this->l10n->t(
					'jobClass "%1$s": a ping calls the Source\'s own location with no path, and '
					. '"openconnector.source-call" refuses an empty "endpoint" — it only calls a path '
					. 'RELATIVE to the source, so there is no step that reproduces a bare ping.',
					[$jobClass]
				),
			];
		}

		if ($jobClass === self::ACTION_EVENT) {
			return [
				$this->l10n->t(
					'jobClass "%1$s": no flow node emits a CloudEvent onto the event bus, so a generated '
					. 'flow would run green and deliver nothing.',
					[$jobClass]
				),
			];
		}

		return [];
	}//end nodelessActionRefusals()

	/**
	 * Refusals about the thing the action is pointed at.
	 *
	 * @param array $job The job's serialised record.
	 * @param string $jobClass The normalised job action class.
	 *
	 * @return array<int, string> The refusal reasons.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function targetRefusals(array $job, string $jobClass): array {
		$arguments = $this->argumentsOf(job: $job);

		if ($jobClass === self::ACTION_SYNCHRONIZATION
			&& trim((string)($arguments['synchronizationId'] ?? '')) === ''
		) {
			return [
				$this->l10n->t(
					'arguments.synchronizationId is not set: "openconnector.synchronization-run" must name a '
					. 'configured synchronization, and this step never creates one.'
				),
			];
		}

		if ($jobClass === self::ACTION_FLOW && trim((string)($arguments['flowId'] ?? '')) === '') {
			return [
				$this->l10n->t(
					'arguments.flowId is not set: "openregister.sub-flow" needs a flow to run.'
				),
			];
		}

		return [];
	}//end targetRefusals()

	/**
	 * Refusals about arguments no generated step would read.
	 *
	 * @param array $job The job's serialised record.
	 * @param string $jobClass The normalised job action class.
	 *
	 * @return array<int, string> The refusal reasons.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function argumentRefusals(array $job, string $jobClass): array {
		$unread = array_diff(
			array_keys($this->argumentsOf(job: $job)),
			self::CONSUMED_ARGUMENTS[$jobClass]
		);
		if ($unread === []) {
			return [];
		}

		return [
			$this->l10n->t(
				'arguments %1$s: nothing in the generated flow reads them, and an argument the action used '
				. 'but the step ignores is exactly a flow that does less while reporting success.',
				[implode(', ', array_map('strval', $unread))]
			),
		];

	}//end argumentRefusals()

	/**
	 * Build the flow's nodes, in pipeline order.
	 *
	 * @param array $job The job's serialised record.
	 * @param string $cron The cron expression derived from the job's interval.
	 *
	 * @return array<int, array<string, mixed>> The nodes.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function nodesFor(array $job, string $cron): array {
		return [
			[
				'id' => 'trigger',
				'type' => 'openregister.trigger-schedule',
				// `runAs` is required by openregister and is never derived from
				// the job — see actingIdentityRefusals(), which has already
				// refused generation if it is unset or names nobody, so by here
				// it resolves to an existing account.
				'config' => [
					'cron' => $cron,
					'runAs' => $this->runAsUid(),
				],
			],
			$this->actionNodeFor(job: $job),
			['id' => 'end', 'type' => 'openregister.end', 'config' => []],
		];

	}//end nodesFor()

	/**
	 * The one step that stands in for the job's action.
	 *
	 * @param array $job The job's serialised record.
	 *
	 * @return array<string, mixed> The node.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function actionNodeFor(array $job): array {
		$arguments = $this->argumentsOf(job: $job);

		if ($this->jobClassOf(job: $job) === self::ACTION_FLOW) {
			return [
				'id' => 'run',
				'type' => 'openregister.sub-flow',
				'config' => [
					'flowId' => trim((string)$arguments['flowId']),
					// The job action waits for the run and reports its status,
					// so the step has to wait too — "start it and carry on"
					// would turn a failure into a success.
					'wait' => true,
					// One child run for the whole (single) item, matching a job
					// tick that runs the flow once rather than once per object.
					'fanOut' => false,
				],
			];
		}

		$config = [
			'synchronization' => trim((string)$arguments['synchronizationId']),
			'output' => self::KEY_SYNC_RESULT,
		];

		if (array_key_exists('force', $arguments) === true) {
			$config['force'] = filter_var($arguments['force'], FILTER_VALIDATE_BOOLEAN);
		}

		return [
			'id' => 'run',
			'type' => FlowNodeIds::SYNCHRONIZATION_RUN,
			'config' => $config,
		];

	}//end actionNodeFor()

	/**
	 * Chain the nodes together, one edge per consecutive pair.
	 *
	 * @param array $nodes The flow's nodes, in pipeline order.
	 *
	 * @return array<int, array<string, string>> The edges.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function edgesFor(array $nodes): array {
		return PipelineEdges::chain(nodes: $nodes);
	}//end edgesFor()

	/**
	 * The description that lets a human trace the flow back to its job.
	 *
	 * @param array $job The job's serialised record.
	 * @param string $reference The job's uuid, slug or reference.
	 * @param string $cron The cron expression derived from the job's interval.
	 *
	 * @return string The description.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function describe(array $job, string $reference, string $cron): string {
		if ($this->calendar()->isCalendar(jobData: $job) === true) {
			return $this->l10n->t(
				'Generated from job "%1$s" (%2$s) by the flow-native-synchronization migration. It is disabled '
				. 'until a human has reviewed it, and the job it was generated from is untouched — enable one or '
				. 'the other, never both. The job\'s calendar became the cron "%3$s".',
				[$this->subject->labelOf(entity: $job), $reference, $cron]
			);
		}

		return $this->l10n->t(
			'Generated from job "%1$s" (%2$s) by the flow-native-synchronization migration. It is disabled '
			. 'until a human has reviewed it, and the job it was generated from is untouched — enable one or '
			. 'the other, never both. The job\'s %3$s-second interval became the cron "%4$s": the job '
			. 'measured its next run from the END of the previous one, this cron measures from the clock, so '
			. 'a long run no longer pushes the next one back. "allowParallelRuns" and "timeSensitive" are not '
			. 'carried across because nothing reads them: JobTask is already singleton and already polls '
			. 'every 300 seconds, which is also the flow schedule worker\'s tick.',
			[$this->subject->labelOf(entity: $job), $reference, (string)$this->intervalOf(job: $job), $cron]
		);

	}//end describe()

	/**
	 * The job's interval in whole seconds.
	 *
	 * @param array $job The job's serialised record.
	 *
	 * @return integer The interval; 0 or less when there is none.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function intervalOf(array $job): int {
		return $this->cadence->secondsOf(interval: ($job['interval'] ?? null));
	}//end intervalOf()

	/**
	 * Whether the job disables itself after one successful run.
	 *
	 * BOTH spellings are read on purpose. The `job` schema declares the property
	 * as `singleRun`, while `JobService::executeJob()` reads `isSingleRun` — so
	 * on today's data the flag never actually fires. A generator that trusted
	 * one spelling would migrate a one-shot job into a flow that runs forever,
	 * which is the failure this whole class exists to prevent.
	 *
	 * @param array $job The job's serialised record.
	 *
	 * @return boolean Whether this is a one-shot job.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function isSingleRun(array $job): bool {
		foreach (['singleRun', 'isSingleRun'] as $key) {
			if (filter_var(($job[$key] ?? false), FILTER_VALIDATE_BOOLEAN) === true) {
				return true;
			}
		}

		return false;
	}//end isSingleRun()

	/**
	 * The job's action class, normalised to a leading-backslash-free name.
	 *
	 * An old name of a moved action is read as its current name: a job can
	 * hold one until the repair step has rewritten it, or after OpenRegister
	 * writes one back.
	 *
	 * @param array $job The job's serialised record.
	 *
	 * @return string The class name; empty when there is none.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function jobClassOf(array $job): string {
		$jobClass = ltrim(trim((string)($job['jobClass'] ?? '')), '\\');

		return (MovedJobClasses::NEW_NAMES[$jobClass] ?? $jobClass);
	}//end jobClassOf()

	/**
	 * The job's arguments, always as an array.
	 *
	 * @param array $job The job's serialised record.
	 *
	 * @return array<string, mixed> The arguments.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function argumentsOf(array $job): array {
		$arguments = ($job['arguments'] ?? []);
		if (is_array($arguments) === false) {
			return [];
		}

		return $arguments;
	}//end argumentsOf()
}//end class

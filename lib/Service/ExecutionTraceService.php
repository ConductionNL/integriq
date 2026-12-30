<?php

/**
 * Integriq ExecutionTraceService.
 *
 * Assembles/persists the per-execution `execution_trace` OpenRegister
 * object (register.d fragment `execution-trace-observability.json`) and
 * orchestrates dry-run/forced replay of a traced entry point. Depends on
 * `ContainerInterface` (not a direct constructor dependency on
 * `EndpointService`/`SynchronizationService`/`JobService`/`EventService`)
 * so those four services can constructor-inject THIS service directly
 * without a circular DI graph — see design.md Decision 1/4.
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
 * @spec openspec/specs/execution-trace/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use DateTime;
use OCA\Integriq\BackgroundJob\ExecutionTracePersistJob;
use OCA\Integriq\Exception\ReplayRefusedException;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Service\Otel\TraceExportQueue;
use OCA\Integriq\Service\Helper\ExecutionTraceContext;
use OCA\Integriq\Service\Helper\TraceEnding;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\BackgroundJob\IJobList;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Trace assembly, persistence, retrieval, and replay orchestration.
 *
 * Coupling is 13, one over the threshold: replay() names the four services
 * it re-runs (resolved lazily from the container), and persist() hands the
 * trace to the OpenTelemetry export queue. Splitting replay out is the
 * remedy when this class next grows.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 *
 * @spec openspec/specs/execution-trace/spec.md
 */
class ExecutionTraceService implements ExecutionTraceServiceInterface {

	/**
	 * OpenRegister register slug holding execution traces.
	 *
	 * @var string
	 */
	// Frozen on the old id: this is the OpenRegister REGISTER SLUG, not the app id.
	// OpenRegister matches registers by slug; renaming it orphans every stored object.
	public const REGISTER = 'integriq';

	/**
	 * OR schema slug for an execution_trace record.
	 *
	 * @var string
	 */
	public const SCHEMA = 'execution_trace';

	/**
	 * Constructor.
	 *
	 * @param ORObjectService $orObjectService OR object service for execution_trace persistence.
	 * @param ContainerInterface $containerInterface PSR container, used to lazily resolve
	 *                                               `EndpointService`/`SynchronizationService`/`JobService`/
	 *                                               `EventService` only inside {@see replay()} — never at
	 *                                               construction time, to avoid a circular service graph
	 *                                               (those four services constructor-inject THIS service).
	 * @param LoggerInterface $logger Logger for non-fatal diagnostics.
	 * @param TraceExportQueue|null $exportQueue Queues a finished, sampled trace for OpenTelemetry export
	 *                                           (REQ-OTEL-002); absent, nothing is exported.
	 * @param IJobList|null $jobList Queues a finished trace's save for {@see persistLater()}; absent,
	 *                               every trace is written in the request.
	 */
	public function __construct(
		private readonly ORObjectService $orObjectService,
		private readonly ContainerInterface $containerInterface,
		private readonly LoggerInterface $logger,
		private readonly ?TraceExportQueue $exportQueue = null,
		private readonly ?IJobList $jobList = null,
	) {
	}//end __construct()

	/**
	 * Persist the assembled `ExecutionTraceContext` as one `execution_trace`
	 * object, using the minted `traceId` as the object's own uuid — a single
	 * create for every entry point EXCEPT the approval-suspend/resume
	 * continuation, where the SAME object (matched by `traceId`) is updated
	 * (REQ-004). `saveObject()`'s uuid-upsert semantics make create-vs-update
	 * automatic: passing the same `traceId` twice always resolves to one row.
	 *
	 * @param ExecutionTraceContext $trace The assembled context to persist.
	 * @param string $status running|success|failed|short_circuited.
	 * @param array|null $error Terminal error {message, ruleType, ruleName}, when applicable.
	 * @param boolean $resume Documents that this call is the approval-resume continuation
	 *                        (design.md Decision 2) — informational only; the
	 *                        upsert-by-uuid behaviour is identical either way.
	 *
	 * @return ObjectEntity The persisted execution_trace object.
	 *
	 * @spec openspec/specs/execution-trace/spec.md#requirement-trace-persistence-as-one-execution_trace-object-per-execution-req-004
	 */
	public function persist(ExecutionTraceContext $trace, string $status, ?array $error = null, bool $resume = false): ObjectEntity {
		if ($resume === true) {
			$this->logger->debug(
				'ExecutionTraceService: persisting approval-resume continuation.',
				['traceId' => $trace->getTraceId()]
			);
		}

		$saved = $this->save(payload: $this->payloadOf(trace: $trace, ending: new TraceEnding(status: $status, error: $error)));

		$this->exportQueue?->queue(trace: $trace, status: $status);

		return $saved;

	}//end persist()

	/**
	 * Queue a finished trace to be written by a background job instead of in
	 * the request that produced it, so the caller does not wait for the
	 * OpenRegister create (about 330 ms of a gateway call, integriq#5842).
	 *
	 * The payload is built now, so the stored trace is the same as the one
	 * {@see persist()} would write. The trace is still written in the request
	 * when it ends an approval resume, when it is still running (a suspended
	 * approval, whose resume must not be overwritten by a later job), when no
	 * job list is available, or when its JSON does not fit in a job argument.
	 *
	 * @param ExecutionTraceContext $trace  The assembled context to persist.
	 * @param TraceEnding           $ending How the execution ended.
	 *
	 * @return boolean True when the save was queued, false when it was written in the request.
	 *
	 * @spec openspec/changes/gateway-trace-save-after-response/specs/execution-trace/spec.md#requirement-trace-persistence-as-one-execution_trace-object-per-execution-req-004
	 */
	public function persistLater(ExecutionTraceContext $trace, TraceEnding $ending): bool {
		$payload = $this->payloadOf(trace: $trace, ending: $ending);
		if ($this->mustWriteNow(ending: $ending, payload: $payload) === true) {
			$this->persist(trace: $trace, status: $ending->status, error: $ending->error, resume: $ending->resume);
			return false;
		}

		$this->jobList?->add(ExecutionTracePersistJob::class, ['payload' => $payload]);
		return true;

	}//end persistLater()

	/**
	 * Whether a trace has to be written in the request rather than queued.
	 *
	 * @param TraceEnding          $ending  How the execution ended.
	 * @param array<string, mixed> $payload The payload that would be queued.
	 *
	 * @return boolean True when it is written now.
	 */
	private function mustWriteNow(TraceEnding $ending, array $payload): bool {
		return $this->jobList === null
			|| $ending->resume === true
			|| $ending->status === 'running'
			|| ExecutionTracePersistJob::fits(payload: $payload) === false;

	}//end mustWriteNow()

	/**
	 * Write a trace payload that {@see persistLater()} queued, then queue its
	 * OpenTelemetry export: the export job reads the stored trace, so it is
	 * queued only once the trace exists.
	 *
	 * @param array<string, mixed> $payload The payload persistLater() built.
	 *
	 * @return ObjectEntity The persisted execution_trace object.
	 *
	 * @spec openspec/changes/gateway-trace-save-after-response/specs/execution-trace/spec.md#requirement-trace-persistence-as-one-execution_trace-object-per-execution-req-004
	 */
	public function persistQueued(array $payload): ObjectEntity {
		$saved = $this->save(payload: $payload);

		$trace = new ExecutionTraceContext(
			entryPoint: (string)($payload['entryPoint'] ?? ''),
			entryPointId: $payload['entryPointId'] ?? null,
			traceId: (string)$payload['traceId'],
			replayOf: $payload['replayOf'] ?? null,
			isReplay: ($payload['isReplay'] ?? false) === true,
			dryRun: ($payload['dryRun'] ?? false) === true,
			triggeredBy: $payload['triggeredBy'] ?? null
		);
		$this->exportQueue?->queue(trace: $trace, status: (string)($payload['status'] ?? ''));

		return $saved;

	}//end persistQueued()

	/**
	 * Build the stored form of a trace.
	 *
	 * @param ExecutionTraceContext $trace  The assembled context.
	 * @param TraceEnding           $ending How the execution ended.
	 *
	 * @return array<string, mixed> The execution_trace object payload.
	 */
	private function payloadOf(ExecutionTraceContext $trace, TraceEnding $ending): array {
		$payload = [
			'traceId' => $trace->getTraceId(),
			'entryPoint' => $trace->getEntryPoint(),
			'entryPointId' => $trace->getEntryPointId(),
			'status' => $ending->status,
			'steps' => $trace->getSteps(),
			'error' => $ending->error,
			'replayOf' => $trace->getReplayOf(),
			'isReplay' => $trace->isReplay(),
			'dryRun' => $trace->isDryRun(),
			'triggeredBy' => $trace->getTriggeredBy(),
		];

		return array_merge($payload, $this->timingsOf(trace: $trace), $this->spanIdsOf(trace: $trace));

	}//end payloadOf()

	/**
	 * The start, end and duration of a trace, ending now.
	 *
	 * @param ExecutionTraceContext $trace The assembled context.
	 *
	 * @return array<string, mixed> The timing fields of the payload.
	 */
	private function timingsOf(ExecutionTraceContext $trace): array {
		$now = new DateTime();
		$startedAtTs = strtotime($trace->getStartedAt());
		if ($startedAtTs === false) {
			$startedAtTs = $now->getTimestamp();
		}

		return [
			'startedAt' => $trace->getStartedAt(),
			'finishedAt' => $now->format(DateTime::ATOM),
			'durationMs' => max(0, ($now->getTimestamp() - $startedAtTs)) * 1000,
			'startedAtUs' => $trace->getStartedAtUs(),
			'finishedAtUs' => (int)round(microtime(true) * 1000000),
		];

	}//end timingsOf()

	/**
	 * The caller's span ids, each only when the caller sent one: the schema
	 * types them as hex strings, not null (REQ-OTEL-004).
	 *
	 * @param ExecutionTraceContext $trace The assembled context.
	 *
	 * @return array<string, string> parentSpanId and otelTraceId, when known.
	 */
	private function spanIdsOf(ExecutionTraceContext $trace): array {
		$ids = [];
		if ($trace->getParentSpanId() !== null) {
			$ids['parentSpanId'] = $trace->getParentSpanId();
		}

		if ($trace->getInboundOtelTraceId() !== null) {
			$ids['otelTraceId'] = $trace->getInboundOtelTraceId();
		}

		return $ids;

	}//end spanIdsOf()

	/**
	 * Save a trace payload as the execution_trace object whose uuid is its traceId.
	 *
	 * @param array<string, mixed> $payload The execution_trace object payload.
	 *
	 * @return ObjectEntity The persisted execution_trace object.
	 */
	private function save(array $payload): ObjectEntity {
		return $this->orObjectService->saveObject(
			object: $payload,
			options: RegisterSave::options(register: self::REGISTER, schema: self::SCHEMA, uuid: (string)$payload['traceId']),
			_rbac: false,
			_multitenancy: false
		);

	}//end save()


	/**
	 * Read a persisted trace for the export job, as plain data.
	 *
	 * The job runs from cron without a session and the id is one this
	 * service queued itself, never caller input, so OpenRegister's access
	 * layer is bypassed the same way {@see persist()} writes.
	 *
	 * @param string $traceId The trace uuid.
	 *
	 * @return array|null The trace data, or null when it no longer exists.
	 *
	 * @spec openspec/changes/archive/2026-11-17-observability-opentelemetry-export/specs/execution-trace/spec.md#requirement-export-never-delays-the-traced-work-req-otel-002
	 */
	public function findForExport(string $traceId): ?array {
		try {
			$trace = $this->orObjectService->find(
				id: $traceId,
				options: new ObjectFindOptions(register: self::REGISTER, schema: self::SCHEMA),
				_rbac: false,
				_multitenancy: false
			);
		} catch (DoesNotExistException $exception) {
			return null;
		}

		return $trace->getObject();

	}//end findForExport()

	/**
	 * Find one execution_trace by id.
	 *
	 * @param string $traceId The trace uuid.
	 *
	 * @return ObjectEntity|null The trace, or null when not found.
	 *
	 * @spec exclude Not a CRUD pass-through with no callers (ADR-022). It pins
	 *       the register/schema pair and converts a MISS from a throw into
	 *       null. Both callers (ExecutionTracesController::show and replay()
	 *       below) depend on exactly that shape; deleting it duplicates the
	 *       arguments and a try/catch at each of them.
	 *
	 * ⚠️ This method used to pass `_rbac: false, _multitenancy: false`, on the
	 * reason *"a trace is infrastructure telemetry, not a tenant-owned
	 * object"*. That reason justifies the WRITE in persist(), which runs from
	 * background jobs with no session. It does not justify the READ: both
	 * callers are `#[NoAdminRequired]` HTTP endpoints taking a caller-supplied
	 * id, so switching OR's own layer off in source made this the only place
	 * an access decision could ever be made — and none was. The decision now
	 * lives in the controllers' `ActionAuthService::requireAction()` calls, and
	 * OR's layer is left at its defaults so it can become a second one.
	 *
	 * @spec openspec/specs/execution-trace/spec.md#requirement-traces-ui--typed-list-and-detail-timeline-req-007
	 *
	 * @throws \Throwable Anything that is not a miss — an OpenRegister outage,
	 *                    an unresolvable schema — reaches the caller. Only
	 *                    DoesNotExistException becomes null.
	 */
	public function find(string $traceId): ?ObjectEntity {
		try {
			return $this->orObjectService->find(
				id: $traceId,
				options: new ObjectFindOptions(register: self::REGISTER, schema: self::SCHEMA)
			);
		} catch (DoesNotExistException $exception) {
			// A miss is null. Everything else — an OpenRegister outage, a
			// schema that will not resolve — propagates: this used to catch
			// \Throwable, so a broken backend was indistinguishable from a
			// trace that does not exist, and the UI showed a confident 404.
			return null;
		}

	}//end find()

	/**
	 * List execution_trace objects with optional filters and pagination,
	 * matching the `LogsController::index` pattern (`logs-and-statistics`
	 * REQ-001).
	 *
	 * @param array $filters Additional OR filters (e.g. `entryPoint`, `status`).
	 * @param integer|null $limit Maximum number of results (default 20).
	 * @param integer|null $offset Starting offset (default 0).
	 *
	 * @return array{results: array, total: integer}
	 *
	 * @spec openspec/specs/execution-trace/spec.md#requirement-traces-ui--typed-list-and-detail-timeline-req-007
	 */
	public function list(array $filters = [], ?int $limit = 20, ?int $offset = 0): array {
		$orFilters = array_merge(['register' => self::REGISTER, 'schema' => self::SCHEMA], $filters);
		$matches = $this->orObjectService->findAll(config: ['filters' => $orFilters, 'limit' => $limit, 'offset' => $offset]);
		$results = ($matches['results'] ?? $matches);
		$total = ($matches['total'] ?? count($results));

		return ['results' => $results, 'total' => $total];
	}//end list()

	/**
	 * Replay a traced execution: dry-run by default (REQ-005), an explicit
	 * `force: true` performs the real write via the original entry point's
	 * own dispatch mechanism (REQ-006). Every call creates a NEW
	 * `execution_trace` linked via `replayOf` — the original trace is never
	 * mutated.
	 *
	 * @param string $traceId The original trace's id.
	 * @param string $actorUid The acting operator's user id (event-kind replay audit).
	 * @param boolean $force False (default) = dry-run preview; true = real write.
	 *
	 * @return ObjectEntity The new, linked execution_trace.
	 *
	 * @throws DoesNotExistException When no such trace exists (controller maps to 404).
	 * @throws ReplayRefusedException When a job trace is replayed without `force` (controller maps to 409).
	 *
	 * @spec openspec/specs/execution-trace/spec.md#requirement-dry-run-replay-performs-no-writes-req-005
	 * @spec openspec/specs/execution-trace/spec.md#requirement-forced-replay-reuses-the-original-entry-points-real-dispatch-path-req-006
	 */
	public function replay(string $traceId, string $actorUid, bool $force = false): ObjectEntity {
		$original = $this->find(traceId: $traceId);
		if ($original === null) {
			throw new DoesNotExistException('No such execution_trace: ' . $traceId);
		}

		$request = new TraceReplayRequest(original: $original->getObject());
		$request->force = $force;
		$request->actorUid = $actorUid;

		$this->refuseUnsafeDryRun(request: $request);

		$newTrace = $this->replayTrace(request: $request, traceId: $traceId);

		return $this->persist(trace: $newTrace, status: $this->replayStatus(request: $request, trace: $newTrace));
	}//end replay()

	/**
	 * Refuse a dry-run replay of an entry point that has no side-effect-free mode.
	 *
	 * @param TraceReplayRequest $request The replay.
	 *
	 * @return void
	 *
	 * @throws ReplayRefusedException When a job trace is replayed without `force`.
	 *
	 * @spec openspec/specs/execution-trace/spec.md#requirement-dry-run-replay-performs-no-writes-req-005
	 */
	private function refuseUnsafeDryRun(TraceReplayRequest $request): void {
		if ($request->entryPoint === 'job' && $request->force === false) {
			throw new ReplayRefusedException(
				message: 'A job trace can only be replayed with force: true; a job has no dry run.'
			);
		}
	}//end refuseUnsafeDryRun()

	/**
	 * The new trace a replay records into, linked to the original by `replayOf`.
	 *
	 * @param TraceReplayRequest $request The replay.
	 * @param string $traceId The original trace's id.
	 *
	 * @return ExecutionTraceContext The new trace context; a dry run unless forced.
	 */
	private function replayTrace(TraceReplayRequest $request, string $traceId): ExecutionTraceContext {
		$newTraceEntryPoint = 'endpoint';
		if ($request->entryPoint !== '') {
			$newTraceEntryPoint = $request->entryPoint;
		}

		return new ExecutionTraceContext(
			entryPoint: $newTraceEntryPoint,
			entryPointId: $request->entryPointId,
			replayOf: $traceId,
			isReplay: true,
			dryRun: ($request->force === false),
			triggeredBy: 'manual'
		);
	}//end replayTrace()

	/**
	 * Replay through the original entry point's own dispatch and tell how it went.
	 *
	 * @param TraceReplayRequest $request The replay.
	 * @param ExecutionTraceContext $trace The new trace context.
	 *
	 * @return string success|failed; failed for an entry point this service cannot replay.
	 */
	private function replayStatus(TraceReplayRequest $request, ExecutionTraceContext $trace): string {
		return match ($request->entryPoint) {
			'sync' => $this->replaySync(request: $request, trace: $trace),
			'job' => $this->replayJob(entryPointId: $request->entryPointId, trace: $trace, force: $request->force),
			'event' => $this->replayEvent(entryPointId: $request->entryPointId, actorUid: $request->actorUid, trace: $trace, force: $request->force),
			'endpoint' => $this->replayEndpoint(request: $request, trace: $trace),
			default => 'failed',
		};
	}//end replayStatus()

	/**
	 * Extract the redacted `input` snapshot of the first step of a given
	 * `type` from a persisted trace's `steps` array — the "business input"
	 * a replay re-dispatches with credentials always re-resolved live,
	 * never from this (redacted) snapshot (REQ-006).
	 *
	 * @param array $steps The persisted trace's ordered steps.
	 * @param string $type rule|mapping|synchronization|call.
	 *
	 * @return array The step's redacted input, or an empty array when no step of that type exists.
	 */
	private function extractStepInput(array $steps, string $type): array {
		foreach ($steps as $step) {
			if (($step['type'] ?? null) === $type) {
				$input = ($step['input'] ?? []);
				if (is_array($input) === true) {
					return $input;
				}

				return [];
			}
		}

		return [];
	}//end extractStepInput()

	/**
	 * Dispatch a `sync`-entryPoint replay via `SynchronizationService::replaySynchronizationItem()`
	 * (REQ-005/REQ-006).
	 *
	 * @param TraceReplayRequest $request The replay: the synchronization's uuid, the steps (payload source) and force.
	 * @param ExecutionTraceContext $trace The new trace context.
	 *
	 * @return string success|failed.
	 */
	private function replaySync(TraceReplayRequest $request, ExecutionTraceContext $trace): string {
		if ($request->entryPointId === null) {
			return 'failed';
		}

		try {
			$this->replaySynchronizationItem(request: $request, trace: $trace);

			return 'success';
		} catch (\Throwable $exception) {
			return $this->replayFailed(request: $request, exception: $exception);
		}

	}//end replaySync()

	/**
	 * Replay the synchronization item of the original trace; a dry run is a test run (`isTest: true`).
	 *
	 * @param TraceReplayRequest $request The replay.
	 * @param ExecutionTraceContext $trace The new trace context.
	 *
	 * @return void
	 */
	private function replaySynchronizationItem(TraceReplayRequest $request, ExecutionTraceContext $trace): void {
		$synchronizationService = $this->containerInterface->get(SynchronizationService::class);
		$synchronization = $synchronizationService->getSynchronization(id: $request->entryPointId)->jsonSerialize();
		$payload = $this->extractStepInput(steps: $request->steps, type: 'synchronization');

		$synchronizationService->replaySynchronizationItem(
			synchronization: $synchronization,
			payload: $payload,
			isTest: ($request->force === false),
			trace: $trace
		);
	}//end replaySynchronizationItem()

	/**
	 * Log a replay the engine refused or broke on.
	 *
	 * @param TraceReplayRequest $request The replay.
	 * @param \Throwable $exception What the engine threw.
	 *
	 * @return string failed.
	 */
	private function replayFailed(TraceReplayRequest $request, \Throwable $exception): string {
		$this->logger->warning(
			sprintf('ExecutionTraceService: %s-entryPoint replay failed.', $request->entryPoint),
			['entryPointId' => $request->entryPointId, 'exception' => $exception->getMessage()]
		);
		return 'failed';
	}//end replayFailed()

	/**
	 * Dispatch a `job`-entryPoint replay via `JobService::executeJob()`
	 * (REQ-005/REQ-006).
	 *
	 * NOTE (deviation, disclosed): `JobService::executeJob()`'s `$forceRun`
	 * flag only bypasses the enabled/schedule gate — it is NOT a no-write
	 * dry-run mechanism (confirmed against HEAD: `JobsController::test()`
	 * already always passes `forceRun: true` for its own "test" endpoint,
	 * i.e. a real run). Unlike the `sync`/`endpoint` branches, a job-entryPoint
	 * replay therefore always performs a real run regardless of `$force` —
	 * there is no existing job-level no-write guarantee to reuse. Flagged as
	 * a follow-up rather than inventing a new dry-run mechanism out of scope
	 * for this change.
	 *
	 * @param string|null $entryPointId The job's uuid.
	 * @param ExecutionTraceContext $trace The new trace context.
	 * @param boolean $force Accepted for interface parity with the other branches; does not
	 *                       change dispatch behaviour (see NOTE above).
	 *
	 * @return string success|failed.
	 */
	private function replayJob(?string $entryPointId, ExecutionTraceContext $trace, bool $force): string {
		if ($entryPointId === null) {
			return 'failed';
		}

		unset($force);

		// A dry-run replay of a job never gets here: replay() refuses it before a trace is opened.
		try {
			$job = $this->orObjectService->find(
				id: $entryPointId,
				options: new ObjectFindOptions(register: 'integriq', schema: 'job'),
				_rbac: false,
				_multitenancy: false
			);
			$jobService = $this->containerInterface->get(JobService::class);
			$jobService->executeJob(job: $job, forceRun: true, trace: $trace);

			return 'success';
		} catch (\Throwable $exception) {
			$this->logger->warning(
				'ExecutionTraceService: job-entryPoint replay failed.',
				['entryPointId' => $entryPointId, 'exception' => $exception->getMessage()]
			);
			return 'failed';
		}

	}//end replayJob()

	/**
	 * Dispatch an `event`-entryPoint replay: forced delegates to the
	 * existing, unchanged `EventService::replayMessage()` dead-letter-replay
	 * path (REQ-006, `dead-letter-replay` REQ-DLR-003); dry-run resolves the
	 * would-be outbound request via `EventService::previewWebhookDelivery()`
	 * WITHOUT dispatching (REQ-005).
	 *
	 * @param string|null $entryPointId The event_message's uuid.
	 * @param string $actorUid The acting operator's user id.
	 * @param ExecutionTraceContext $trace The new trace context.
	 * @param boolean $force False = dry-run preview; true = real delivery.
	 *
	 * @return string success|failed.
	 */
	private function replayEvent(?string $entryPointId, string $actorUid, ExecutionTraceContext $trace, bool $force): string {
		if ($entryPointId === null) {
			return 'failed';
		}

		try {
			$eventService = $this->containerInterface->get(EventService::class);

			if ($force === true) {
				$eventService->replayMessage(id: $entryPointId, actorUid: $actorUid);
				return 'success';
			}

			$message = $this->orObjectService->find(
				id: $entryPointId,
				options: new ObjectFindOptions(register: 'integriq', schema: 'event_message'),
				_rbac: false,
				_multitenancy: false
			);
			$preview = $eventService->previewWebhookDelivery(message: $message);
			$trace->addStep(type: 'call', name: 'webhook preview', status: 'skipped_dry_run', detail: ['timing' => null, 'output' => $preview]);

			return 'success';
		} catch (\Throwable $exception) {
			$this->logger->warning(
				'ExecutionTraceService: event-entryPoint replay failed.',
				['entryPointId' => $entryPointId, 'exception' => $exception->getMessage()]
			);
			return 'failed';
		}//end try

	}//end replayEvent()

	/**
	 * Dispatch an `endpoint`-entryPoint replay via `EndpointService::replay()`
	 * (REQ-005/REQ-006, `rule-pipeline` REQ-RULE-011).
	 *
	 * @param TraceReplayRequest $request The replay: the endpoint's uuid, the steps (request snapshot source) and force.
	 * @param ExecutionTraceContext $trace The new trace context.
	 *
	 * @return string success|failed.
	 */
	private function replayEndpoint(TraceReplayRequest $request, ExecutionTraceContext $trace): string {
		if ($request->entryPointId === null) {
			return 'failed';
		}

		try {
			return $this->endpointReplayStatus(request: $request, trace: $trace);
		} catch (\Throwable $exception) {
			return $this->replayFailed(request: $request, exception: $exception);
		}

	}//end replayEndpoint()

	/**
	 * Replay the endpoint with the original rule request; a dry run is `dryRun: true`.
	 *
	 * @param TraceReplayRequest $request The replay.
	 * @param ExecutionTraceContext $trace The new trace context.
	 *
	 * @return string success for a 2xx answer, failed otherwise or when the endpoint is gone.
	 */
	private function endpointReplayStatus(TraceReplayRequest $request, ExecutionTraceContext $trace): string {
		$endpointService = $this->containerInterface->get(EndpointService::class);
		$endpoint = $endpointService->getEndpointById($request->entryPointId);
		if ($endpoint === null) {
			return 'failed';
		}

		$response = $endpointService->replay(
			endpoint: $endpoint,
			requestSnapshot: $this->extractStepInput(steps: $request->steps, type: 'rule'),
			trace: $trace,
			dryRun: ($request->force === false)
		);

		return $this->endpointOutcome(statusCode: $response->getStatus());
	}//end endpointReplayStatus()

	/**
	 * The replay status of an endpoint's answer.
	 *
	 * @param int $statusCode The HTTP status the replayed endpoint answered.
	 *
	 * @return string success for 2xx, failed otherwise.
	 */
	private function endpointOutcome(int $statusCode): string {
		// 200-299 covers the approval-suspend 202 case too (design.md
		// Decision 4 / approval-workflow REQ-001's HTTP 202 pending_approval
		// response), so no separate 202 check is needed.
		if ($statusCode >= 200 && $statusCode < 300) {
			return 'success';
		}

		return 'failed';
	}//end endpointOutcome()
}//end class

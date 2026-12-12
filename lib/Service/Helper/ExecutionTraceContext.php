<?php

/**
 * Integriq ExecutionTraceContext.
 *
 * Lightweight, in-process value object minted once per execution entry point
 * (endpoint call, job run, event delivery, manual synchronization run) and
 * threaded alongside the existing FlowToken (never merged into it — see
 * design.md Decision 1). Buffers one ordered Step per pipeline stage; never
 * performs name-based redaction itself (design.md Decision 3: callers redact
 * via SensitiveFieldRegistry::redactArray() before calling addStep()), with one
 * exception the caller cannot do: a value a value source declared secret is
 * withheld by VALUE (withholdValue(), expression-value-sources REQ-EVS-004),
 * because it can sit under any key, and never
 * persists itself (ExecutionTraceService::persist() owns the OpenRegister
 * write, REQ-004).
 *
 * @category Service
 * @package  OCA\Integriq\Service\Helper
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Service\Helper;

use DateTime;
use Symfony\Component\Uid\Uuid;

/**
 * Carries a traceId and an in-memory ordered Step[] buffer across one
 * logical Integriq execution.
 *
 * @spec openspec/specs/execution-trace/spec.md#requirement-execution-id-minted-at-every-entry-point-and-propagated-through-the-pipeline-req-001
 */
class ExecutionTraceContext implements ExecutionTraceContextInterface {

	/**
	 * UUIDv4 minted once for this execution, shared by every step and the
	 * persisted execution_trace object's own id.
	 *
	 * @var string
	 */
	private string $traceId;

	/**
	 * Which of the four entry points minted this context: endpoint|job|event|sync.
	 *
	 * @var string
	 */
	private string $entryPoint;

	/**
	 * Uuid of the endpoint/job/subscription/synchronization that started the execution.
	 *
	 * @var string|null
	 */
	private ?string $entryPointId;

	/**
	 * Timestamp this context was minted (ISO 8601).
	 *
	 * @var string
	 */
	private string $startedAt;

	/**
	 * Microseconds since the epoch this context was minted, so exported
	 * spans order and nest below the second (REQ-OTEL-001).
	 *
	 * @var int
	 */
	private int $startedAtUs;

	/**
	 * The caller's span id from an inbound W3C traceparent, when one was
	 * accepted (REQ-OTEL-004).
	 *
	 * @var string|null
	 */
	private ?string $parentSpanId = null;

	/**
	 * The W3C trace id of an accepted inbound traceparent (dashed), when the
	 * execution continues a caller's trace. Kept apart from `traceId`, which
	 * is always Integriq's own id and the record's uuid, so a caller can
	 * never choose which record its execution writes (REQ-OTEL-004).
	 *
	 * @var string|null
	 */
	private ?string $otelTraceId = null;

	/**
	 * Set only on a trace created by replay — the original trace's id.
	 *
	 * @var string|null
	 */
	private ?string $replayOf;

	/**
	 * True when this context was created by a replay (dry-run or forced).
	 *
	 * @var boolean
	 */
	private bool $isReplay;

	/**
	 * True when this context is a dry-run preview replay — write-shaped
	 * pipeline stages MUST NOT perform their write (rule-pipeline REQ-RULE-011).
	 *
	 * @var boolean
	 */
	private bool $dryRun;

	/**
	 * What triggered this execution: http|cron|manual.
	 *
	 * @var string|null
	 */
	private ?string $triggeredBy;

	/**
	 * Ordered in-memory step buffer. Each entry:
	 * {order, type, name, timing, status, durationMs, startedAt, input, output}.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $steps = [];

	/**
	 * Steps dropped once the cap was reached, tallied by status.
	 *
	 * @var array<string, int>
	 */
	private array $droppedByStatus = [];

	/**
	 * How many detailed steps one trace retains.
	 *
	 * A trace records ONE STEP PER SYNCHRONISED OBJECT, and each step carries
	 * that object's `input` and `output`. Unbounded, a synchronization's trace is
	 * therefore a second copy of everything it just imported — held for the whole
	 * run, then written into a single object.
	 *
	 * MEASURED 2026-08-14 on data.overheid.nl. A 19,822-object run finished its
	 * actual work in 186 s — every object written, every contract written, the
	 * log saved — and then spent OVER TEN MINUTES at 100% CPU with no database
	 * activity, inside the one `saveObject()` that persists this array. Nothing
	 * appeared in any log; the run read exactly like a hang, and the objects were
	 * already there, so nothing downstream noticed either.
	 *
	 * Five hundred is far more than anyone reads by hand and far below where the
	 * cost appears. Past it the steps are TALLIED rather than kept, so the trace
	 * still reports what happened — it stops reporting it one row at a time.
	 *
	 * @var int
	 */
	private const MAX_RETAINED_STEPS = 500;

	/**
	 * Values a value source declared secret, withheld from every snapshot by
	 * value (expression-value-sources REQ-EVS-004). Longest first, so a longer
	 * secret is replaced before a shorter one it contains.
	 *
	 * @var array<int, string>
	 */
	private array $withheldValues = [];

	/**
	 * Below this length a withheld value is replaced only where it is the whole
	 * value: replacing every "1" inside every string would erase the trace.
	 *
	 * @var int
	 */
	private const MIN_SUBSTRING_LENGTH = 4;

	/**
	 * Written in place of a withheld value: the same marker as
	 * SensitiveFieldRegistry::PLACEHOLDER, so a trace reads one redaction
	 * marker whichever path redacted.
	 *
	 * @var string
	 */
	public const WITHHELD_MARKER = '***REDACTED***';

	/**
	 * Constructor. Mints a fresh UUIDv4 traceId unless one is supplied
	 * (replay/rehydration passes the original traceId to continue an
	 * existing trace — design.md Decision 2's approval-resume continuation).
	 *
	 * @param string $entryPoint endpoint|job|event|sync.
	 * @param string|null $entryPointId uuid of the endpoint/job/subscription/synchronization.
	 * @param string|null $traceId Explicit traceId to reuse (resume/rehydration); minted fresh when null.
	 * @param string|null $replayOf Original trace id, when this context is a replay.
	 * @param boolean $isReplay Whether this context was created by a replay.
	 * @param boolean $dryRun Whether this context is a dry-run preview.
	 * @param string|null $triggeredBy http|cron|manual.
	 * @param array<int, array<string, mixed>> $priorSteps Steps already recorded before this context was
	 *                                                     (re)constructed — the
	 *                                                     approval-suspend/resume continuation
	 *                                                     (design.md Decision 2) rehydrates a context
	 *                                                     pre-loaded with the `before`-phase steps so
	 *                                                     `addStep()` continues the SAME ordered
	 *                                                     sequence rather than restarting at order 1.
	 *
	 * @spec openspec/specs/execution-trace/spec.md#requirement-execution-id-minted-at-every-entry-point-and-propagated-through-the-pipeline-req-001
	 * @spec openspec/specs/execution-trace/spec.md#requirement-trace-persistence-as-one-execution_trace-object-per-execution-req-004
	 */
	public function __construct(
		string $entryPoint,
		?string $entryPointId = null,
		?string $traceId = null,
		?string $replayOf = null,
		bool $isReplay = false,
		bool $dryRun = false,
		?string $triggeredBy = null,
		array $priorSteps = [],
	) {
		$this->traceId = ($traceId ?? (string)Uuid::v4());
		$this->entryPoint = $entryPoint;
		$this->entryPointId = $entryPointId;
		$this->startedAtUs = (int)round(microtime(true) * 1000000);
		$this->startedAt = (new DateTime())->format(DateTime::ATOM);
		$this->replayOf = $replayOf;
		$this->isReplay = $isReplay;
		$this->dryRun = $dryRun;
		$this->triggeredBy = $triggeredBy;
		$this->steps = $priorSteps;

	}//end __construct()

	/**
	 * Append one ordered step to the in-memory buffer.
	 *
	 * `$input`/`$output` MUST already be redacted by the caller via
	 * `SensitiveFieldRegistry::redactArray()` (design.md Decision 3) — this
	 * method never redacts by name. It does withhold, by value and BEFORE the
	 * step is buffered, every value handed to withholdValue().
	 *
	 * `$startedAtMicrotime`/`$finishedAtMicrotime` (as returned by
	 * `microtime(true)`) let the caller report the step's own wall-clock
	 * span; when omitted, both default to "now" so `durationMs` is `0` for
	 * steps whose caller does not track sub-step timing.
	 *
	 * @param string $type Step type: rule|mapping|synchronization|call.
	 * @param string $name Human-readable step name (rule name, mapping name, etc.).
	 * @param string|null $timing Pipeline phase the step ran in (before|after), or null when not applicable.
	 * @param string $status success|skipped|skipped_dry_run|error.
	 * @param array<string, mixed> $input Already-redacted input snapshot.
	 * @param array<string, mixed> $output Already-redacted output snapshot.
	 * @param float|null $startedAtMicrotime microtime(true) at step start; defaults to now.
	 * @param float|null $finishedAtMicrotime microtime(true) at step end; defaults to now.
	 * @param string|null $spanId The span id an outbound call carried in its traceparent, when this step made one
	 *                            (REQ-OTEL-004); the exported span then has the id the partner saw.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/execution-trace/spec.md#requirement-ordered-per-execution-step-timeline-req-002
	 * @spec openspec/specs/expression-value-sources/spec.md#requirement-a-resolved-external-value-is-redacted-before-it-is-buffered-req-evs-004
	 */
	public function addStep(
		string $type,
		string $name,
		?string $timing,
		string $status,
		array $input = [],
		array $output = [],
		?float $startedAtMicrotime = null,
		?float $finishedAtMicrotime = null,
		?string $spanId = null,
	): void {
		$start = ($startedAtMicrotime ?? microtime(true));
		$end = ($finishedAtMicrotime ?? $start);

		// Past the cap, count rather than keep. Dropping the step's `input` and
		// `output` is the whole point: those hold the record itself, so retaining
		// them makes the trace a duplicate of the import.
		if (count($this->steps) >= self::MAX_RETAINED_STEPS) {
			$this->droppedByStatus[$status] = (($this->droppedByStatus[$status] ?? 0) + 1);

			return;
		}

		$this->steps[] = [
			'order' => (count($this->steps) + 1),
			'type' => $type,
			'name' => $name,
			'timing' => $timing,
			'status' => $status,
			'durationMs' => (int)round(($end - $start) * 1000),
			'startedAt' => (new DateTime('@' . ((int)$start)))->format(DateTime::ATOM),
			'startedAtUs' => (int)round($start * 1000000),
			'input' => $this->withhold(value: $input),
			'output' => $this->withhold(value: $output),
		];
		if ($spanId !== null) {
			$this->steps[(count($this->steps) - 1)]['spanId'] = $spanId;
		}

	}//end addStep()

	/**
	 * Withhold a resolved secret from every snapshot this trace buffers.
	 *
	 * Called by the value-source registry the moment it resolves a reference
	 * its source declares secret, so the value is known to the recorder before
	 * any step can carry it. Steps already buffered are scrubbed too: the
	 * buffer never holds the value, whichever came first.
	 *
	 * @param mixed $value The resolved value; arrays are withheld leaf by leaf.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/expression-value-sources/spec.md#requirement-a-resolved-external-value-is-redacted-before-it-is-buffered-req-evs-004
	 */
	public function withholdValue(mixed $value): void {
		$known = count($this->withheldValues);
		$this->collectWithheld(value: $value);
		if (count($this->withheldValues) === $known) {
			return;
		}

		usort($this->withheldValues, static fn (string $a, string $b): int => (strlen($b) <=> strlen($a)));
		$this->steps = $this->withhold(value: $this->steps);
	}//end withholdValue()

	/**
	 * Add every scalar leaf of a resolved value to the withheld list.
	 *
	 * @param mixed $value The resolved value.
	 *
	 * @return void
	 */
	private function collectWithheld(mixed $value): void {
		if (is_array($value) === true) {
			array_walk_recursive($value, function (mixed $leaf): void {
				$this->collectWithheld(value: $leaf);
			});
			return;
		}

		if (is_scalar($value) === false || is_bool($value) === true) {
			return;
		}

		$text = (string)$value;
		if ($text === '' || in_array($text, $this->withheldValues, true) === true) {
			return;
		}

		$this->withheldValues[] = $text;
	}//end collectWithheld()

	/**
	 * A copy of a snapshot with every withheld value replaced by the placeholder.
	 *
	 * @param mixed $value The snapshot or one of its leaves.
	 *
	 * @return mixed The scrubbed copy.
	 */
	private function withhold(mixed $value): mixed {
		if ($this->withheldValues === []) {
			return $value;
		}

		if (is_array($value) === true) {
			return array_map(fn (mixed $leaf): mixed => $this->withhold(value: $leaf), $value);
		}

		if (is_scalar($value) === false || is_bool($value) === true) {
			return $value;
		}

		$text = (string)$value;
		if (in_array($text, $this->withheldValues, true) === true) {
			return self::WITHHELD_MARKER;
		}

		if (is_string($value) === false) {
			return $value;
		}

		foreach ($this->withheldValues as $secret) {
			if (strlen($secret) >= self::MIN_SUBSTRING_LENGTH) {
				$text = str_replace($secret, self::WITHHELD_MARKER, $text);
			}
		}

		return $text;
	}//end withhold()

	/**
	 * Get the minted traceId.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/execution-trace/spec.md#requirement-execution-id-minted-at-every-entry-point-and-propagated-through-the-pipeline-req-001
	 */
	public function getTraceId(): string {
		return $this->traceId;
	}//end getTraceId()

	/**
	 * Get the entry point that minted this context.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/execution-trace/spec.md#requirement-execution-id-minted-at-every-entry-point-and-propagated-through-the-pipeline-req-001
	 */
	public function getEntryPoint(): string {
		return $this->entryPoint;
	}//end getEntryPoint()

	/**
	 * Get the entry point's own id (endpoint/job/subscription/synchronization uuid).
	 *
	 * @return string|null
	 *
	 * @spec openspec/specs/execution-trace/spec.md#requirement-execution-id-minted-at-every-entry-point-and-propagated-through-the-pipeline-req-001
	 */
	public function getEntryPointId(): ?string {
		return $this->entryPointId;
	}//end getEntryPointId()

	/**
	 * Get the ISO 8601 timestamp this context was minted.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/execution-trace/spec.md#requirement-execution-id-minted-at-every-entry-point-and-propagated-through-the-pipeline-req-001
	 */
	public function getStartedAt(): string {
		return $this->startedAt;
	}//end getStartedAt()

	/**
	 * Get the microsecond start of this context.
	 *
	 * @return int Microseconds since the epoch.
	 *
	 * @spec openspec/changes/archive/2026-11-17-observability-opentelemetry-export/specs/execution-trace/spec.md#requirement-a-persisted-trace-is-exported-as-opentelemetry-spans-req-otel-001
	 */
	public function getStartedAtUs(): int {
		return $this->startedAtUs;
	}//end getStartedAtUs()

	/**
	 * Record the caller's span id from an accepted inbound traceparent.
	 *
	 * @param string $parentSpanId 16 hex characters.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-17-observability-opentelemetry-export/specs/execution-trace/spec.md#requirement-trace-context-travels-in-and-out-as-w3c-traceparent-req-otel-004
	 */
	public function setParentSpanId(string $parentSpanId): void {
		$this->parentSpanId = $parentSpanId;
	}//end setParentSpanId()

	/**
	 * The caller's span id, when the trace continues a caller's trace.
	 *
	 * @return string|null 16 hex characters, or null.
	 *
	 * @spec openspec/changes/archive/2026-11-17-observability-opentelemetry-export/specs/execution-trace/spec.md#requirement-trace-context-travels-in-and-out-as-w3c-traceparent-req-otel-004
	 */
	public function getParentSpanId(): ?string {
		return $this->parentSpanId;
	}//end getParentSpanId()

	/**
	 * Continue a caller's W3C trace: exported spans and outbound
	 * traceparent headers carry this id, the record keeps its own.
	 *
	 * @param string $otelTraceId The inbound trace id (dashed uuid form).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-17-observability-opentelemetry-export/specs/execution-trace/spec.md#requirement-trace-context-travels-in-and-out-as-w3c-traceparent-req-otel-004
	 */
	public function setOtelTraceId(string $otelTraceId): void {
		$this->otelTraceId = $otelTraceId;
	}//end setOtelTraceId()

	/**
	 * The inbound W3C trace id, when the execution continues a caller's
	 * trace; null when Integriq started the trace.
	 *
	 * @return string|null The dashed trace id, or null.
	 *
	 * @spec openspec/changes/archive/2026-11-17-observability-opentelemetry-export/specs/execution-trace/spec.md#requirement-trace-context-travels-in-and-out-as-w3c-traceparent-req-otel-004
	 */
	public function getInboundOtelTraceId(): ?string {
		return $this->otelTraceId;
	}//end getInboundOtelTraceId()

	/**
	 * The W3C trace id this execution travels under: the caller's when one
	 * was accepted, Integriq's own otherwise.
	 *
	 * @return string The dashed trace id.
	 *
	 * @spec openspec/changes/archive/2026-11-17-observability-opentelemetry-export/specs/execution-trace/spec.md#requirement-trace-context-travels-in-and-out-as-w3c-traceparent-req-otel-004
	 */
	public function getOtelTraceId(): string {
		return ($this->otelTraceId ?? $this->traceId);
	}//end getOtelTraceId()

	/**
	 * Get the ordered step buffer.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/specs/execution-trace/spec.md#requirement-ordered-per-execution-step-timeline-req-002
	 */
	public function getSteps(): array {
		if ($this->droppedByStatus === []) {
			return $this->steps;
		}

		// One synthetic final entry, so a truncated trace SAYS it is truncated.
		// Silently returning the first 500 of 19,822 would be worse than the cost
		// it avoids: the trace would read as a complete record of a short run.
		$steps = $this->steps;
		$steps[] = [
			'order' => (count($steps) + 1),
			'type' => 'synchronization',
			'name' => 'truncated',
			'timing' => null,
			'status' => 'truncated',
			'durationMs' => 0,
			'startedAt' => (new DateTime())->format(DateTime::ATOM),
			'input' => [],
			'output' => [
				'retainedSteps' => count($this->steps),
				'droppedSteps' => array_sum($this->droppedByStatus),
				'droppedByStatus' => $this->droppedByStatus,
			],
		];

		return $steps;
	}//end getSteps()

	/**
	 * Get the original trace id this context replays, when applicable.
	 *
	 * @return string|null
	 *
	 * @spec openspec/specs/execution-trace/spec.md#requirement-dry-run-replay-performs-no-writes-req-005
	 */
	public function getReplayOf(): ?string {
		return $this->replayOf;
	}//end getReplayOf()

	/**
	 * Whether this context was created by a replay.
	 *
	 * @return boolean
	 *
	 * @spec openspec/specs/execution-trace/spec.md#requirement-dry-run-replay-performs-no-writes-req-005
	 */
	public function isReplay(): bool {
		return $this->isReplay;
	}//end isReplay()

	/**
	 * Whether this context is a dry-run preview — write-shaped stages MUST
	 * suppress their side effect (rule-pipeline REQ-RULE-011).
	 *
	 * @return boolean
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-dry-run-mode-suppresses-write-shaped-rule-dispatch-req-rule-011
	 */
	public function isDryRun(): bool {
		return $this->dryRun;
	}//end isDryRun()

	/**
	 * Get what triggered this execution.
	 *
	 * @return string|null
	 *
	 * @spec openspec/specs/execution-trace/spec.md#requirement-execution-id-minted-at-every-entry-point-and-propagated-through-the-pipeline-req-001
	 */
	public function getTriggeredBy(): ?string {
		return $this->triggeredBy;
	}//end getTriggeredBy()
}//end class

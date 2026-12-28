<?php

/**
 * Integriq exchange job runner.
 *
 * Runs one exchange job: handler check, mapping check, gate, mapping,
 * dispatch, rejections, conclusion.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Exchange
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Exchange;

use DateTime;
use OCA\Integriq\Event\ExchangeJobConcludedEvent;
use OCA\Integriq\Service\MappingService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\EventDispatcher\IEventDispatcher;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * One run of one exchange job (design D4).
 *
 * The order matters: a target without a handler and a job naming a missing
 * mapping fail before the owning app is asked anything, and the gate is asked
 * before a single record is touched. The records the gate hands over are
 * mapped and dispatched in this process and never written anywhere.
 *
 * @spec openspec/specs/exchange-jobs/spec.md#requirement-req-003-integriq-asks-the-owning-app-before-a-job-runs-and-fails-closed
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class ExchangeJobRunner implements ExchangeJobRunnerInterface {

	/**
	 * Constructor.
	 *
	 * @param ExchangeJobService       $jobs       Job store access.
	 * @param ExchangeGateClient       $gate       Asks the owning app.
	 * @param ExchangeTargetDispatcher $dispatcher Hands records to the adapters.
	 * @param ExchangeRejectionService $rejections Stores rejected records.
	 * @param MappingService           $mappings   Applies the job's mapping.
	 * @param IEventDispatcher         $events     Raises the concluded event.
	 * @param LoggerInterface          $logger     Logger.
	 * @param ExchangeRunRules         $rules      The run's pure decisions.
	 */
	public function __construct(
		private readonly ExchangeJobService $jobs,
		private readonly ExchangeGateClient $gate,
		private readonly ExchangeTargetDispatcher $dispatcher,
		private readonly ExchangeRejectionService $rejections,
		private readonly MappingService $mappings,
		private readonly IEventDispatcher $events,
		private readonly LoggerInterface $logger,
		private readonly ExchangeRunRules $rules = new ExchangeRunRules(),
	) {

	}//end __construct()

	/**
	 * Run one exchange job.
	 *
	 * @param string $jobId The job's uuid.
	 *
	 * @return array{level: string, message: string} The job_log entry.
	 *
	 * @spec openspec/specs/exchange-jobs/spec.md#requirement-req-003-integriq-asks-the-owning-app-before-a-job-runs-and-fails-closed
	 */
	public function run(string $jobId): array {
		$job = $this->jobs->findJob(jobId: $jobId);
		if ($job === null) {
			return ['level' => 'ERROR', 'message' => sprintf('Exchange job "%s" was not found.', $jobId)];
		}

		$run = new ExchangeJobRun(job: $job, data: $job->getObject());
		$stopped = $this->notRunnable(data: $run->data) ?? $this->handlerFailure(run: $run) ?? $this->mappingFailure(run: $run);
		if ($stopped !== null) {
			return $stopped;
		}

		$this->recordDeadRun(run: $run, jobId: $jobId);

		return $this->askAndDispatch(run: $run, jobId: $jobId);

	}//end run()

	/**
	 * The log entry for a job that is not an exchange job or not queued; nothing is saved.
	 *
	 * @param array<string,mixed> $data The job data.
	 *
	 * @return array{level: string, message: string}|null The job_log entry, or null when the job may run.
	 */
	private function notRunnable(array $data): ?array {
		if ((string)($data['exchangeTarget'] ?? '') === '') {
			return ['level' => 'WARNING', 'message' => 'This job is not an exchange job; nothing to do.'];
		}

		return $this->rules->notQueued(data: $data);

	}//end notRunnable()

	/**
	 * Fail the job when no handler serves its target and direction.
	 *
	 * @param ExchangeJobRun $run The run.
	 *
	 * @return array{level: string, message: string}|null The job_log entry, or null when a handler exists.
	 */
	private function handlerFailure(ExchangeJobRun $run): ?array {
		$target = (string)($run->data['exchangeTarget'] ?? '');
		$direction = (string)($run->data['exchangeDirection'] ?? '');
		if ($this->dispatcher->supports(target: $target, direction: $direction) === true) {
			return null;
		}

		return $this->fail(run: $run, outcome: $this->rules->failure(code: 'no-handler', detail: sprintf('No handler for %s %s.', $target, $direction)));

	}//end handlerFailure()

	/**
	 * Load the job's mapping onto the run, or fail the job when it names one that does not exist.
	 *
	 * @param ExchangeJobRun $run The run.
	 *
	 * @return array{level: string, message: string}|null The job_log entry, or null when the run may go on.
	 */
	private function mappingFailure(ExchangeJobRun $run): ?array {
		$mappingSlug = (string)($run->data['exchangeMapping'] ?? '');
		if ($mappingSlug === '') {
			return null;
		}

		$run->mapping = $this->jobs->findMapping(slug: $mappingSlug);
		if ($run->mapping !== null) {
			return null;
		}

		return $this->fail(run: $run, outcome: $this->rules->failure(code: 'mapping-missing', detail: sprintf('No mapping "%s".', $mappingSlug)));

	}//end mappingFailure()

	/**
	 * Mark the job running, ask the owning app, and dispatch what it allows.
	 *
	 * @param ExchangeJobRun $run   The run.
	 * @param string         $jobId The job's uuid as asked for.
	 *
	 * @return array{level: string, message: string} The job_log entry.
	 *
	 * @spec openspec/specs/exchange-jobs/spec.md#requirement-a-class-roster-import-job-reads-the-schools-classes-from-the-oneroster-source-its-scope-names
	 */
	private function askAndDispatch(ExchangeJobRun $run, string $jobId): array {
		$this->markRunning(run: $run, jobId: $jobId);

		$decision = $this->gate->ask(jobId: $jobId, job: $run->data);
		$records = $decision['records'];
		unset($decision['records']);
		$run->data['gateDecision'] = $decision;

		if ($decision['decision'] !== ExchangeGateClient::DECISION_ALLOW) {
			return $this->finish(run: $run, outcome: $this->rules->refusal(data: $run->data, decision: $decision));
		}

		return $this->dispatchAllowed(run: $run, records: $records);

	}//end askAndDispatch()

	/**
	 * Save the earlier run as failed when it died, before a new run starts.
	 *
	 * @param ExchangeJobRun $run   The run.
	 * @param string         $jobId The job's uuid.
	 *
	 * @return void
	 */
	private function recordDeadRun(ExchangeJobRun $run, string $jobId): void {
		if ($this->rules->abandoned(data: $run->data) === false) {
			return;
		}

		$run->data = $this->rules->recordedAsFailed(data: $run->data);
		$this->jobs->saveJob(data: $run->data, uuid: $jobId);

	}//end recordDeadRun()

	/**
	 * Save the job as running, with its start time.
	 *
	 * @param ExchangeJobRun $run   The run.
	 * @param string         $jobId The job's uuid.
	 *
	 * @return void
	 */
	private function markRunning(ExchangeJobRun $run, string $jobId): void {
		$run->data['exchangeStatus'] = ExchangeJobService::STATUS_RUNNING;
		$run->data['startedAt'] = (new DateTime())->format('c');
		unset($run->data['exchangeError']);
		$this->jobs->saveJob(data: $run->data, uuid: $jobId);

	}//end markRunning()

	/**
	 * Dispatch the records the gate allowed, or those the job's source holds.
	 *
	 * @param ExchangeJobRun                   $run     The run.
	 * @param array<int, array<string, mixed>> $records The records the gate answered.
	 *
	 * @return array{level: string, message: string} The job_log entry.
	 */
	private function dispatchAllowed(ExchangeJobRun $run, array $records): array {
		// A class-roster import reads its records from the source its scope names, not from the gate.
		$read = $this->gate->sourceRecords(job: $run->data);
		if ($read !== null && $read['failure'] !== null) {
			return $this->fail(run: $run, outcome: $this->rules->failure(code: $read['failure']['code'], detail: $read['failure']['detail']));
		}

		if ($read !== null) {
			$records = $read['records'];
		}

		return $this->dispatchRecords(run: $run, records: $this->rules->onlyRequested(records: $records, scope: $this->rules->scopeOf(data: $run->data)));

	}//end dispatchAllowed()

	/**
	 * Map and dispatch the allowed records, record rejections, and finish.
	 *
	 * @param ExchangeJobRun                   $run     The run.
	 * @param array<int, array<string, mixed>> $records The allowed records a resubmission narrowed.
	 *
	 * @return array{level: string, message: string} The job_log entry.
	 */
	private function dispatchRecords(ExchangeJobRun $run, array $records): array {
		$mapping = $this->mapRecords(run: $run, records: $records);

		$outcome = $this->dispatcher->dispatch(handOff: $this->handOff(run: $run, mapped: $mapping['mapped']));
		if ($outcome['refusal'] !== null) {
			$detail = $this->rules->refusalDetail(code: $outcome['refusal']);
			return $this->fail(run: $run, outcome: $this->rules->failure(code: $outcome['refusal'], detail: $detail));
		}

		$this->storeRejections(run: $run, rejected: array_merge($mapping['rejected'], $outcome['rejected']));

		return $this->finish(run: $run, outcome: $this->delivered(run: $run, counts: $this->rules->deliveryCounts(records: $records, outcome: $outcome)));

	}//end dispatchRecords()

	/**
	 * Apply the job's mapping to each record; a record that fails mapping becomes a rejection.
	 *
	 * @param ExchangeJobRun                   $run     The run.
	 * @param array<int, array<string, mixed>> $records The records to send.
	 *
	 * @return array{mapped: array<int, array<string, mixed>>, rejected: array<int, array<string, mixed>>}
	 */
	private function mapRecords(ExchangeJobRun $run, array $records): array {
		$result = ['mapped' => [], 'rejected' => []];
		foreach ($records as $record) {
			$recordData = $this->mapRecord(run: $run, record: $record);
			if ($recordData === null) {
				$result['rejected'][] = $this->rejectionFor(record: $record, code: 'mapping-failed');
				continue;
			}

			$result['mapped'][] = array_merge($record, ['data' => $recordData]);
		}

		return $result;

	}//end mapRecords()

	/**
	 * One record's data, mapped when the job names a mapping.
	 *
	 * @param ExchangeJobRun       $run    The run.
	 * @param array<string, mixed> $record The record.
	 *
	 * @return array<string, mixed>|null The record data, or null when the mapping failed.
	 */
	private function mapRecord(ExchangeJobRun $run, array $record): ?array {
		$recordData = $record['data'] ?? [];
		if (is_array($recordData) === false) {
			$recordData = [];
		}

		if ($run->mapping === null) {
			return $recordData;
		}

		return $this->executeMapping(run: $run, recordData: $recordData);

	}//end mapRecord()

	/**
	 * Run the job's mapping over one record's data.
	 *
	 * @param ExchangeJobRun       $run        The run, whose mapping is set.
	 * @param array<string, mixed> $recordData The record data.
	 *
	 * @return array<string, mixed>|null The mapped data, or null when the mapping failed.
	 */
	private function executeMapping(ExchangeJobRun $run, array $recordData): ?array {
		try {
			return $this->mappings->executeMapping(mapping: $run->mapping, input: $recordData);
		} catch (Throwable $exception) {
			// The exception class only: a mapping error can quote its input,
			// which may hold a persoonsgebonden nummer.
			$this->logger->info('[ExchangeJobRunner] mapping failed for a record of job '.$run->job->getUuid().': '.get_class($exception));
			return null;
		}

	}//end executeMapping()

	/**
	 * The hand-off of the mapped records to the target's adapter.
	 *
	 * @param ExchangeJobRun                   $run    The run.
	 * @param array<int, array<string, mixed>> $mapped The mapped records.
	 *
	 * @return ExchangeHandOff The hand-off.
	 */
	private function handOff(ExchangeJobRun $run, array $mapped): ExchangeHandOff {
		return new ExchangeHandOff(
			jobId: $run->job->getUuid(),
			target: (string)$run->data['exchangeTarget'],
			direction: (string)$run->data['exchangeDirection'],
			scope: $this->rules->scopeOf(data: $run->data),
			records: $mapped,
			ownerApp: (string)($run->data['ownerApp'] ?? ''),
			ownerRef: (string)($run->data['ownerRef'] ?? '')
		);

	}//end handOff()

	/**
	 * The outcome of a dispatch the target answered: succeeded, partial or failed by the accepted count.
	 *
	 * @param ExchangeJobRun       $run    The run.
	 * @param ExchangeRecordCounts $counts Processed and accepted records.
	 *
	 * @return ExchangeJobOutcome The outcome.
	 */
	private function delivered(ExchangeJobRun $run, ExchangeRecordCounts $counts): ExchangeJobOutcome {
		$outcome = new ExchangeJobOutcome(
			status: $this->rules->deliveredStatus(counts: $counts),
			message: sprintf('%d of %d records accepted by %s.', $counts->accepted, $counts->processed, (string)$run->data['exchangeTarget'])
		);
		$outcome->counts = $counts;

		return $outcome;

	}//end delivered()

	/**
	 * Store this run's rejections. A resubmission reopens its own rejection.
	 *
	 * @param ExchangeJobRun                   $run      The run.
	 * @param array<int, array<string, mixed>> $rejected The rejections.
	 *
	 * @return void
	 */
	private function storeRejections(ExchangeJobRun $run, array $rejected): void {
		foreach ($rejected as $rejection) {
			try {
				$this->storeRejection(run: $run, rejection: $rejection);
			} catch (Throwable $exception) {
				$this->logger->warning(
					'[ExchangeJobRunner] a rejection of job ' . $run->job->getUuid() . ' was not stored: ' . $exception->getMessage()
				);
			}
		}

	}//end storeRejections()

	/**
	 * Store one rejection, or reopen the rejection a resubmission answers.
	 *
	 * @param ExchangeJobRun       $run       The run.
	 * @param array<string, mixed> $rejection The rejection.
	 *
	 * @return void
	 */
	private function storeRejection(ExchangeJobRun $run, array $rejection): void {
		$resubmissionOf = (string)($run->data['resubmissionOf'] ?? '');
		if ($resubmissionOf !== '') {
			$this->rejections->reopen(rejectionId: $resubmissionOf, rejection: $rejection);
			return;
		}

		$this->rejections->record(
			jobId: $run->job->getUuid(),
			target: (string)$run->data['exchangeTarget'],
			rejection: $rejection,
			ownerApp: (string)($run->data['ownerApp'] ?? '')
		);

	}//end storeRejection()

	/**
	 * Fail the job as a whole: the failure's message is also the job's error.
	 *
	 * @param ExchangeJobRun     $run     The run.
	 * @param ExchangeJobOutcome $outcome The failed outcome.
	 *
	 * @return array{level: string, message: string} The job_log entry.
	 */
	private function fail(ExchangeJobRun $run, ExchangeJobOutcome $outcome): array {
		$run->data['exchangeError'] = $outcome->message;

		return $this->finish(run: $run, outcome: $outcome);

	}//end fail()

	/**
	 * Save the terminal state and raise the concluded event.
	 *
	 * @param ExchangeJobRun     $run     The run.
	 * @param ExchangeJobOutcome $outcome The terminal status, message and counts.
	 *
	 * @return array{level: string, message: string} The job_log entry.
	 */
	private function finish(ExchangeJobRun $run, ExchangeJobOutcome $outcome): array {
		$run->data['exchangeStatus'] = $outcome->status;
		$run->data['exchangeResult'] = $outcome->counts->result();
		$run->data['finishedAt'] = (new DateTime())->format('c');
		$this->jobs->saveJob(data: $run->data, uuid: $run->job->getUuid());
		$this->announceConcluded(run: $run);

		return ['level' => $this->logLevel(status: $outcome->status), 'message' => $outcome->message];

	}//end finish()

	/**
	 * Raise the concluded event for the run's saved terminal state.
	 *
	 * @param ExchangeJobRun $run The run.
	 *
	 * @return void
	 */
	private function announceConcluded(ExchangeJobRun $run): void {
		try {
			$this->events->dispatchTyped($this->concludedEvent(run: $run));
		} catch (Throwable $exception) {
			// A consumer's listener failing must not undo the run it observes.
			$this->logger->warning('[ExchangeJobRunner] a concluded listener failed: ' . $exception->getMessage());
		}

	}//end announceConcluded()

	/**
	 * The concluded event for the run's saved terminal state.
	 *
	 * @param ExchangeJobRun $run The run.
	 *
	 * @return ExchangeJobConcludedEvent The event.
	 */
	private function concludedEvent(ExchangeJobRun $run): ExchangeJobConcludedEvent {
		$data = $run->data;

		return new ExchangeJobConcludedEvent(
			ownerApp: (string)($data['ownerApp'] ?? ''),
			jobId: $run->job->getUuid(),
			target: (string)($data['exchangeTarget'] ?? ''),
			direction: (string)($data['exchangeDirection'] ?? ''),
			ownerRef: (string)($data['ownerRef'] ?? ''),
			status: $data['exchangeStatus'],
			result: $data['exchangeResult'],
			gateDecision: $this->gateDecisionOf(data: $data),
			errorMessage: $this->errorMessageOf(data: $data)
		);

	}//end concludedEvent()

	/**
	 * The stored gate decision, or null when the job has none.
	 *
	 * @param array<string,mixed> $data The job data.
	 *
	 * @return array<string,mixed>|null The gate decision.
	 */
	private function gateDecisionOf(array $data): ?array {
		$gateDecision = $data['gateDecision'] ?? null;
		if (is_array($gateDecision) === false) {
			return null;
		}

		return $gateDecision;

	}//end gateDecisionOf()

	/**
	 * The job error, or null when the job has none.
	 *
	 * @param array<string,mixed> $data The job data.
	 *
	 * @return string|null The error message.
	 */
	private function errorMessageOf(array $data): ?string {
		if (empty($data['exchangeError']) === false) {
			return (string)$data['exchangeError'];
		}

		return null;

	}//end errorMessageOf()

	/**
	 * The job_log level of a terminal status.
	 *
	 * @param string $status The terminal status.
	 *
	 * @return string SUCCESS, WARNING or ERROR.
	 */
	private function logLevel(string $status): string {
		if ($status === ExchangeJobService::STATUS_FAILED) {
			return 'ERROR';
		}

		if ($status !== ExchangeJobService::STATUS_SUCCEEDED) {
			return 'WARNING';
		}

		return 'SUCCESS';

	}//end logLevel()

	/**
	 * A rejection for a record that never reached the adapter.
	 *
	 * @param array<string,mixed> $record The record.
	 * @param string              $code   The error code.
	 *
	 * @return array<string,mixed> The rejection.
	 */
	private function rejectionFor(array $record, string $code): array {
		return [
			'recordId' => (string)($record['recordId'] ?? ''),
			'sourceKind' => (string)($record['sourceKind'] ?? ''),
			'errorCode' => $code,
			'offendingFields' => [],
		];

	}//end rejectionFor()
}//end class

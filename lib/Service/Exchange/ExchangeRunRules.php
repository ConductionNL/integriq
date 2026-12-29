<?php

/**
 * Integriq exchange run rules.
 *
 * The pure decisions {@see ExchangeJobRunner} takes during one run: which
 * records a resubmission sends, what a delivery counts and concludes, and the
 * failure and refusal outcomes. Kept apart from the runner so each stays small.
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
 *
 * @spec openspec/specs/exchange-jobs/spec.md#requirement-req-003-integriq-asks-the-owning-app-before-a-job-runs-and-fails-closed
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Exchange;

use DateTimeImmutable;
use Exception;

/**
 * Pure rules of an exchange run.
 *
 * @spec openspec/specs/exchange-jobs/spec.md#requirement-req-003-integriq-asks-the-owning-app-before-a-job-runs-and-fails-closed
 */
final class ExchangeRunRules {

	/**
	 * The job's scope, or an empty scope when it is not a list.
	 *
	 * @param array<string,mixed> $data The job data.
	 *
	 * @return array<string,mixed> The scope.
	 *
	 * @spec openspec/specs/exchange-jobs/spec.md#requirement-req-003-integriq-asks-the-owning-app-before-a-job-runs-and-fails-closed
	 */
	public function scopeOf(array $data): array {
		$scope = $data['exchangeScope'] ?? [];
		if (is_array($scope) === false) {
			return [];
		}

		return $scope;

	}//end scopeOf()

	/**
	 * Keep only the records a resubmission asks for.
	 *
	 * @param array<int, array<string, mixed>> $records The allowed records.
	 * @param array<string,mixed>              $scope   The job's scope.
	 *
	 * @return array<int, array<string, mixed>> The records to send.
	 *
	 * @spec openspec/specs/exchange-jobs/spec.md#requirement-req-003-integriq-asks-the-owning-app-before-a-job-runs-and-fails-closed
	 */
	public function onlyRequested(array $records, array $scope): array {
		$wanted = $scope['recordIds'] ?? null;
		if (is_array($wanted) === false || $wanted === []) {
			return array_values($records);
		}

		$wanted = array_map('strval', $wanted);
		return array_values(
			array_filter(
				$records,
				static fn (array $record): bool => in_array((string)($record['recordId'] ?? ''), $wanted, true)
			)
		);

	}//end onlyRequested()

	/**
	 * The job error detail for a job-wide refusal.
	 *
	 * @param string $code The refusal code.
	 *
	 * @return string The detail.
	 *
	 * @spec openspec/specs/exchange-jobs/spec.md#requirement-req-012-an-unanswered-import-ends-with-no-owner-answer
	 */
	public function refusalDetail(string $code): string {
		if ($code === ExchangeTargetDispatcher::CODE_NO_OWNER_ANSWER) {
			return 'The owning app did not take the received records.';
		}

		return 'The target cannot run this job.';

	}//end refusalDetail()

	/**
	 * A job-wide failure: the error code and a short explanation.
	 *
	 * @param string $code   The error code.
	 * @param string $detail A short explanation.
	 *
	 * @return ExchangeJobOutcome The failed outcome, its message `code: detail`.
	 *
	 * @spec openspec/specs/exchange-jobs/spec.md#requirement-req-003-integriq-asks-the-owning-app-before-a-job-runs-and-fails-closed
	 */
	public function failure(string $code, string $detail): ExchangeJobOutcome {
		return new ExchangeJobOutcome(status: ExchangeJobService::STATUS_FAILED, message: $code . ': ' . $detail);

	}//end failure()

	/**
	 * Succeeded when every record was accepted, failed when none was, partial otherwise.
	 *
	 * @param ExchangeRecordCounts $counts Processed and accepted records.
	 *
	 * @return string The exchange status.
	 *
	 * @spec openspec/specs/exchange-jobs/spec.md#requirement-req-003-integriq-asks-the-owning-app-before-a-job-runs-and-fails-closed
	 */
	public function deliveredStatus(ExchangeRecordCounts $counts): string {
		if ($counts->accepted === $counts->processed) {
			return ExchangeJobService::STATUS_SUCCEEDED;
		}

		if ($counts->accepted === 0) {
			return ExchangeJobService::STATUS_FAILED;
		}

		return ExchangeJobService::STATUS_PARTIAL;

	}//end deliveredStatus()

	/**
	 * Processed and accepted counts of a dispatch the target answered.
	 *
	 * @param array<int, array<string, mixed>> $records The records sent.
	 * @param array<string, mixed>             $outcome The dispatcher's answer.
	 *
	 * @return ExchangeRecordCounts The counts.
	 *
	 * @spec openspec/specs/exchange-jobs/spec.md#requirement-req-003-integriq-asks-the-owning-app-before-a-job-runs-and-fails-closed
	 */
	public function deliveryCounts(array $records, array $outcome): ExchangeRecordCounts {
		// A landed import answers with a count; an export lists the accepted ids.
		return new ExchangeRecordCounts(processed: count($records), accepted: ($outcome['acceptedCount'] ?? count($outcome['accepted'])));

	}//end deliveryCounts()

	/**
	 * The warning for a job that is no longer queued, or null when it is.
	 *
	 * A recurring job (a daily class-roster import) runs again once its last
	 * run ended, whatever that run's outcome, or died: a run still going stops it.
	 *
	 * @param array<string, mixed>    $data The job data.
	 * @param DateTimeImmutable|null $now  The current time; null for the clock.
	 *
	 * @return array{level: string, message: string}|null The job_log entry, or null.
	 *
	 * @spec openspec/specs/exchange-jobs/spec.md#requirement-req-003-integriq-asks-the-owning-app-before-a-job-runs-and-fails-closed
	 * @spec openspec/changes/class-roster-vendor-sources/specs/exchange-jobs/spec.md#requirement-a-class-roster-import-job-may-run-every-day-on-its-own
	 */
	public function notQueued(array $data, ?DateTimeImmutable $now=null): ?array {
		$status = (string)($data['exchangeStatus'] ?? ExchangeJobService::STATUS_QUEUED);
		if ($status === ExchangeJobService::STATUS_QUEUED || $this->abandoned(data: $data, now: $now) === true) {
			return null;
		}

		$ended = in_array($status, ExchangeJobService::TERMINAL, true);
		if ($ended === true && (new ExchangeRecurrence())->recurs(data: $data) === true) {
			return null;
		}

		return [
			'level' => 'WARNING',
			'message' => sprintf('Exchange job is %s, not queued; it did not run again.', $status),
		];

	}//end notQueued()

	/**
	 * Whether a recurring job's earlier run died: still `running` after longer than its daily interval.
	 *
	 * @param array<string,mixed>     $data The job data.
	 * @param DateTimeImmutable|null $now  The current time; null for the clock.
	 *
	 * @return bool True when the earlier run did not finish and the job may run again.
	 *
	 * @spec openspec/specs/exchange-jobs/spec.md#requirement-req-003-integriq-asks-the-owning-app-before-a-job-runs-and-fails-closed
	 */
	public function abandoned(array $data, ?DateTimeImmutable $now=null): bool {
		$started = $this->runningSince(data: $data);
		if ($started === null) {
			return false;
		}

		$now ??= new DateTimeImmutable();

		return ($now->getTimestamp() - $started->getTimestamp()) > ExchangeRecurrence::DAILY_INTERVAL;

	}//end abandoned()

	/**
	 * When a recurring job's current run started, or null for a job that is not running, does not recur or has no readable start.
	 *
	 * @param array<string,mixed> $data The job data.
	 *
	 * @return DateTimeImmutable|null The start of the run.
	 *
	 * @spec openspec/specs/exchange-jobs/spec.md#requirement-req-003-integriq-asks-the-owning-app-before-a-job-runs-and-fails-closed
	 */
	private function runningSince(array $data): ?DateTimeImmutable {
		if ((string)($data['exchangeStatus'] ?? '') !== ExchangeJobService::STATUS_RUNNING) {
			return null;
		}

		if ((new ExchangeRecurrence())->recurs(data: $data) === false) {
			return null;
		}

		try {
			return new DateTimeImmutable((string)($data['startedAt'] ?? ''));
		} catch (Exception) {
			return null;
		}

	}//end runningSince()

	/**
	 * The job data with the run that did not finish recorded as failed.
	 *
	 * @param array<string,mixed> $data The job data of the abandoned run.
	 *
	 * @return array<string,mixed> The data to save before the job runs again.
	 *
	 * @spec openspec/specs/exchange-jobs/spec.md#requirement-req-003-integriq-asks-the-owning-app-before-a-job-runs-and-fails-closed
	 */
	public function recordedAsFailed(array $data): array {
		$data['exchangeStatus'] = ExchangeJobService::STATUS_FAILED;
		$data['exchangeError']  = sprintf('The run that started at %s did not finish.', (string)($data['startedAt'] ?? 'an unknown time'));

		return $data;

	}//end recordedAsFailed()

	/**
	 * The outcome of a job the owning app refused.
	 *
	 * @param array<string,mixed> $data     The job data.
	 * @param array<string,mixed> $decision The gate decision.
	 *
	 * @return ExchangeJobOutcome The refused outcome.
	 *
	 * @spec openspec/specs/exchange-jobs/spec.md#requirement-req-003-integriq-asks-the-owning-app-before-a-job-runs-and-fails-closed
	 */
	public function refusal(array $data, array $decision): ExchangeJobOutcome {
		return new ExchangeJobOutcome(
			status: ExchangeJobService::STATUS_REFUSED,
			message: sprintf('Refused by %s: %s %s', (string)($data['ownerApp'] ?? ''), $decision['code'], $decision['reason'])
		);

	}//end refusal()
}//end class

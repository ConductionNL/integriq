<?php

/**
 * One polling run of the issue-tracker sync over its repositories.
 *
 * @category Service
 * @package  OCA\Integriq\Service\IssueTrackerSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\IssueTrackerSync;

namespace OCA\Integriq\Service\IssueTrackerSync;

use LogicException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * For one repository: fetch the issues changed since its cursor (the first poll backfills the open
 * issues, and the closed ones when the configuration asks), bring each case up to date through the
 * same path as a webhook, then move the cursor to the newest `updated_at` seen. The list comes
 * oldest first, so a run that stops part way keeps a cursor that loses nothing. A dry run plans and
 * logs, and leaves the cursor where it was (REQ-ITS-004, REQ-ITS-008).
 *
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
 */
final class RepositoryPoll {
	/**
	 * Result: the repository was polled.
	 */
	public const POLLED = 'polled';

	/**
	 * Result: the request budget paused the run.
	 */
	public const PAUSED = 'paused';

	/**
	 * Result: the list or a write failed.
	 */
	public const FAILED = 'failed';

	/**
	 * The report fields of a run that fetched nothing.
	 */
	private const NOTHING = ['fetched' => 0, 'outcomes' => []];

	/**
	 * The tracker and the configuration of the current run.
	 *
	 * @var PollScope|null
	 */
	private ?PollScope $current = null;

	/**
	 * The time of the current run, for the cursor of an empty first backfill.
	 *
	 * @var integer
	 */
	private int $now = 0;

	/**
	 * Constructor.
	 *
	 * @param InboundIssueSync    $inbound The inbound sync that writes a case.
	 * @param PollCursors         $cursors The cursor store.
	 * @param LoggerInterface     $logger  The run log.
	 */
	public function __construct(
		private readonly InboundIssueSync $inbound,
		private readonly PollCursors $cursors,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Poll one repository.
	 *
	 * @param PollScope $scope      The tracker and the configuration.
	 * @param string    $repository The repository, owner/name.
	 * @param int       $now        The time of this run (Unix seconds).
	 *
	 * @return array{result: string, fetched: int, outcomes: array<string, int>, cursor: string|null, reason: string|null}
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
	 */
	public function run(PollScope $scope, string $repository, int $now): array {
		$this->current = $scope;
		$this->now     = $now;
		$since = $this->cursors->get(repository: $repository);
		try {
			$issues = $this->fetch(repository: $repository, since: $since);
		} catch (RequestBudgetPaused $paused) {
			$this->logger->warning('Issue-tracker sync paused for '.$repository.': '.$paused->getMessage());
			return array_merge(self::NOTHING, ['result' => self::PAUSED, 'cursor' => $since, 'reason' => $paused->getMessage()]);
		} catch (Throwable $failure) {
			$this->logger->error('Issue-tracker sync could not list '.$repository.' ('.$failure::class.').');
			return array_merge(self::NOTHING, ['result' => self::FAILED, 'cursor' => $since, 'reason' => $failure::class]);
		}

		$applied = $this->applyAll(issues: $issues, since: $since);

		return $this->finish(repository: $repository, applied: ($applied + ['fetched' => count($issues), 'since' => $since]));
	}//end run()

	/**
	 * The issues to apply: changed since the cursor, or the first backfill.
	 *
	 * @param string      $repository The repository, owner/name.
	 * @param string|null $since      The cursor.
	 *
	 * @return list<TrackerIssue>
	 */
	private function fetch(string $repository, ?string $since): array {
		if ($since === null && $this->scope()->config->backfillClosed === true) {
			return $this->scope()->adapter->listAll(repository: $repository);
		}

		return $this->scope()->adapter->listChangedSince(repository: $repository, since: $since);
	}//end fetch()

	/**
	 * Apply the issues in order, stopping at the first that fails.
	 *
	 * @param list<TrackerIssue> $issues The issues, oldest first.
	 * @param string|null        $since  The cursor before this run.
	 *
	 * @return array{outcomes: array<string, int>, newest: string|null, failure: string|null}
	 */
	private function applyAll(array $issues, ?string $since): array {
		$outcomes = [];
		$newest   = $since;
		foreach ($issues as $issue) {
			try {
				$result = $this->applyOne(issue: $issue);
			} catch (Throwable $failure) {
				$this->logger->error('Issue-tracker sync could not write '.$issue->repository.'#'.$issue->number.' ('.$failure::class.').');
				return ['outcomes' => $outcomes, 'newest' => $newest, 'failure' => $failure::class];
			}

			$outcomes[$result] = (($outcomes[$result] ?? 0) + 1);
			$newest = self::later(current: $newest, candidate: $issue->updatedAt);
		}

		return ['outcomes' => $outcomes, 'newest' => $newest, 'failure' => null];
	}//end applyAll()

	/**
	 * Apply one issue; a dry run logs what it would write.
	 *
	 * @param TrackerIssue $issue The issue.
	 *
	 * @return string The outcome's result.
	 */
	private function applyOne(TrackerIssue $issue): string {
		$outcome = $this->inbound->applyIssue(issue: $issue, config: $this->scope()->config);
		if ($outcome->result === InboundOutcome::PLANNED) {
			$case = ($outcome->caseId ?? '(new)');
			$this->logger->info('Issue-tracker sync dry run: '.$issue->repository.'#'.$issue->number.' would be written to case '.$case.'.');
		}

		return $outcome->result;
	}//end applyOne()

	/**
	 * Store the new cursor and build the report.
	 *
	 * @param string               $repository The repository, owner/name.
	 * @param array<string, mixed> $applied    What applyAll returned, with fetched and since.
	 *
	 * @return array{result: string, fetched: int, outcomes: array<string, int>, cursor: string|null, reason: string|null}
	 */
	private function finish(string $repository, array $applied): array {
		$cursor = $this->cursorAfter(applied: $applied);
		if ($cursor !== null && $cursor !== $applied['since']) {
			$this->cursors->set(repository: $repository, cursor: $cursor);
		}

		$report = ['result' => self::POLLED, 'cursor' => $cursor, 'reason' => $applied['failure']];
		if ($applied['failure'] !== null) {
			$report['result'] = self::FAILED;
		}

		return ($report + array_intersect_key($applied, self::NOTHING));
	}//end finish()

	/**
	 * The cursor after this run: unchanged in a dry run; now after an empty, complete first backfill;
	 * else the newest `updated_at` applied.
	 *
	 * @param array<string, mixed> $applied What applyAll returned, with since.
	 *
	 * @return string|null
	 */
	private function cursorAfter(array $applied): ?string {
		if ($this->scope()->config->dryRun === true) {
			return $applied['since'];
		}

		if ($applied['newest'] === null && $applied['failure'] === null) {
			return gmdate('Y-m-d\TH:i:s\Z', $this->now);
		}

		return $applied['newest'];
	}//end cursorAfter()

	/**
	 * The later of two ISO 8601 UTC times.
	 *
	 * @param string|null $current   The time so far.
	 * @param string      $candidate The time to compare.
	 *
	 * @return string
	 */
	private static function later(?string $current, string $candidate): string {
		if ($current === null || strcmp($candidate, $current) > 0) {
			return $candidate;
		}

		return $current;
	}//end later()

	/**
	 * The scope of the current run.
	 *
	 * @return PollScope The scope.
	 *
	 * @throws LogicException When called outside run().
	 */
	private function scope(): PollScope {
		if ($this->current === null) {
			throw new LogicException('RepositoryPoll used outside run().');
		}

		return $this->current;
	}//end scope()
}//end class

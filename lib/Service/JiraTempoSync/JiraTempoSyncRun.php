<?php

/**
 * One run of the Jira and Tempo synchronisation.
 *
 * @category Service
 * @package  OCA\Integriq\Service\JiraTempoSync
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

declare(strict_types=1);

namespace OCA\Integriq\Service\JiraTempoSync;

use Psr\Log\LoggerInterface;

/**
 * Reads Jira and Tempo since their cursors and upserts cases and time entries.
 *
 * Order: the Jira credential is probed first (design D2), then Jira issues, so the
 * worklogs that follow find their case; while Jira refuses, Tempo waits too. Each read
 * advances its cursor only when it read every page and the run is not a dry run.
 * One direction only: nothing is ever written to Jira or Tempo. The log carries
 * counts, never field values.
 *
 * Leave (REQ-JTS-006) follows the worklogs: {@see LeaveSync} re-reads the year of
 * each person with a changed leave booking. The worklog cursor waits for it too.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class JiraTempoSyncRun {
	public const READ_ISSUES   = 'jira-issues';
	public const READ_WORKLOGS = 'tempo-worklogs';

	/**
	 * The endpoint that proves the Jira credential (design D2).
	 */
	public const JIRA_PROBE = '/rest/api/3/myself';

	/**
	 * With the webhook registered, the polled Jira read is the safety net: once a day.
	 */
	public const SAFETY_NET_SECONDS = 86400;

	/**
	 * Constructor.
	 *
	 * @param SyncSettings    $settings Settings and cursors.
	 * @param SourceReader    $reader   Reads Jira and Tempo.
	 * @param ObjectUpserter  $upserter Writes cases and time entries.
	 * @param CaseFollowUps   $followUps Posts comments as case notes and makes watchers follow.
	 * @param LoggerInterface $logger   Logs counts.
	 * @param JiraIssueCases  $cases    Maps a read of issues to their cases.
	 */
	public function __construct(
		private readonly SyncSettings $settings,
		private readonly SourceReader $reader,
		private readonly ObjectUpserter $upserter,
		private readonly CaseFollowUps $followUps,
		private readonly LoggerInterface $logger,
		private readonly JiraIssueCases $cases,
	) {
	}//end __construct()

	/**
	 * Run once.
	 *
	 * @return array<string, mixed> Counts per read, or `['skipped' => reason]`.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function run(): array {
		$settings = $this->settings->settings();
		if ($settings['enabled'] !== true) {
			return ['skipped' => 'disabled'];
		}

		$issues = ['skipped' => 'webhook', 'issueKeys' => []];
		if ($this->pollDue() === true) {
			$issues = $this->syncIssues(settings: $settings);
		}

		$worklogs = $this->worklogs(settings: $settings, issues: $issues);
		unset($issues['issueKeys']);
		$counts = ['dryRun' => ($settings['dryRun'] !== false), self::READ_ISSUES => $issues, self::READ_WORKLOGS => $worklogs];
		$this->logger->info('jira-tempo-sync.run', $counts);

		return $counts;
	}//end run()

	/**
	 * The worklog read of this pass: skipped when Jira refused the credential or
	 * while Tempo's webhooks carry the changes, else read and written.
	 *
	 * @param array<string, mixed> $settings The settings.
	 * @param array<string, mixed> $issues   The issue read's counts and `issueKeys`.
	 *
	 * @return array<string, mixed> Counts, or `['skipped' => reason]`.
	 */
	private function worklogs(array $settings, array $issues): array {
		if (isset($issues['probe']) === true) {
			return ['skipped' => 'jira-refused'];
		}

		if ($this->tempoPollDue() === false) {
			return ['skipped' => 'webhook'];
		}

		return $this->syncWorklogs(settings: $settings, issueKeys: $issues['issueKeys']);
	}//end worklogs()

	/**
	 * Read the changed issues and upsert their cases.
	 *
	 * @param array<string, mixed> $settings The settings.
	 *
	 * @return array<string, mixed> Counts, and `issueKeys` (issue id => key) for the worklogs.
	 */
	private function syncIssues(array $settings): array {
		$refused = $this->jiraRefuses();
		if ($refused !== null) {
			return ['complete' => false, 'probe' => 'refused', 'error' => $refused, 'issueKeys' => []];
		}

		$cursor   = $this->settings->cursor(read: self::READ_ISSUES);
		$read     = $this->readIssues(settings: $settings, cursor: $cursor);
		$followUp = $this->followUps->pass(reader: $this->reader, settings: ['after' => (new SyncCursor())->seenUntil(cursor: $cursor)] + $settings);
		$writable = $this->cases->writable(issues: $read->items);
		$written  = $this->writeCases(settings: $settings, pass: ['issues' => $writable['issues'], 'followUp' => $followUp]);
		$pass     = ['dryRun' => $settings['dryRun'] !== false, 'complete' => $read->complete, 'cursor' => $read->cursor];
		$this->finish(read: self::READ_ISSUES, pass: $pass + ['retry' => self::failedIds(written: $written)]);

		return self::issueCounts(pass: ['read' => $read, 'written' => $written, 'restricted' => $writable['restricted']]) + $followUp->counts();
	}//end syncIssues()

	/**
	 * The issue read's counts: pages, changes per case, restricted issues, results and the issue keys for the worklogs.
	 *
	 * @param array{read: PagedRead, written: array<string, mixed>, restricted: int} $pass The read, the writes and the restricted count.
	 *
	 * @return array<string, mixed> Counts, and `issueKeys`.
	 */
	private static function issueCounts(array $pass): array {
		$written = $pass['written'];
		$counts  = ($pass['read']->counts() + self::tally(changes: $written['changes']) + ['restricted' => $pass['restricted']]);
		$results = ['results' => self::tally(changes: array_values(array_filter($written['results'], 'is_string')))];

		return $counts + $results + ['issueKeys' => $written['keys']];
	}//end issueCounts()

	/**
	 * Read the issues changed since the cursor, with their changelog.
	 *
	 * @param array<string, mixed> $settings The settings.
	 * @param string|null          $cursor   The issue read's cursor.
	 *
	 * @return PagedRead The read.
	 */
	private function readIssues(array $settings, string|null $cursor): PagedRead {
		$jql = (new SyncCursor())->jql(
			cursor: $cursor,
			scope: ['projects' => (array)$settings['projects'], 'timeZone' => (string)$settings['timeZone'], 'retry' => $this->settings->retryIssues()]
		);

		return (new JiraIssuePager(reader: $this->reader))->fetch(jql: $jql, options: ['cursor' => $cursor, 'expand' => 'changelog']);
	}//end readIssues()

	/**
	 * Upsert the case of every writable issue (its result first) and follow up the written ones.
	 *
	 * @param array<string, mixed> $settings The settings.
	 * @param array<string, mixed> $pass     `issues` (the writable issues) and `followUp` (this pass's CaseFollowUpPass).
	 *
	 * @return array<string, mixed> `keys` (issue id => key), `changes` (per case), `results` (per case: the result's change, or null).
	 */
	private function writeCases(array $settings, array $pass): array {
		$written = ['keys' => [], 'changes' => [], 'results' => []];
		foreach ($this->cases->cases(read: ['reader' => $this->reader, 'issues' => $pass['issues']], settings: $settings) as $pair) {
			$withResult           = $this->writeResult(settings: $settings, pair: $pair);
			$written['results'][] = $withResult['result'];
			$written['keys'][(string)($pair['issue']['id'] ?? '')] = (string)($pair['issue']['key'] ?? '');
			$change = $this->write(target: ['dryRun' => ($settings['dryRun'] !== false)] + (array)$settings['cases'], payload: $withResult['case']);
			$written['changes'][] = $change;
			if ($change !== 'failed') {
				$pass['followUp']->written(issue: $pair['issue'], case: $withResult['case']);
			}
		}

		return $written;
	}//end writeCases()

	/**
	 * Upsert a closed issue's result before its case; a failed write drops `case.result`.
	 *
	 * @param array<string, mixed> $settings The settings.
	 * @param array<string, mixed> $pair     The issue, its case and its result (or null).
	 *
	 * @return array{case: array<string, mixed>, result: string|null} The case to write and the result's change (null without a result).
	 */
	private function writeResult(array $settings, array $pair): array {
		$case = $pair['case'];
		if ($pair['result'] === null) {
			return ['case' => $case, 'result' => null];
		}

		$result = $this->write(target: ['dryRun' => ($settings['dryRun'] !== false)] + (array)$settings['results'], payload: $pair['result']);
		if ($result === 'failed') {
			unset($case['result']);
		}

		return ['case' => $case, 'result' => $result];
	}//end writeResult()

	/**
	 * Whether the polled Jira read runs now: always until the webhook is registered
	 * (the first backfill and every dry run), then once a day as the safety net.
	 *
	 * @return bool True when the issues are read in this pass.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	private function pollDue(): bool {
		return self::due(registered: $this->settings->webhookRegistered(), polled: $this->settings->polledAt());
	}//end pollDue()

	/**
	 * Whether the polled Tempo read runs now: every pass until its webhook
	 * subscriptions are registered, then once a day as the safety net.
	 *
	 * @return bool True when the worklogs are read in this pass.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
	 */
	private function tempoPollDue(): bool {
		return self::due(registered: $this->settings->tempoWebhookRegistered(), polled: $this->settings->polledAt(read: self::READ_WORKLOGS));
	}//end tempoPollDue()

	/**
	 * Whether a polled read is due: always without a webhook, else once per safety-net period.
	 *
	 * @param bool     $registered Whether the webhook is registered.
	 * @param int|null $polled     When the last complete poll ended.
	 *
	 * @return bool True when due.
	 */
	private static function due(bool $registered, int|null $polled): bool {
		if ($registered === false || $polled === null) {
			return true;
		}

		return (time() - $polled) >= self::SAFETY_NET_SECONDS;
	}//end due()

	/**
	 * Why the Jira credential is not accepted, or null when it is (design D2).
	 *
	 * An expired Jira token answers `/myself` with 404 and every search with an
	 * empty page, never 401; an empty read must not pass for "nothing changed".
	 *
	 * @return string|null The reason, or null.
	 */
	private function jiraRefuses(): string|null {
		$answer = $this->reader->get(slug: JiraIssuePager::SOURCE, request: ['endpoint' => self::JIRA_PROBE]);
		if ($answer['error'] !== '') {
			return $answer['error'];
		}

		if (is_string($answer['body']['accountId'] ?? null) === false || $answer['body']['accountId'] === '') {
			return 'The Jira credential was not accepted: /myself names no account.';
		}

		return null;
	}//end jiraRefuses()

	/**
	 * Read the changed worklogs and upsert their time entries.
	 *
	 * @param array<string, mixed>  $settings  The settings.
	 * @param array<string, string> $issueKeys Issue id => key, from the issue read.
	 *
	 * @return array<string, mixed> Counts.
	 */
	private function syncWorklogs(array $settings, array $issueKeys): array {
		$dryRun  = ($settings['dryRun'] !== false);
		$pager   = new TempoWorklogPager(reader: $this->reader);
		$read    = $pager->fetch(cursor: $this->settings->cursor(read: self::READ_WORKLOGS));
		$mapped  = (new WorklogEntries(reader: $this->reader))->map(worklogs: $read->items, issueKeys: $issueKeys);
		$changes = $this->writeEntries(target: ['dryRun' => $dryRun] + (array)$settings['timeEntries'], mapped: $mapped);

		$leave = (new LeaveSync(pager: $pager, upserter: $this->upserter))->sync(
			changed: $read->items,
			options: ['target' => (array)$settings['leaveRequests'], 'userMap' => (array)$settings['userMap'], 'dryRun' => $dryRun]
		);
		$finished = ['dryRun' => $dryRun, 'complete' => ($read->complete && $leave['complete']), 'cursor' => $read->cursor];
		$this->finish(read: self::READ_WORKLOGS, pass: $finished);

		return $read->counts() + self::tally(changes: $changes) + ['leave' => $leave];
	}//end syncWorklogs()

	/**
	 * Upsert the time entries of every mapped worklog; an unmappable one is counted.
	 *
	 * @param array<string, mixed>                  $target `{register, schema, dryRun}`.
	 * @param list<list<array<string, mixed>>|null> $mapped The entries per worklog, null when unmappable.
	 *
	 * @return list<string> The changes.
	 */
	private function writeEntries(array $target, array $mapped): array {
		$changes = [];
		foreach ($mapped as $entries) {
			if ($entries === null) {
				$changes[] = 'unmappable';
				continue;
			}

			foreach ($entries as $entry) {
				$changes[] = $this->write(target: $target, payload: $entry);
			}
		}

		return $changes;
	}//end writeEntries()

	/**
	 * Upsert one payload, counting a failure instead of stopping the run.
	 *
	 * @param array<string, mixed> $target  `{register, schema, dryRun}`.
	 * @param array<string, mixed> $payload The payload.
	 *
	 * @return string The change, or `failed`.
	 */
	private function write(array $target, array $payload): string {
		$writer = new TargetWrite(upserter: $this->upserter, logger: $this->logger, event: 'jira-tempo-sync.write.failed');
		return $writer->write(target: $target, payload: $payload);
	}//end write()

	/**
	 * After a read that read every page, outside a dry run: store its cursor
	 * (when it has one) and when this complete poll ended.
	 *
	 * @param string               $read The read.
	 * @param array<string, mixed> $pass `dryRun`, `complete`, `cursor` (string or null) and, for the issue read,
	 *                                   `retry` (the issue ids whose write failed, read again next pass).
	 *
	 * @return void
	 */
	private function finish(string $read, array $pass): void {
		if ($pass['dryRun'] === true || $pass['complete'] === false) {
			return;
		}

		if ($pass['cursor'] !== null) {
			$this->settings->setCursor(read: $read, cursor: (string) $pass['cursor']);
		}

		if (isset($pass['retry']) === true) {
			$this->settings->setRetryIssues(ids: $pass['retry']);
		}

		$this->settings->setPolledAt(time: time(), read: $read);
	}//end finish()

	/**
	 * The ids of the issues whose case write failed; the next pass reads them again.
	 *
	 * @param array<string, mixed> $written `keys` (issue id => key, in write order) and `changes` (per case).
	 *
	 * @return list<string> Issue ids.
	 */
	private static function failedIds(array $written): array {
		$ids    = array_map('strval', array_keys($written['keys']));
		$failed = array_keys(array_filter($written['changes'], static fn (string $change): bool => $change === 'failed'));

		return array_values(array_intersect_key($ids, array_flip($failed)));
	}//end failedIds()

	/**
	 * Count the changes per kind.
	 *
	 * @param list<string> $changes The changes.
	 *
	 * @return array<string, int> Kind => count.
	 */
	private static function tally(array $changes): array {
		$counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'failed' => 0, 'unmappable' => 0];
		foreach ($changes as $change) {
			$counts[$change] = (($counts[$change] ?? 0) + 1);
		}

		return $counts;
	}//end tally()
}//end class

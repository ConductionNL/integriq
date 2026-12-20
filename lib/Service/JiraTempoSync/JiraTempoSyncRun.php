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
use Throwable;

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

		$dryRun   = ($settings['dryRun'] !== false);
		$issues   = ['skipped' => 'webhook', 'issueKeys' => []];
		if ($this->pollDue() === true) {
			$issues = $this->syncIssues(settings: $settings, dryRun: $dryRun);
		}

		$worklogs = ['skipped' => 'jira-refused'];
		if (isset($issues['probe']) === false) {
			$worklogs = ['skipped' => 'webhook'];
		}

		if (isset($issues['probe']) === false && $this->tempoPollDue() === true) {
			$worklogs = $this->syncWorklogs(settings: $settings, dryRun: $dryRun, issueKeys: $issues['issueKeys']);
		}

		unset($issues['issueKeys']);
		$counts = ['dryRun' => $dryRun, self::READ_ISSUES => $issues, self::READ_WORKLOGS => $worklogs];
		$this->logger->info('jira-tempo-sync.run', $counts);

		return $counts;
	}//end run()

	/**
	 * Read the changed issues and upsert their cases.
	 *
	 * @param array<string, mixed> $settings The settings.
	 * @param bool                 $dryRun   Compare only.
	 *
	 * @return array<string, mixed> Counts, and `issueKeys` (issue id => key) for the worklogs.
	 */
	private function syncIssues(array $settings, bool $dryRun): array {
		$refused = $this->jiraRefuses();
		if ($refused !== null) {
			return ['complete' => false, 'probe' => 'refused', 'error' => $refused, 'issueKeys' => []];
		}

		$cursor = $this->settings->cursor(read: self::READ_ISSUES);
		$jql    = (new SyncCursor())->jql(
			cursor: $cursor,
			scope: ['projects' => (array)$settings['projects'], 'timeZone' => (string)$settings['timeZone']]
		);
		$read   = (new JiraIssuePager(reader: $this->reader))->fetch(jql: $jql, options: ['cursor' => $cursor, 'expand' => 'changelog']);

		$keys     = [];
		$changes  = [];
		$results  = [];
		$followUp = $this->followUps->pass(reader: $this->reader, settings: $settings, after: (new SyncCursor())->seenUntil(cursor: $cursor));
		$writable = $this->cases->writable(issues: $read->items);
		foreach ($this->cases->cases(reader: $this->reader, issues: $writable['issues'], settings: $settings) as $pair) {
			$issue     = $pair['issue'];
			$case      = $pair['case'];
			if ($pair['result'] !== null) {
				$results[] = $this->write(target: (array)$settings['results'], payload: $pair['result'], dryRun: $dryRun);
				if (end($results) === 'failed') {
					unset($case['result']);
				}
			}

			$keys[(string)($issue['id'] ?? '')] = (string)($issue['key'] ?? '');
			$change    = $this->write(target: (array)$settings['cases'], payload: $case, dryRun: $dryRun);
			$changes[] = $change;
			if ($change === 'failed') {
				continue;
			}

			$followUp->written(issue: $issue, case: $case);
		}

		$this->advance(read: self::READ_ISSUES, complete: $read->complete, cursor: $read->cursor, dryRun: $dryRun);
		if ($dryRun === false && $read->complete === true) {
			$this->settings->setPolledAt(time: time());
		}

		$counts = ($read->counts() + self::tally(changes: $changes) + ['restricted' => $writable['restricted']]);
		$counts = ($counts + ['results' => self::tally(changes: $results)]);
		return $counts + $followUp->counts() + ['issueKeys' => $keys];
	}//end syncIssues()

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
		$answer = $this->reader->get(slug: JiraIssuePager::SOURCE, endpoint: self::JIRA_PROBE);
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
	 * @param bool                  $dryRun    Compare only.
	 * @param array<string, string> $issueKeys Issue id => key, from the issue read.
	 *
	 * @return array<string, mixed> Counts.
	 */
	private function syncWorklogs(array $settings, bool $dryRun, array $issueKeys): array {
		$cursor = $this->settings->cursor(read: self::READ_WORKLOGS);
		$pager  = new TempoWorklogPager(reader: $this->reader);
		$read   = $pager->fetch(cursor: $cursor);

		$changes = [];
		$mapped  = (new WorklogEntries(reader: $this->reader))->map(worklogs: $read->items, issueKeys: $issueKeys);
		foreach ($mapped as $entries) {
			if ($entries === null) {
				$changes[] = 'unmappable';
				continue;
			}

			foreach ($entries as $entry) {
				$changes[] = $this->write(target: (array)$settings['timeEntries'], payload: $entry, dryRun: $dryRun);
			}
		}

		$leave = (new LeaveSync(pager: $pager, upserter: $this->upserter))->sync(
			changed: $read->items,
			options: ['target' => (array)$settings['leaveRequests'], 'userMap' => (array)$settings['userMap'], 'dryRun' => $dryRun]
		);
		$this->advance(read: self::READ_WORKLOGS, complete: ($read->complete && $leave['complete']), cursor: $read->cursor, dryRun: $dryRun);
		if ($dryRun === false && $read->complete === true && $leave['complete'] === true) {
			$this->settings->setPolledAt(time: time(), read: self::READ_WORKLOGS);
		}

		return $read->counts() + self::tally(changes: $changes) + ['leave' => $leave];
	}//end syncWorklogs()

	/**
	 * Upsert one payload, counting a failure instead of stopping the run.
	 *
	 * @param array<string, mixed> $target  `{register, schema}`.
	 * @param array<string, mixed> $payload The payload.
	 * @param bool                 $dryRun  Compare only.
	 *
	 * @return string The change, or `failed`.
	 */
	private function write(array $target, array $payload, bool $dryRun): string {
		try {
			return $this->upserter->upsert(
				register: (string)($target['register'] ?? ''),
				schema: (string)($target['schema'] ?? ''),
				payload: $payload,
				dryRun: $dryRun
			);
		} catch (Throwable $e) {
			$this->logger->warning('jira-tempo-sync.write.failed', ['exception' => get_class($e)]);
			return 'failed';
		}
	}//end write()

	/**
	 * Store a read's cursor when it read every page, outside a dry run.
	 *
	 * @param string      $read     The read.
	 * @param bool        $complete Whether it read every page.
	 * @param string|null $cursor   The cursor after it.
	 * @param bool        $dryRun   Compare only.
	 *
	 * @return void
	 */
	private function advance(string $read, bool $complete, string|null $cursor, bool $dryRun): void {
		if ($dryRun === true || $complete === false || $cursor === null) {
			return;
		}

		$this->settings->setCursor(read: $read, cursor: $cursor);
	}//end advance()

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

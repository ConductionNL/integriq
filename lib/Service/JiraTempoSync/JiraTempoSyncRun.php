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
 * Leave (REQ-JTS-006) is not part of this run yet: a range's id hangs on its first
 * day, so leave is coalesced over the person's whole year, which is a read of its
 * own (tasks.md 3.1b).
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class JiraTempoSyncRun {
	public const READ_ISSUES   = 'jira-issues';
	public const READ_WORKLOGS = 'tempo-worklogs';

	/**
	 * Issue ids resolved to keys per lookup call.
	 */
	private const KEY_LOOKUP_CHUNK = 100;

	/**
	 * The endpoint that proves the Jira credential (design D2).
	 */
	public const JIRA_PROBE = '/rest/api/3/myself';

	/**
	 * Constructor.
	 *
	 * @param SyncSettings    $settings Settings and cursors.
	 * @param SourceReader    $reader   Reads Jira and Tempo.
	 * @param ObjectUpserter  $upserter Writes cases and time entries.
	 * @param LoggerInterface $logger   Logs counts.
	 */
	public function __construct(
		private readonly SyncSettings $settings,
		private readonly SourceReader $reader,
		private readonly ObjectUpserter $upserter,
		private readonly LoggerInterface $logger,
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
		$issues   = $this->syncIssues(settings: $settings, dryRun: $dryRun);
		$worklogs = ['skipped' => 'jira-refused'];
		if (isset($issues['probe']) === false) {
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
		$jql    = SyncCursor::jql(cursor: $cursor, projects: (array)$settings['projects'], timeZone: (string)$settings['timeZone']);
		$read   = (new JiraIssuePager(reader: $this->reader))->fetch(jql: $jql, fields: [], cursor: $cursor);

		$keys    = [];
		$changes = [];
		foreach ($read->items as $issue) {
			$keys[(string)($issue['id'] ?? '')] = (string)($issue['key'] ?? '');
			$case = JiraIssueCaseMapper::caseFor(
				issue: $issue,
				site: (string)$settings['site'],
				caseType: (string)$settings['caseType'],
				userMap: (array)$settings['userMap']
			);
			$changes[] = $this->write(target: (array)$settings['cases'], payload: $case, dryRun: $dryRun);
		}

		$this->advance(read: self::READ_ISSUES, paged: $read, dryRun: $dryRun);

		return $read->counts() + self::tally(changes: $changes) + ['issueKeys' => $keys];
	}//end syncIssues()

	/**
	 * Why the Jira credential is not accepted, or null when it is (design D2).
	 *
	 * An expired Jira token answers `/myself` with 404 and every search with an
	 * empty page, never 401; an empty read must not pass for "nothing changed".
	 *
	 * @return string|null The reason, or null.
	 */
	private function jiraRefuses(): ?string {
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
		$read   = (new TempoWorklogPager(reader: $this->reader))->fetch(cursor: $cursor);

		$issueKeys = $this->withMissingKeys(worklogs: $read->items, issueKeys: $issueKeys);
		$caseIndex = [];
		foreach ($issueKeys as $id => $key) {
			$caseIndex[$key] = JiraIds::uuid(kind: JiraIssueCaseMapper::CASE_KIND, ident: (string)$id);
		}

		$changes = [];
		foreach ($read->items as $worklog) {
			try {
				$entries = TempoWorklogMapper::entries(worklog: $worklog, issueKeys: $issueKeys, caseIndex: $caseIndex);
			} catch (Throwable) {
				$changes[] = 'unmappable';
				continue;
			}

			foreach ($entries as $entry) {
				$changes[] = $this->write(target: (array)$settings['timeEntries'], payload: $entry, dryRun: $dryRun);
			}
		}

		$this->advance(read: self::READ_WORKLOGS, paged: $read, dryRun: $dryRun);

		return $read->counts() + self::tally(changes: $changes);
	}//end syncWorklogs()

	/**
	 * Resolve the keys of the issues the worklogs book on that the issue read did not see.
	 *
	 * @param list<array<string, mixed>> $worklogs  The worklogs.
	 * @param array<string, string>      $issueKeys Issue id => key known so far.
	 *
	 * @return array<string, string> Issue id => key.
	 */
	private function withMissingKeys(array $worklogs, array $issueKeys): array {
		$missing = [];
		foreach ($worklogs as $worklog) {
			$id = (string)($worklog['issue']['id'] ?? '');
			if (preg_match('/^\d+$/', $id) === 1 && isset($issueKeys[$id]) === false) {
				$missing[$id] = $id;
			}
		}

		$pager = new JiraIssuePager(reader: $this->reader);
		foreach (array_chunk(array_values($missing), self::KEY_LOOKUP_CHUNK) as $chunk) {
			$read = $pager->fetch(jql: 'id in (' . implode(', ', $chunk) . ')', fields: ['key'], cursor: null);
			foreach ($read->items as $issue) {
				$issueKeys[(string)($issue['id'] ?? '')] = (string)($issue['key'] ?? '');
			}
		}

		return $issueKeys;
	}//end withMissingKeys()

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
	 * @param string    $read   The read.
	 * @param PagedRead $paged  What it read.
	 * @param bool      $dryRun Compare only.
	 *
	 * @return void
	 */
	private function advance(string $read, PagedRead $paged, bool $dryRun): void {
		if ($dryRun === true || $paged->complete === false || $paged->cursor === null) {
			return;
		}

		$this->settings->setCursor(read: $read, cursor: $paged->cursor);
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

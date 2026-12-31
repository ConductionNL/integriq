<?php

/**
 * What the issue-tracker sync did lately, for its admin screen.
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

use OCA\Integriq\Kernel\AppIdentity;
use OCP\IAppConfig;

/**
 * The last poll run with its counts per repository, the latest conflicts and the logins no user
 * maps, in one lazy app-config entry. The conflicts themselves stay on the case's audit trail;
 * this keeps the latest few so the admin screen can show them without reading every case.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
 */
final class IssueSyncJournal {
	/**
	 * The app-config key of the journal.
	 */
	public const APP_CONFIG_KEY = 'issue_tracker_sync_journal';

	/**
	 * How many conflicts and unmapped logins the journal keeps.
	 */
	public const KEEP = 20;

	/**
	 * Constructor.
	 *
	 * @param IAppConfig $appConfig The app config holding the journal.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
	 */
	public function __construct(
		private readonly IAppConfig $appConfig,
	) {
	}//end __construct()

	/**
	 * Record a finished poll run: per repository its result and the count of each outcome.
	 *
	 * @param array<string, array<string, mixed>> $report The poller's report, keyed by repository.
	 * @param boolean                             $dryRun Whether the run was a dry run.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
	 */
	public function recordRun(array $report, bool $dryRun): void {
		$journal = $this->read();
		$journal['lastRun'] = ['at' => self::now(), 'dryRun' => $dryRun, 'repositories' => array_map(self::runLine(...), $report)];
		$this->write(journal: $journal);
	}//end recordRun()

	/**
	 * Record a conflict the case lost or won, newest first.
	 *
	 * @param string               $caseId   The case.
	 * @param array<string, mixed> $conflict The conflict entry (field, case, issue, lost).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
	 */
	public function recordConflict(string $caseId, array $conflict): void {
		$journal = $this->read();
		array_unshift($journal['conflicts'], ['caseId' => $caseId, 'at' => self::now()] + $conflict);
		$journal['conflicts'] = array_slice($journal['conflicts'], 0, self::KEEP);
		$this->write(journal: $journal);
	}//end recordConflict()

	/**
	 * Record logins no user maps, each once with the time it was last seen, newest first.
	 *
	 * @param list<string> $logins The unmapped logins.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
	 */
	public function recordUnmapped(array $logins): void {
		if ($logins === []) {
			return;
		}

		$journal = $this->read();
		$seen    = array_fill_keys(array_map('strval', $logins), self::now());
		$journal['unmapped'] = array_slice(($seen + $journal['unmapped']), 0, self::KEEP, true);
		$this->write(journal: $journal);
	}//end recordUnmapped()

	/**
	 * The journal: lastRun (null before the first run), conflicts and unmapped (login to time).
	 *
	 * @return array{lastRun: array<string, mixed>|null, conflicts: list<array<string, mixed>>, unmapped: array<string, string>}
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
	 */
	public function read(): array {
		$decoded = json_decode($this->appConfig->getValueString(AppIdentity::APP_ID, self::APP_CONFIG_KEY, '{}', lazy: true), true);
		$decoded = (array) $decoded;

		return [
			'lastRun' => self::arrayOrNull(value: ($decoded['lastRun'] ?? null)),
			'conflicts' => array_values(array_filter((array) ($decoded['conflicts'] ?? []), 'is_array')),
			'unmapped' => array_filter((array) ($decoded['unmapped'] ?? []), 'is_string'),
		];
	}//end read()

	/**
	 * One repository's line of a run: its result, how many issues were fetched, the outcome
	 * counts, and why it stopped when it did.
	 *
	 * @param array<string, mixed> $line The poller's line.
	 *
	 * @return array<string, mixed>
	 */
	private static function runLine(array $line): array {
		return [
			'result' => (string) ($line['result'] ?? ''),
			'fetched' => (int) ($line['fetched'] ?? 0),
			'outcomes' => (array) ($line['outcomes'] ?? []),
			'reason' => $line['reason'] ?? null,
		];
	}//end runLine()

	/**
	 * Store the journal.
	 *
	 * @param array<string, mixed> $journal The journal.
	 *
	 * @return void
	 */
	private function write(array $journal): void {
		$this->appConfig->setValueString(AppIdentity::APP_ID, self::APP_CONFIG_KEY, (string) json_encode($journal), lazy: true);
	}//end write()

	/**
	 * An array, or null for anything else.
	 *
	 * @param mixed $value The value.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function arrayOrNull(mixed $value): ?array {
		if (is_array($value) === false) {
			return null;
		}

		return $value;
	}//end arrayOrNull()

	/**
	 * The current time in UTC, ISO 8601.
	 *
	 * @return string
	 */
	private static function now(): string {
		return gmdate('Y-m-d\TH:i:s\Z');
	}//end now()
}//end class

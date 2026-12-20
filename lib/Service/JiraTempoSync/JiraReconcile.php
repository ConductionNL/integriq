<?php

/**
 * Marks the cases whose Jira issue is gone, never deleting them.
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
 * The weekly reconcile (design D5): Jira has no delete feed.
 *
 * Lists every issue id of the configured projects, and gives a synced case of
 * those projects whose issue is not listed the tracker status `removed-in-jira`.
 * The case keeps all its data. It refuses to mark anything when the Jira
 * credential is refused, the listing is incomplete, no projects are configured
 * (an unbounded JQL is refused by Jira and would read as "everything is gone"),
 * or Jira lists no issue at all while cases exist.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class JiraReconcile {
	/**
	 * The tracker status of a case whose issue is gone.
	 */
	public const REMOVED = 'removed-in-jira';

	/**
	 * The case field holding the tracker status.
	 */
	public const STATUS_FIELD = 'trackerStatus';

	/**
	 * Constructor.
	 *
	 * @param SyncSettings    $settings Settings.
	 * @param SourceReader    $reader   Reads Jira.
	 * @param CaseIndex       $cases    Lists the synced cases.
	 * @param ObjectUpserter  $upserter Writes the mark.
	 * @param LoggerInterface $logger   Logs counts.
	 */
	public function __construct(
		private readonly SyncSettings $settings,
		private readonly SourceReader $reader,
		private readonly CaseIndex $cases,
		private readonly ObjectUpserter $upserter,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Reconcile once.
	 *
	 * @return array<string, mixed> Counts, or `['skipped' => reason]`.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function run(): array {
		$settings = $this->settings->settings();
		$projects = array_values(
			array_filter((array)$settings['projects'], static fn ($key): bool => preg_match('/^[A-Z][A-Z0-9_]*$/', (string)$key) === 1)
		);
		$counts   = $this->reconcile(settings: $settings, projects: $projects);
		$this->logger->info('jira-tempo-sync.reconcile', $counts);

		return $counts;
	}//end run()

	/**
	 * Reconcile the cases of the configured projects.
	 *
	 * @param array<string, mixed> $settings The settings.
	 * @param list<string>         $projects The project keys.
	 *
	 * @return array<string, mixed> Counts, or `['skipped' => reason]`.
	 */
	private function reconcile(array $settings, array $projects): array {
		$refused = self::refused(settings: $settings, projects: $projects);
		if ($refused !== '') {
			return ['skipped' => $refused];
		}

		$listed = $this->listedCaseIds(projects: $projects);
		if ($listed === null) {
			return ['skipped' => 'jira-unreadable'];
		}

		$cases = $this->storedCases(settings: $settings);
		if ($listed === [] && $cases !== []) {
			return ['skipped' => 'jira-empty'];
		}

		return $this->markGone(cases: $cases, scope: ['listed' => $listed, 'projects' => $projects, 'settings' => $settings]);
	}//end reconcile()

	/**
	 * Why the reconcile does not run, or '' when it does.
	 *
	 * @param array<string, mixed> $settings The settings.
	 * @param list<string>         $projects The project keys.
	 *
	 * @return string `disabled`, `no-projects` or ''.
	 */
	private static function refused(array $settings, array $projects): string {
		if ($settings['enabled'] !== true) {
			return 'disabled';
		}

		if ($projects === []) {
			return 'no-projects';
		}

		return '';
	}//end refused()

	/**
	 * The stored cases of the configured case type.
	 *
	 * @param array<string, mixed> $settings The settings.
	 *
	 * @return list<array<string, mixed>> The cases.
	 */
	private function storedCases(array $settings): array {
		$target = (array)$settings['cases'];

		return $this->cases->cases(
			register: (string)($target['register'] ?? ''),
			schema: (string)($target['schema'] ?? ''),
			caseType: (string)$settings['caseType']
		);
	}//end storedCases()

	/**
	 * Mark every case whose issue is gone, and count.
	 *
	 * @param list<array<string, mixed>>                                                                      $cases The stored cases.
	 * @param array{listed: array<string, true>, projects: list<string>, settings: array<string, mixed>} $scope The listed case uuids,
	 *                                                                                                        the project keys and the settings.
	 *
	 * @return array<string, int> The counts.
	 */
	private function markGone(array $cases, array $scope): array {
		$target = ['dryRun' => ($scope['settings']['dryRun'] !== false)] + (array)$scope['settings']['cases'];
		$counts = ['listed' => count($scope['listed']), 'cases' => count($cases), 'marked' => 0, 'failed' => 0];
		foreach ($cases as $case) {
			if (self::gone(case: $case, scope: $scope) === true) {
				$counts[$this->mark(target: $target, case: $case)]++;
			}
		}

		return $counts;
	}//end markGone()

	/**
	 * Give one case the removed status.
	 *
	 * @param array<string, mixed> $target `{register, schema, dryRun}`.
	 * @param array<string, mixed> $case   The case.
	 *
	 * @return string `marked` or `failed`.
	 */
	private function mark(array $target, array $case): string {
		$payload = (new RemovedInJiraMark())->payload(case: $case);
		try {
			$this->upserter->upsert(
				register: (string)($target['register'] ?? ''),
				schema: (string)($target['schema'] ?? ''),
				payload: $payload,
				dryRun: $target['dryRun']
			);
		} catch (Throwable) {
			return 'failed';
		}

		return 'marked';
	}//end mark()

	/**
	 * The case uuids of every issue Jira lists for the projects, or null when the listing failed.
	 *
	 * @param list<string> $projects The project keys.
	 *
	 * @return array<string, true>|null Case uuid => true.
	 */
	private function listedCaseIds(array $projects): array|null {
		if ($this->jiraAnswers() === false) {
			return null;
		}

		$read = (new JiraIssuePager(reader: $this->reader, maxPages: 1000))->fetch(
			jql: 'project in (' . implode(', ', $projects) . ') ORDER BY created ASC',
			options: ['fields' => ['key']]
		);
		if ($read->complete === false) {
			return null;
		}

		return self::caseIds(issues: $read->items);
	}//end listedCaseIds()

	/**
	 * The case uuids of issues, as a set.
	 *
	 * @param list<array<string, mixed>> $issues The issues.
	 *
	 * @return array<string, true> Case uuid => true.
	 */
	private static function caseIds(array $issues): array {
		$ids = new JiraIds();
		$listed = array_map(
			static fn (array $issue): string => $ids->uuid(kind: JiraIssueCaseMapper::CASE_KIND, ident: (string)($issue['id'] ?? '')),
			$issues
		);

		return array_fill_keys($listed, true);
	}//end caseIds()

	/**
	 * Whether the Jira probe answers with the account (an expired token answers otherwise).
	 *
	 * @return bool True when Jira can be read.
	 */
	private function jiraAnswers(): bool {
		$probe = $this->reader->get(slug: JiraIssuePager::SOURCE, endpoint: JiraTempoSyncRun::JIRA_PROBE);

		return $probe['error'] === '' && is_string($probe['body']['accountId'] ?? null) === true;
	}//end jiraAnswers()

	/**
	 * Whether a case belongs to the projects, is not yet marked, and its issue is not listed.
	 *
	 * @param array<string, mixed>                                          $case  The case.
	 * @param array{listed: array<string, true>, projects: list<string>} $scope The listed case uuids and the project keys.
	 *
	 * @return bool Gone.
	 */
	private static function gone(array $case, array $scope): bool {
		$values = array_column((array)($case['properties'] ?? []), 'value', 'name');
		$key    = (string)($values['externeSleutel'] ?? '');
		$listed = isset($scope['listed'][(string)($case['id'] ?? '')]);
		if ($listed === true || self::inProjects(key: $key, projects: $scope['projects']) === false) {
			return false;
		}

		return ($values[self::STATUS_FIELD] ?? null) !== self::REMOVED;
	}//end gone()

	/**
	 * Whether a Jira key belongs to one of the projects.
	 *
	 * @param string       $key      The Jira key.
	 * @param list<string> $projects The project keys.
	 *
	 * @return bool True when it does.
	 */
	private static function inProjects(string $key, array $projects): bool {
		if ($key === '') {
			return false;
		}

		return in_array(substr($key, 0, (int)strrpos($key, '-')), $projects, true);
	}//end inProjects()
}//end class

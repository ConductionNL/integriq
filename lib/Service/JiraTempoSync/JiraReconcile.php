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
		if ($settings['enabled'] !== true) {
			return ['skipped' => 'disabled'];
		}

		if ($projects === []) {
			return ['skipped' => 'no-projects'];
		}

		$listed = $this->listedCaseIds(projects: $projects);
		if ($listed === null) {
			return ['skipped' => 'jira-unreadable'];
		}

		$target = (array)$settings['cases'];
		$cases  = $this->cases->cases(
			register: (string)($target['register'] ?? ''),
			schema: (string)($target['schema'] ?? ''),
			caseType: (string)$settings['caseType']
		);
		if ($listed === [] && $cases !== []) {
			return ['skipped' => 'jira-empty'];
		}

		$counts = ['listed' => count($listed), 'cases' => count($cases), 'marked' => 0, 'failed' => 0];
		foreach ($cases as $case) {
			if (self::gone(case: $case, listed: $listed, projects: $projects) === false) {
				continue;
			}

			$counts[$this->mark(target: $target, case: $case, dryRun: ($settings['dryRun'] !== false))]++;
		}

		return $counts;
	}//end reconcile()

	/**
	 * Give one case the removed status.
	 *
	 * @param array<string, mixed> $target `{register, schema}`.
	 * @param array<string, mixed> $case   The case.
	 * @param bool                 $dryRun Count only.
	 *
	 * @return string `marked` or `failed`.
	 */
	private function mark(array $target, array $case, bool $dryRun): string {
		$payload = [
			'@self'      => ['id' => (string)$case['id']],
			'properties' => self::marked(properties: (array)($case['properties'] ?? [])),
		];
		try {
			$this->upserter->upsert(
				register: (string)($target['register'] ?? ''),
				schema: (string)($target['schema'] ?? ''),
				payload: $payload,
				dryRun: $dryRun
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
	private function listedCaseIds(array $projects): ?array {
		$probe = $this->reader->get(slug: JiraIssuePager::SOURCE, endpoint: JiraTempoSyncRun::JIRA_PROBE);
		if ($probe['error'] !== '' || is_string($probe['body']['accountId'] ?? null) === false) {
			return null;
		}

		$read = (new JiraIssuePager(reader: $this->reader, maxPages: 1000))->fetch(
			jql: 'project in (' . implode(', ', $projects) . ') ORDER BY created ASC',
			fields: ['key'],
			cursor: null
		);
		if ($read->complete === false) {
			return null;
		}

		$ids = [];
		foreach ($read->items as $issue) {
			$ids[(new JiraIds())->uuid(kind: JiraIssueCaseMapper::CASE_KIND, ident: (string)($issue['id'] ?? ''))] = true;
		}

		return $ids;
	}//end listedCaseIds()

	/**
	 * Whether a case belongs to the projects, is not yet marked, and its issue is not listed.
	 *
	 * @param array<string, mixed> $case     The case.
	 * @param array<string, true>  $listed   The listed case uuids.
	 * @param list<string>         $projects The project keys.
	 *
	 * @return bool Gone.
	 */
	private static function gone(array $case, array $listed, array $projects): bool {
		$values = array_column((array)($case['properties'] ?? []), 'value', 'name');
		$key    = (string)($values['externeSleutel'] ?? '');
		$prefix = substr($key, 0, (int)strrpos($key, '-'));
		if ($key === '' || in_array($prefix, $projects, true) === false || isset($listed[(string)($case['id'] ?? '')]) === true) {
			return false;
		}

		return ($values[self::STATUS_FIELD] ?? null) !== self::REMOVED;
	}//end gone()

	/**
	 * The properties with the tracker status set to removed.
	 *
	 * @param list<array<string, mixed>> $properties The stored properties.
	 *
	 * @return list<array<string, mixed>> The marked properties.
	 */
	private static function marked(array $properties): array {
		foreach ($properties as $index => $property) {
			if (($property['name'] ?? null) === self::STATUS_FIELD) {
				$properties[$index]['value'] = self::REMOVED;
				return array_values($properties);
			}
		}

		$properties[] = ['name' => self::STATUS_FIELD, 'value' => self::REMOVED];
		return array_values($properties);
	}//end marked()
}//end class

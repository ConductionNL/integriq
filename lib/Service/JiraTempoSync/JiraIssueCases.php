<?php

/**
 * The cases of one read of Jira issues, in write order.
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

/**
 * Maps one read of Jira issues to their dossiq cases: the polled pass and a
 * webhook re-read share it, so both write the same case for the same issue.
 *
 * It reads the status categories once for the read (`JiraStatusCategories`),
 * maps each issue (`JiraIssueCaseMapper`, with its status and history from
 * `JiraCaseStatus`) and adds its parent and linked cases (`JiraCaseRelations`),
 * parents first, counting every case of the read as written in the same pass.
 * With the setting `caseTypes` = `split` each case and result moves to the case
 * type its Jira issue type routes to (`JiraCaseSplit`).
 * A closed issue also gets its result (`JiraCaseResult`), which the caller
 * writes before the case; the case names it as `result`.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-a-case-names-its-parent-and-linked-cases-req-jts-013
 */
final class JiraIssueCases {

	/**
	 * The state of the read being mapped: mapper, split, route flag and pending case ids.
	 *
	 * @var array{mapper: JiraIssueCaseMapper, split: JiraCaseSplit, route: bool, pending: array<string, true>}
	 */
	private array $scope;

	/**
	 * Constructor.
	 *
	 * @param JiraCaseRelations $relations Adds the parent and linked cases that exist.
	 */
	public function __construct(
		private readonly JiraCaseRelations $relations,
	) {
	}//end __construct()

	/**
	 * The issues of a read the sync may write, and how many restricted ones it holds back.
	 *
	 * @param list<array<string, mixed>> $issues The issues of one read.
	 *
	 * @return array{issues: list<array<string, mixed>>, restricted: int} The writable issues and the restricted count.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-restricted-jira-issues-are-held-back-req-jts-017
	 */
	public function writable(array $issues): array {
		return (new JiraRestriction())->split(issues: $issues);
	}//end writable()

	/**
	 * The issue and its case, parents first.
	 *
	 * @param array<string, mixed> $read     `reader` (the SourceReader that reads the status categories) and
	 *                                       `issues` (the issues of one read).
	 * @param array<string, mixed> $settings The sync settings (`site`, `caseType`, `userMap`, `caseTypes`).
	 *
	 * @return list<array{issue: array<string, mixed>, case: array<string, mixed>, result: array<string, mixed>|null}> The cases.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-a-case-names-its-parent-and-linked-cases-req-jts-013
	 */
	public function cases(array $read, array $settings): array {
		$issues = (array) ($read['issues'] ?? []);
		if ($issues === []) {
			return [];
		}

		$categories  = (new JiraStatusCategories())->read(reader: $read['reader']);
		$split       = new JiraCaseSplit();
		$this->scope = [
			'mapper'  => self::mapper(settings: $settings, categories: $categories),
			'split'   => $split,
			'route'   => $split->enabled(settings: $settings),
			'pending' => self::pending(issues: $issues),
		];

		return array_values(array_map(fn (array $issue): array => $this->pair(issue: $issue), $this->relations->parentsFirst(issues: $issues)));
	}//end cases()

	/**
	 * The mapper for one read.
	 *
	 * @param array<string, mixed>  $settings   The sync settings (`site`, `caseType`, `userMap`).
	 * @param array<string, string> $categories Jira status id => status category key.
	 *
	 * @return JiraIssueCaseMapper The mapper.
	 */
	private static function mapper(array $settings, array $categories): JiraIssueCaseMapper {
		return new JiraIssueCaseMapper(
			userMap: (array) ($settings['userMap'] ?? []),
			site: (string) ($settings['site'] ?? ''),
			caseType: (string) ($settings['caseType'] ?? ''),
			categories: $categories
		);
	}//end mapper()

	/**
	 * The case ids of a read, every one counted as written in the same pass.
	 *
	 * @param list<array<string, mixed>> $issues The issues of one read.
	 *
	 * @return array<string, true> Case uuid => true.
	 */
	private static function pending(array $issues): array {
		$pending = [];
		foreach ($issues as $issue) {
			$pending[(new JiraIds())->uuid(kind: JiraIssueCaseMapper::CASE_KIND, ident: (string) ($issue['id'] ?? ''))] = true;
		}

		return $pending;
	}//end pending()

	/**
	 * One issue with its case and, for a closed issue, its result.
	 *
	 * @param array<string, mixed> $issue The Jira issue.
	 *
	 * @return array{issue: array<string, mixed>, case: array<string, mixed>, result: array<string, mixed>|null} The pair.
	 */
	private function pair(array $issue): array {
		$case = $this->scope['mapper']->caseFor(issue: $issue);
		if ($this->scope['route'] === true) {
			$case = $this->scope['split']->route(case: $case, issue: $issue);
		}

		$case   = $this->relations->add(pair: ['case' => $case, 'issue' => $issue], pending: $this->scope['pending']);
		$result = $this->resultFor(issue: $issue, caseId: (string) $case['@self']['id']);
		if ($result !== null) {
			$case['result'] = $result['@self']['id'];
		}

		return ['issue' => $issue, 'case' => $case, 'result' => $result];
	}//end pair()

	/**
	 * The result of a closed issue, routed with its case; null for an open one.
	 *
	 * @param array<string, mixed> $issue  The Jira issue.
	 * @param string               $caseId The uuid of its case.
	 *
	 * @return array<string, mixed>|null The result.
	 */
	private function resultFor(array $issue, string $caseId): array|null {
		$result = (new JiraCaseResult())->resultFor(issue: $issue, caseId: $caseId);
		if ($result === null || $this->scope['route'] === false) {
			return $result;
		}

		return $this->scope['split']->result(result: $result, issue: $issue);
	}//end resultFor()
}//end class

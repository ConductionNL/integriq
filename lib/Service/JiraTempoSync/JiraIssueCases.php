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
	 * @param SourceReader               $reader   Reads the status categories.
	 * @param list<array<string, mixed>> $issues   The issues of one read.
	 * @param array<string, mixed>       $settings The sync settings (`site`, `caseType`, `userMap`, `caseTypes`).
	 *
	 * @return list<array{issue: array<string, mixed>, case: array<string, mixed>, result: array<string, mixed>|null}> The cases.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-a-case-names-its-parent-and-linked-cases-req-jts-013
	 */
	public function cases(SourceReader $reader, array $issues, array $settings): array {
		if ($issues === []) {
			return [];
		}

		$categories = (new JiraStatusCategories())->read(reader: $reader);
		$pending    = [];
		foreach ($issues as $issue) {
			$pending[(new JiraIds())->uuid(kind: JiraIssueCaseMapper::CASE_KIND, ident: (string) ($issue['id'] ?? ''))] = true;
		}

		$split = new JiraCaseSplit();
		$route = $split->enabled(settings: $settings);
		$pairs  = [];
		$mapper = new JiraIssueCaseMapper(
			userMap: (array) ($settings['userMap'] ?? []),
			site: (string) ($settings['site'] ?? ''),
			caseType: (string) ($settings['caseType'] ?? ''),
			categories: $categories
		);
		foreach ($this->relations->parentsFirst(issues: $issues) as $issue) {
			$case    = $mapper->caseFor(issue: $issue);
			if ($route === true) {
				$case = $split->route(case: $case, issue: $issue);
			}

			$case   = $this->relations->add(case: $case, issue: $issue, pending: $pending);
			$result = (new JiraCaseResult())->resultFor(issue: $issue, caseId: (string) $case['@self']['id']);
			if ($result !== null && $route === true) {
				$result = $split->result(result: $result, issue: $issue);
			}

			if ($result !== null) {
				$case['result'] = $result['@self']['id'];
			}

			$pairs[] = ['issue' => $issue, 'case' => $case, 'result' => $result];
		}

		return $pairs;
	}//end cases()
}//end class

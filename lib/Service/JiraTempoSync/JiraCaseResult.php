<?php

/**
 * The result of a closed Jira issue, for its dossiq case.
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
 * A port of the importer's `case_result()` (jira-migration `importer/pipelines/cases.py`).
 *
 * A closed issue (status category `done`) gets a result object of the Issue
 * package's result types: "Geen actie nodig" when the Jira "Won't fix" field
 * holds a reason or the status is Afgewezen / Rejected, else "Opgelost". The
 * reason, or else `Jira: <resolution>`, is its description. Its id is
 * `jira:result:<issue id>`, the importer's, so both converge on one object; it
 * is written before its case, which then names it as `result`.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-a-closed-issue-gives-its-case-a-result-req-jts-014
 */
final class JiraCaseResult {

	/**
	 * The id kind of a result.
	 */
	public const RESULT_KIND = 'result';

	/**
	 * The package's result types (`resultTypes` in case-type.json).
	 *
	 * @var array<string, string>
	 */
	public const RESULT_TYPES = [
		'Opgelost'         => '24e20c33-52fe-5ba4-84eb-bc4f03f8318e',
		'Geen actie nodig' => 'e4f1900d-9723-552e-a940-679285093d04',
	];

	/**
	 * Jira statuses that close an issue as rejected.
	 *
	 * @var list<string>
	 */
	public const REJECTED_STATUSES = ['afgewezen', 'rejected'];

	/**
	 * Jira's "Won't fix" field: the reason an issue was closed without work.
	 */
	public const WONT_FIX_FIELD = 'customfield_10071';

	/**
	 * The result of a closed issue, or null while it is open.
	 *
	 * @param array<string, mixed> $issue  The Jira issue.
	 * @param string               $caseId The case uuid.
	 *
	 * @return array<string, mixed>|null The result object.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-a-closed-issue-gives-its-case-a-result-req-jts-014
	 */
	public function resultFor(array $issue, string $caseId): array|null {
		$fields = (array) ($issue['fields'] ?? []);
		if (($fields['status']['statusCategory']['key'] ?? null) !== 'done') {
			return null;
		}

		$reason = $this->reason(fields: $fields);
		$name   = $this->name(fields: $fields, reason: $reason);
		$result = ['@self' => ['id' => $this->resultId(issue: $issue)], 'case' => $caseId, 'name' => $name, 'resultType' => self::RESULT_TYPES[$name]];

		$description = $this->description(fields: $fields, reason: $reason);
		if ($description !== '') {
			$result['description'] = $description;
		}

		return $result;
	}//end resultFor()

	/**
	 * The deterministic id of an issue's result.
	 *
	 * @param array<string, mixed> $issue The Jira issue.
	 *
	 * @return string The uuid.
	 */
	private function resultId(array $issue): string {
		return (new JiraIds())->uuid(kind: self::RESULT_KIND, ident: (string) ($issue['id'] ?? ''));
	}//end resultId()

	/**
	 * The Won't fix text as Markdown, or empty.
	 *
	 * @param array<string, mixed> $fields The issue fields.
	 *
	 * @return string The reason.
	 */
	private function reason(array $fields): string {
		if (empty($fields[self::WONT_FIX_FIELD]) === true) {
			return '';
		}

		return trim((new AdfMarkdown())->markdown(node: $fields[self::WONT_FIX_FIELD]));
	}//end reason()

	/**
	 * The result name: no action needed when a reason is given or the status rejects, else solved.
	 *
	 * @param array<string, mixed> $fields The issue fields.
	 * @param string               $reason The Won't fix text.
	 *
	 * @return string The name.
	 */
	private function name(array $fields, string $reason): string {
		$rejected = in_array(strtolower(trim((string) ($fields['status']['name'] ?? ''))), self::REJECTED_STATUSES, true);
		if ($reason !== '' || $rejected === true) {
			return 'Geen actie nodig';
		}

		return 'Opgelost';
	}//end name()

	/**
	 * The result description: the reason, else the Jira resolution.
	 *
	 * @param array<string, mixed> $fields The issue fields.
	 * @param string               $reason The Won't fix text.
	 *
	 * @return string The description, or empty.
	 */
	private function description(array $fields, string $reason): string {
		$resolution = ($fields['resolution']['name'] ?? null);
		if ($reason !== '' || is_string($resolution) === false || $resolution === '') {
			return $reason;
		}

		return 'Jira: ' . $resolution;
	}//end description()
}//end class

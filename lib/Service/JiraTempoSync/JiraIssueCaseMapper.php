<?php

/**
 * Jira issue to dossiq Issue case (package conduction-issues).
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
 * One Jira Cloud issue (REST v3 shape) as a dossiq Issue case.
 *
 * The case id is `jira:case:<issue id>`, the id the importer's cases pipeline
 * (jira-migration `importer/pipelines/cases.py`) gives the same case, so the
 * historical load and the live sync converge on one object; the planniq task of
 * the issue keeps `jira:issue:<issue id>`. The Jira key is the case's
 * `identifier` in the create call itself: dossiq freezes the case number once
 * issued and a case cannot be deleted, so a case created without it keeps a
 * generated number for good. Labels, components, the status, the resolution and
 * the real values of Security, Quality, Bron and WBSO are native tags
 * (`JiraCaseTags`), as are the case dates; the publication state is written on
 * create and then owned by publishing (`KEPT_ON_UPDATE`). The package status
 * and, from the changelog, the status history come from `JiraCaseStatus`.
 * Users resolve as the importer's `map_user()` does.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
 */
final class JiraIssueCaseMapper {

	/**
	 * The id kind of a dossiq case made from a Jira issue.
	 */
	public const CASE_KIND = 'case';

	/**
	 * The publication state a new case starts in (integriq case-publish-to-github).
	 *
	 * @var string
	 */
	public const NOT_YET = 'nog-niet';

	/**
	 * What publishing owns once the case exists: the sync writes it on create
	 * and keeps the stored value on every update (see KeptFields).
	 *
	 * @var array{tagPrefixes: list<string>, properties: list<string>}
	 */
	public const KEPT_ON_UPDATE = [
		'tagPrefixes' => ['publicatie:'],
		'properties'  => ['publicatieStatus', 'publishTarget'],
	];

	/**
	 * Jira's Sprint field: every sprint the issue was in, oldest first.
	 *
	 * @var string
	 */
	public const SPRINT_FIELD = 'customfield_10020';

	/**
	 * Nextcloud comments hold at most this many characters, marker included.
	 */
	public const COMMENT_MAX_CHARS = 1000;

	/**
	 * The importer's truncation marker.
	 */
	public const TRUNCATION_MARKER = ' [...]';

	/**
	 * Jira issue type => case field `type` (bug, wens, vraag, taak).
	 */
	private const TYPES = [
		'Bug'                => 'bug',
		'Verstoring'         => 'bug',
		'Story'              => 'wens',
		'Verhaal'            => 'wens',
		'Epic'               => 'wens',
		'Klantvraag'         => 'vraag',
		'Implementatievraag' => 'vraag',
	];

	/**
	 * Jira priority => case field `prioriteit`.
	 */
	private const PRIORITIES = [
		'Lowest'  => 'laag',
		'Low'     => 'laag',
		'Medium'  => 'normaal',
		'High'    => 'hoog',
		'Highest' => 'kritiek',
	];

	/**
	 * Jira status category => case field `trackerStatus`.
	 */
	private const TRACKER_STATUS = [
		'new'           => 'open',
		'indeterminate' => 'in behandeling',
		'done'          => 'gesloten',
	];

	/**
	 * The case of one issue.
	 *
	 * @param array<string,mixed>  $issue       The Jira issue.
	 * @param string               $site        The Jira site, `https://<site>.atlassian.net`.
	 * @param string               $caseType    The uuid of the Issue case type.
	 * @param array<string,string> $userMap     Atlassian account id => Nextcloud user id.
	 * @param array<string,string> $definitions Property name => property definition uuid.
	 * @param array<string,string> $categories  Jira status id => status category key, for the changelog.
	 *
	 * @return array<string,mixed> The case payload.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
	 */
	public function caseFor(array $issue, string $site, string $caseType, array $userMap, array $definitions=[], array $categories=[]): array {
		$fields = (array)($issue['fields'] ?? []);
		$key    = (string)($issue['key'] ?? '');
		$values = [
			'externeSleutel' => $key,
			'type'           => self::TYPES[(string)($fields['issuetype']['name'] ?? '')] ?? 'taak',
			'prioriteit'     => self::PRIORITIES[(string)($fields['priority']['name'] ?? '')] ?? 'normaal',
			'component'      => (string)(array_column((array)($fields['components'] ?? []), 'name')[0] ?? ''),
			'melder'         => self::user(userMap: $userMap, actor: ($fields['reporter'] ?? $fields['creator'] ?? null)),
			'behandelaar'    => self::user(userMap: $userMap, actor: ($fields['assignee'] ?? null)),
			'issueUrl'       => rtrim($site, '/') . '/browse/' . $key,
			'trackerStatus'  => self::TRACKER_STATUS[(string)($fields['status']['statusCategory']['key'] ?? '')] ?? 'open',
			'sprint'         => $this->lastSprint(fields: $fields),
			'publicatieStatus' => self::NOT_YET,
		];

		$properties = [];
		foreach ($values as $name => $value) {
			if ($value === null || $value === '') {
				continue;
			}

			$entry = ['name' => $name, 'value' => $value];
			if (isset($definitions[$name]) === true) {
				$entry = ['propertyDefinition' => $definitions[$name]] + $entry;
			}

			$properties[] = $entry;
		}

		$title = (string)($fields['summary'] ?? '');
		if ($title === '') {
			$title = $key;
		}

		$case = [
			'@self'       => [
				'id'   => (new JiraIds())->uuid(kind: self::CASE_KIND, ident: (string)($issue['id'] ?? '')),
				'keep' => self::KEPT_ON_UPDATE,
			],
			'identifier'  => $key,
			'title'       => $title,
			'description' => (new AdfMarkdown())->markdown(node: ($fields['description'] ?? null)),
			'caseType'    => $caseType,
			'tags'        => (new JiraCaseTags())->tags(fields: $fields),
			'properties'  => $properties,
		];

		$case += (new JiraCaseStatus())->fields(issue: $issue, userMap: $userMap, categories: $categories);

		return $case + (new JiraCaseTags())->dates(fields: $fields);
	}//end caseFor()

	/**
	 * One Jira comment as a note on its case, cut to 1,000 characters as the importer cuts it.
	 *
	 * Nextcloud comments hold at most 1,000 characters, marker included; a longer
	 * one is kept whole in `fullMessage`. A port of the importer's `build_comment_job()`.
	 *
	 * @param array<string,mixed>  $comment  The Jira comment (REST v3 shape).
	 * @param string               $caseUuid The case the comment belongs to.
	 * @param array<string,string> $userMap  Atlassian account id => Nextcloud user id.
	 *
	 * @return array<string,mixed> The note.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
	 */
	public function noteFor(array $comment, string $caseUuid, array $userMap): array {
		$body = $comment['body'] ?? null;
		$full = (new AdfText())->plain(node: $body);
		if (is_string($body) === true) {
			$full = trim($body);
		}

		$message = $full;
		if (mb_strlen($full) > self::COMMENT_MAX_CHARS) {
			$message = mb_substr($full, 0, (self::COMMENT_MAX_CHARS - mb_strlen(self::TRUNCATION_MARKER))) . self::TRUNCATION_MARKER;
		}

		$created = $comment['created'] ?? null;
		if (is_string($created) === true) {
			$created = (string)preg_replace('/([+-]\\d{2})(\\d{2})$/', '$1:$2', trim($created));
		}

		$note = [
			'objectUuid' => $caseUuid,
			'objectType' => 'openregister',
			'author'     => self::user(userMap: $userMap, actor: ($comment['author'] ?? null)),
			'created'    => $created,
			'message'    => $message,
			'truncated'  => mb_strlen($full) > self::COMMENT_MAX_CHARS,
			'fullLength' => mb_strlen($full),
		];
		if ($note['truncated'] === true) {
			$note['fullMessage'] = $full;
		}

		if (isset($comment['id']) === true) {
			$note['jiraCommentId'] = (string)$comment['id'];
		}

		return $note;
	}//end noteFor()

	/**
	 * The name of the last sprint the issue was in, as the importer's `last_sprint`.
	 *
	 * @param array<string,mixed> $fields The issue's fields.
	 *
	 * @return string The sprint name, or '' when the issue was in none.
	 */
	private function lastSprint(array $fields): string {
		$names = [];
		foreach ((array)($fields[self::SPRINT_FIELD] ?? []) as $sprint) {
			if (is_array($sprint) === true && is_string($sprint['name'] ?? null) === true && $sprint['name'] !== '') {
				$names[] = $sprint['name'];
			}
		}

		if ($names === []) {
			return '';
		}

		return (string)end($names);
	}//end lastSprint()

	/**
	 * A Jira user as a Nextcloud user id, with the importer's fallbacks (`map_user`).
	 *
	 * @param array<string,string> $userMap Atlassian account id => Nextcloud user id.
	 * @param mixed                $actor   The Jira user object.
	 *
	 * @return string|null The user id.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
	 */
	public static function user(array $userMap, mixed $actor): string|null {
		if (is_array($actor) === false || $actor === []) {
			return null;
		}

		$accountId = (string)($actor['accountId'] ?? '');
		if ($accountId !== '' && isset($userMap[$accountId]) === true) {
			return $userMap[$accountId];
		}

		$display = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower((string)($actor['displayName'] ?? ''))), '-');
		if ($display !== '') {
			return $display;
		}

		if ($accountId !== '') {
			return 'ex-' . substr(str_replace(':', '', $accountId), 0, 8);
		}

		return null;
	}//end user()
}//end class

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
	 * The connection a Jira case names as its origin, so a publisher can tell it came from
	 * another tracker (integriq#5244).
	 *
	 * @var string
	 */
	public const ORIGIN_SYSTEM = 'jira-cloud';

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
	 * Constructor.
	 *
	 * @param array<string,string> $userMap     Atlassian account id => Nextcloud user id.
	 * @param string               $site        The Jira site, `https://<site>.atlassian.net`.
	 * @param string               $caseType    The uuid of the Issue case type.
	 * @param array<string,string> $definitions Property name => property definition uuid.
	 * @param array<string,string> $categories  Jira status id => status category key, for the changelog.
	 */
	public function __construct(
		private readonly array $userMap=[],
		private readonly string $site='',
		private readonly string $caseType='',
		private readonly array $definitions=[],
		private readonly array $categories=[],
	) {
	}//end __construct()

	/**
	 * The case of one issue.
	 *
	 * @param array<string,mixed> $issue The Jira issue.
	 *
	 * @return array<string,mixed> The case payload.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
	 */
	public function caseFor(array $issue): array {
		$fields = (array)($issue['fields'] ?? []);
		$key    = (string)($issue['key'] ?? '');
		$case   = [
			'@self'       => ['id' => (new JiraIds())->uuid(kind: self::CASE_KIND, ident: (string)($issue['id'] ?? '')), 'keep' => self::KEPT_ON_UPDATE],
			'identifier'  => $key,
			'title'       => self::title(fields: $fields, key: $key),
			'description' => (new AdfMarkdown())->markdown(node: ($fields['description'] ?? null)),
			'caseType'    => $this->caseType,
			'tags'        => (new JiraCaseTags())->tags(fields: $fields),
			'properties'  => $this->properties(values: $this->values(fields: $fields, key: $key)),
		];
		$case  += (new JiraCaseStatus())->fields(issue: $issue, lookups: ['userMap' => $this->userMap, 'categories' => $this->categories]);

		return $case + self::origin(key: $key) + (new JiraCaseTags())->dates(fields: $fields);
	}//end caseFor()

	/**
	 * The case's origin: the connection it came through and the issue key, so a publisher
	 * can tell the case came from another tracker (integriq#5244).
	 *
	 * @param string $key The issue key.
	 *
	 * @return array{originSystem: string, originIdentifier: string}
	 *
	 * @spec openspec/changes/no-publish-from-other-tracker/specs/issue-tracker-sync/spec.md#requirement-a-case-synced-from-another-tracker-is-never-published-req-its-040
	 */
	private static function origin(string $key): array {
		return ['originSystem' => self::ORIGIN_SYSTEM, 'originIdentifier' => $key];
	}//end origin()

	/**
	 * The case title: the summary, else the key.
	 *
	 * @param array<string,mixed> $fields The issue's fields.
	 * @param string              $key    The issue key.
	 *
	 * @return string The title.
	 */
	private static function title(array $fields, string $key): string {
		$title = (string)($fields['summary'] ?? '');
		if ($title === '') {
			return $key;
		}

		return $title;
	}//end title()

	/**
	 * The case property values of an issue, empty ones included.
	 *
	 * @param array<string,mixed> $fields The issue's fields.
	 * @param string              $key    The issue key.
	 *
	 * @return array<string,mixed> Property name => value.
	 */
	private function values(array $fields, string $key): array {
		return [
			'externeSleutel'   => $key,
			'type'             => self::TYPES[(string)($fields['issuetype']['name'] ?? '')] ?? 'taak',
			'prioriteit'       => self::PRIORITIES[(string)($fields['priority']['name'] ?? '')] ?? 'normaal',
			'component'        => (string)(array_column((array)($fields['components'] ?? []), 'name')[0] ?? ''),
			'melder'           => self::user(userMap: $this->userMap, actor: ($fields['reporter'] ?? $fields['creator'] ?? null)),
			'behandelaar'      => self::user(userMap: $this->userMap, actor: ($fields['assignee'] ?? null)),
			'issueUrl'         => rtrim($this->site, '/') . '/browse/' . $key,
			'trackerStatus'    => self::TRACKER_STATUS[(string)($fields['status']['statusCategory']['key'] ?? '')] ?? 'open',
			'sprint'           => $this->lastSprint(fields: $fields),
			'publicatieStatus' => self::NOT_YET,
		];
	}//end values()

	/**
	 * The case properties: non-empty values, with their definition where known.
	 *
	 * @param array<string,mixed> $values Property name => value.
	 *
	 * @return list<array<string,mixed>> The properties.
	 */
	private function properties(array $values): array {
		$properties = [];
		foreach ($values as $name => $value) {
			if ($value === null || $value === '') {
				continue;
			}

			$entry = ['name' => $name, 'value' => $value];
			if (isset($this->definitions[$name]) === true) {
				$entry = ['propertyDefinition' => $this->definitions[$name]] + $entry;
			}

			$properties[] = $entry;
		}

		return $properties;
	}//end properties()

	/**
	 * One Jira comment as a note on its case, cut to 1,000 characters as the importer cuts it.
	 *
	 * Nextcloud comments hold at most 1,000 characters, marker included; a longer
	 * one is kept whole in `fullMessage`. A port of the importer's `build_comment_job()`.
	 *
	 * @param array<string,mixed> $comment  The Jira comment (REST v3 shape).
	 * @param string              $caseUuid The case the comment belongs to.
	 *
	 * @return array<string,mixed> The note.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
	 */
	public function noteFor(array $comment, string $caseUuid): array {
		$full = self::commentText(body: ($comment['body'] ?? null));
		$note = [
			'objectUuid' => $caseUuid,
			'objectType' => 'openregister',
			'author'     => self::user(userMap: $this->userMap, actor: ($comment['author'] ?? null)),
			'created'    => self::created(value: ($comment['created'] ?? null)),
			'message'    => self::cut(full: $full),
			'truncated'  => mb_strlen($full) > self::COMMENT_MAX_CHARS,
			'fullLength' => mb_strlen($full),
		];

		return $note + self::noteExtras(comment: $comment, full: $full);
	}//end noteFor()

	/**
	 * A comment body as text: a string trimmed, an ADF document flattened.
	 *
	 * @param mixed $body The body.
	 *
	 * @return string The text.
	 */
	private static function commentText(mixed $body): string {
		if (is_string($body) === true) {
			return trim($body);
		}

		return (new AdfText())->plain(node: $body);
	}//end commentText()

	/**
	 * A comment cut to the comment limit, marker included.
	 *
	 * @param string $full The whole comment.
	 *
	 * @return string The message.
	 */
	private static function cut(string $full): string {
		if (mb_strlen($full) <= self::COMMENT_MAX_CHARS) {
			return $full;
		}

		return mb_substr($full, 0, (self::COMMENT_MAX_CHARS - mb_strlen(self::TRUNCATION_MARKER))) . self::TRUNCATION_MARKER;
	}//end cut()

	/**
	 * A Jira timestamp with its offset as RFC 3339 (`+0200` => `+02:00`); a non-string as is.
	 *
	 * @param mixed $value The timestamp.
	 *
	 * @return mixed The timestamp.
	 */
	private static function created(mixed $value): mixed {
		if (is_string($value) === false) {
			return $value;
		}

		return (string)preg_replace('/([+-]\\d{2})(\\d{2})$/', '$1:$2', trim($value));
	}//end created()

	/**
	 * The whole text of a cut comment and the Jira comment id, where there are.
	 *
	 * @param array<string,mixed> $comment The Jira comment.
	 * @param string              $full    The whole comment text.
	 *
	 * @return array<string,string> fullMessage and jiraCommentId, each when present.
	 */
	private static function noteExtras(array $comment, string $full): array {
		$extras = [];
		if (mb_strlen($full) > self::COMMENT_MAX_CHARS) {
			$extras['fullMessage'] = $full;
		}

		if (isset($comment['id']) === true) {
			$extras['jiraCommentId'] = (string)$comment['id'];
		}

		return $extras;
	}//end noteExtras()

	/**
	 * The name of the last sprint the issue was in, as the importer's `last_sprint`.
	 *
	 * @param array<string,mixed> $fields The issue's fields.
	 *
	 * @return string The sprint name, or '' when the issue was in none.
	 */
	private function lastSprint(array $fields): string {
		$last = '';
		foreach ((array)($fields[self::SPRINT_FIELD] ?? []) as $sprint) {
			$name = self::sprintName(sprint: $sprint);
			if ($name !== '') {
				$last = $name;
			}
		}

		return $last;
	}//end lastSprint()

	/**
	 * The name of one sprint entry, '' when it has none.
	 *
	 * @param mixed $sprint The sprint entry.
	 *
	 * @return string The name.
	 */
	private static function sprintName(mixed $sprint): string {
		if (is_array($sprint) === false || is_string($sprint['name'] ?? null) === false) {
			return '';
		}

		return $sprint['name'];
	}//end sprintName()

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

		return self::unmappedUser(actor: $actor, accountId: $accountId);
	}//end user()

	/**
	 * A user id for a Jira user outside the map: the slugged display name, else `ex-` and the account id.
	 *
	 * @param array<string,mixed> $actor     The Jira user object.
	 * @param string              $accountId Its account id.
	 *
	 * @return string|null The user id.
	 */
	private static function unmappedUser(array $actor, string $accountId): string|null {
		$display = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower((string)($actor['displayName'] ?? ''))), '-');
		if ($display !== '') {
			return $display;
		}

		if ($accountId !== '') {
			return 'ex-' . substr(str_replace(':', '', $accountId), 0, 8);
		}

		return null;
	}//end unmappedUser()
}//end class

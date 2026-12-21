<?php

/**
 * Tempo worklog to humaniq TimeEntry, as the jira-migration importer maps it.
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

use InvalidArgumentException;

/**
 * One Tempo worklog to one or more humaniq TimeEntry payloads, and its provenance.
 *
 * A port of jira-migration `importer/transform.py` `worklog_to_humaniq_entry()`,
 * `split_humaniq_entry()` and `worklog_provenance()`, so an entry the live sync
 * writes has the id and fields the historical load gave it. One difference: the
 * importer rounds hours to the cent per person-month, which a sync of a few
 * worklogs cannot see, so each part is rounded to the cent on its own.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-become-humaniq-time-entries-req-jts-005
 */
final class TempoWorklogMapper {

	/**
	 * humaniq refuses one booking of more than 24 hours.
	 */
	public const MAX_HOURS_PER_BOOKING = 24.0;

	/**
	 * humaniq's TimeEntry `description` has `maxLength: 2000`.
	 */
	public const MAX_DESCRIPTION_CHARS = 2000;

	/**
	 * The importer's truncation marker.
	 */
	public const TRUNCATION_MARKER = ' [...]';

	/**
	 * The domain object type of a dossiq case in humaniq's hours leaf.
	 */
	public const DOSSIQ_CASE_TYPE = 'dossiq:case';

	/**
	 * Constructor.
	 *
	 * @param array<string,string> $issueKeys Jira issue id => issue key.
	 * @param array<string,string> $caseIndex Jira issue key => dossiq case uuid.
	 */
	public function __construct(
		private readonly array $issueKeys=[],
		private readonly array $caseIndex=[],
	) {
	}//end __construct()

	/**
	 * The TimeEntry payloads of one worklog: one, or equal parts on the same day.
	 *
	 * @param array<string,mixed> $worklog The Tempo worklog (API v4 shape).
	 *
	 * A leave booking (VERLOF, CONDUCTION) becomes none: it is a leave request
	 * (REQ-JTS-006), and the importer's worklogs pipeline leaves it out too, so
	 * its hours are not counted twice.
	 *
	 * @return list<array<string,mixed>> The payloads; part 0 keeps the worklog's own id.
	 *
	 * @throws InvalidArgumentException When the worklog has no Tempo id.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-become-humaniq-time-entries-req-jts-005
	 */
	public function entries(array $worklog): array {
		if ((new TempoLeaveMapper())->isLeave(worklog: $worklog) === true) {
			return [];
		}

		$entry = $this->entry(worklog: $worklog);
		$hours = (float)$entry['hours'];
		$out   = [];
		foreach (self::centsPerPart(hours: $hours, parts: self::partsOf(hours: $hours)) as $index => $cents) {
			$out[] = self::part(entry: $entry, split: ['index' => $index, 'cents' => $cents]);
		}

		return $out;
	}//end entries()

	/**
	 * One booking of a split worklog; part 0 keeps the worklog's own id.
	 *
	 * @param array<string,mixed>            $entry The whole entry.
	 * @param array{index: int, cents: int} $split The part's index and its hours in cents.
	 *
	 * @return array<string,mixed> The part.
	 */
	private static function part(array $entry, array $split): array {
		$part          = $entry;
		$part['hours'] = (max($split['cents'], 1) / 100);
		if ($split['index'] > 0) {
			$part['@self'] = ['id' => self::partId(entry: $entry, index: $split['index'])];
		}

		return $part;
	}//end part()

	/**
	 * The number of bookings the hours need: one per started 24 hours.
	 *
	 * @param float $hours The hours.
	 *
	 * @return int The number of parts, at least 1.
	 */
	private static function partsOf(float $hours): int {
		if ($hours > self::MAX_HOURS_PER_BOOKING) {
			return (int)ceil($hours / self::MAX_HOURS_PER_BOOKING);
		}

		return 1;
	}//end partsOf()

	/**
	 * The id of a later part, derived from the worklog's own entry id.
	 *
	 * @param array<string,mixed> $entry The unsplit entry.
	 * @param int                 $index The part, 1 or more.
	 *
	 * @return string The part's uuid.
	 */
	private static function partId(array $entry, int $index): string {
		return (new JiraIds())->uuid(kind: 'worklog-part', ident: $entry['@self']['id'] . '#' . $index);
	}//end partId()

	/**
	 * Split hours into equal parts in whole cents whose sum is the hours rounded to the cent.
	 *
	 * Largest remainder first, earlier parts first on a tie, as the importer's
	 * `round_hours_preserving_totals()` does within a bucket.
	 *
	 * @param float $hours The hours.
	 * @param int   $parts The number of parts.
	 *
	 * @return list<int> The cents per part.
	 */
	private static function centsPerPart(float $hours, int $parts): array {
		$exact  = (($hours / $parts) * 100);
		$floor  = (int)floor($exact);
		$extra  = ((int)round($exact * $parts) - ($floor * $parts));
		$cents  = [];
		for ($index = 0; $index < $parts; $index++) {
			$cents[] = $floor + (int)($index < $extra);
		}

		return $cents;
	}//end centsPerPart()

	/**
	 * What the TimeEntry cannot hold, kept beside it.
	 *
	 * @param array<string,mixed>       $worklog           The Tempo worklog.
	 * @param array<string,string|null> $customerByAccount Tempo account key => customer key.
	 *
	 * @return array<string,mixed> The provenance row.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-become-humaniq-time-entries-req-jts-005
	 */
	public function provenance(array $worklog, array $customerByAccount): array {
		$issueId = (string)($worklog['issue']['id'] ?? '');

		return array_merge(
			[
				'timeEntry'      => (new JiraIds())->uuid(kind: 'worklog', ident: self::worklogId(worklog: $worklog)),
				'tempoWorklogId' => $worklog['tempoWorklogId'],
				'jiraIssueId'    => $issueId,
				'jiraIssueKey'   => $this->issueKeys[$issueId] ?? null,
			],
			self::accountOf(worklog: $worklog, customerByAccount: $customerByAccount),
			self::historyOf(worklog: $worklog)
		);
	}//end provenance()

	/**
	 * The Tempo account, its customer and the WBSO attribute of a worklog.
	 *
	 * @param array<string,mixed>       $worklog           The Tempo worklog.
	 * @param array<string,string|null> $customerByAccount Tempo account key => customer key.
	 *
	 * @return array<string,mixed> tempoAccount, tempoCustomer and wbso.
	 */
	private static function accountOf(array $worklog, array $customerByAccount): array {
		$attributes = self::attributes(worklog: $worklog);
		$account    = $attributes['_Acount_'] ?? null;
		$customer   = null;
		if ($account !== null && $account !== '') {
			$customer = $customerByAccount[(string)$account] ?? null;
		}

		return [
			'tempoAccount'  => $account,
			'tempoCustomer' => $customer,
			'wbso'          => $attributes['_WBSO_'] ?? null,
		];
	}//end accountOf()

	/**
	 * The author, timestamps and an over-long description of a worklog.
	 *
	 * @param array<string,mixed> $worklog The Tempo worklog.
	 *
	 * @return array<string,mixed> jiraAuthorAccountId, createdAt, updatedAt and fullDescription.
	 */
	private static function historyOf(array $worklog): array {
		$description = (string)($worklog['description'] ?? '');
		$full        = null;
		if (mb_strlen($description) > self::MAX_DESCRIPTION_CHARS) {
			$full = $description;
		}

		return [
			'jiraAuthorAccountId' => $worklog['author']['accountId'] ?? null,
			'createdAt'           => self::rfc3339(value: $worklog['createdAt'] ?? null),
			'updatedAt'           => self::rfc3339(value: $worklog['updatedAt'] ?? null),
			'fullDescription'     => $full,
		];
	}//end historyOf()

	/**
	 * The unsplit TimeEntry payload of one worklog.
	 *
	 * @param array<string,mixed> $worklog The Tempo worklog.
	 *
	 * @return array<string,mixed> The payload.
	 */
	private function entry(array $worklog): array {
		$issueKey = $this->issueKeys[(string)($worklog['issue']['id'] ?? '')] ?? null;

		return array_merge(
			self::booking(worklog: $worklog, issueKey: $issueKey),
			$this->links(worklog: $worklog, issueKey: $issueKey)
		);
	}//end entry()

	/**
	 * Who booked what, when and how long.
	 *
	 * @param array<string,mixed> $worklog  The Tempo worklog.
	 * @param string|null         $issueKey Its issue key.
	 *
	 * @return array<string,mixed> @self, employeeId, date, hours, description, origin and billable.
	 */
	private static function booking(array $worklog, string|null $issueKey): array {
		$description = (string)($worklog['description'] ?? '');
		if ($description === '') {
			$description = (string)$issueKey;
		}

		return [
			'@self'       => ['id' => (new JiraIds())->uuid(kind: 'worklog', ident: self::worklogId(worklog: $worklog))],
			'employeeId'  => self::employeeId(authorId: ($worklog['author']['accountId'] ?? null)),
			'date'        => $worklog['startDate'] ?? null,
			'hours'       => round(((int)($worklog['timeSpentSeconds'] ?? 0) / 3600), 4),
			'description' => self::truncate(text: $description, limit: self::MAX_DESCRIPTION_CHARS),
			'origin'      => 'migration',
			'billable'    => empty($worklog['billableSeconds']) === false,
		];
	}//end booking()

	/**
	 * The project, allocation and case an entry belongs to.
	 *
	 * @param array<string,mixed> $worklog  The Tempo worklog.
	 * @param string|null         $issueKey Its issue key.
	 *
	 * @return array<string,mixed> projectId, allocationKey, domainObjectType and domainObjectRef.
	 */
	private function links(array $worklog, string|null $issueKey): array {
		$caseUuid = null;
		$caseType = null;
		if ($issueKey !== null && isset($this->caseIndex[$issueKey]) === true) {
			$caseUuid = $this->caseIndex[$issueKey];
			$caseType = self::DOSSIQ_CASE_TYPE;
		}

		return [
			'projectId'        => self::projectId(issueKey: $issueKey),
			'allocationKey'    => self::attributes(worklog: $worklog)['_Acount_'] ?? null,
			'domainObjectType' => $caseType,
			'domainObjectRef'  => $caseUuid,
		];
	}//end links()

	/**
	 * The humaniq employee id of a Jira account, null without one.
	 *
	 * @param mixed $authorId The Jira account id.
	 *
	 * @return string|null The employee uuid.
	 */
	private static function employeeId(mixed $authorId): string|null {
		if (is_string($authorId) === false || $authorId === '') {
			return null;
		}

		return (new JiraIds())->uuid(kind: 'employee', ident: $authorId);
	}//end employeeId()

	/**
	 * The project id of an issue key, null without a project.
	 *
	 * @param string|null $issueKey The issue key.
	 *
	 * @return string|null The project uuid.
	 */
	private static function projectId(string|null $issueKey): string|null {
		$projectKey = self::projectKeyOf(issueKey: $issueKey);
		if ($projectKey === null) {
			return null;
		}

		return (new JiraIds())->uuid(kind: 'project', ident: $projectKey);
	}//end projectId()

	/**
	 * The Tempo worklog id, which the entry's id is derived from.
	 *
	 * @param array<string,mixed> $worklog The Tempo worklog.
	 *
	 * @return string|int The id.
	 *
	 * @throws InvalidArgumentException When it is missing.
	 */
	private static function worklogId(array $worklog): string|int {
		$worklogId = $worklog['tempoWorklogId'] ?? null;
		if ((is_string($worklogId) === false && is_int($worklogId) === false) || $worklogId === '') {
			throw new InvalidArgumentException('A worklog without tempoWorklogId cannot be made idempotent');
		}

		return $worklogId;
	}//end worklogId()

	/**
	 * The worklog's work attributes, key => value.
	 *
	 * @param array<string,mixed> $worklog The Tempo worklog.
	 *
	 * @return array<string,mixed> The attributes.
	 */
	private static function attributes(array $worklog): array {
		$out = [];
		foreach (($worklog['attributes']['values'] ?? []) as $value) {
			if (is_array($value) === true && isset($value['key']) === true) {
				$out[(string)$value['key']] = $value['value'] ?? null;
			}
		}

		return $out;
	}//end attributes()

	/**
	 * The project key of an issue key (`ABC-12` => `ABC`).
	 *
	 * @param string|null $issueKey The issue key.
	 *
	 * @return string|null The project key.
	 */
	private static function projectKeyOf(string|null $issueKey): string|null {
		if ($issueKey === null || str_contains($issueKey, '-') === false) {
			return null;
		}

		return substr($issueKey, 0, (int)strrpos($issueKey, '-'));
	}//end projectKeyOf()

	/**
	 * A Jira RFC-822 offset (`+0200`) as RFC 3339 (`+02:00`); other values unchanged.
	 *
	 * @param mixed $value The timestamp.
	 *
	 * @return string|null The timestamp, null when empty.
	 */
	private static function rfc3339(mixed $value): string|null {
		if (is_string($value) === false || trim($value) === '') {
			return null;
		}

		return (string)preg_replace('/([+-]\\d{2})(\\d{2})$/', '$1:$2', trim($value));
	}//end rfc3339()

	/**
	 * Cut text so that the result, marker included, is at most the limit.
	 *
	 * @param string $text  The text.
	 * @param int    $limit The limit in characters.
	 *
	 * @return string The text, cut when it was longer.
	 */
	private static function truncate(string $text, int $limit): string {
		if (mb_strlen($text) <= $limit) {
			return $text;
		}

		return mb_substr($text, 0, ($limit - mb_strlen(self::TRUNCATION_MARKER))) . self::TRUNCATION_MARKER;
	}//end truncate()
}//end class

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
	 * The TimeEntry payloads of one worklog: one, or equal parts on the same day.
	 *
	 * @param array<string,mixed>  $worklog   The Tempo worklog (API v4 shape).
	 * @param array<string,string> $issueKeys Jira issue id => issue key.
	 * @param array<string,string> $caseIndex Jira issue key => dossiq case uuid.
	 *
	 * @return list<array<string,mixed>> The payloads; part 0 keeps the worklog's own id.
	 *
	 * @throws InvalidArgumentException When the worklog has no Tempo id.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-become-humaniq-time-entries-req-jts-005
	 */
	public function entries(array $worklog, array $issueKeys, array $caseIndex): array {
		$entry = self::entry(worklog: $worklog, issueKeys: $issueKeys, caseIndex: $caseIndex);
		$hours = (float)$entry['hours'];
		$parts = 1;
		if ($hours > self::MAX_HOURS_PER_BOOKING) {
			$parts = (int)ceil($hours / self::MAX_HOURS_PER_BOOKING);
		}

		$baseId = $entry['@self']['id'];
		$cents  = self::centsPerPart(hours: $hours, parts: $parts);
		$out    = [];
		for ($index = 0; $index < $parts; $index++) {
			$part          = $entry;
			$part['hours'] = (max($cents[$index], 1) / 100);
			if ($index > 0) {
				$part['@self'] = ['id' => (new JiraIds())->uuid(kind: 'worklog-part', ident: $baseId . '#' . $index)];
			}

			$out[] = $part;
		}

		return $out;
	}//end entries()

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
	 * @param array<string,string>      $issueKeys         Jira issue id => issue key.
	 * @param array<string,string|null> $customerByAccount Tempo account key => customer key.
	 *
	 * @return array<string,mixed> The provenance row.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-become-humaniq-time-entries-req-jts-005
	 */
	public static function provenance(array $worklog, array $issueKeys, array $customerByAccount): array {
		$worklogId   = self::worklogId(worklog: $worklog);
		$issueId     = (string)($worklog['issue']['id'] ?? '');
		$attributes  = self::attributes(worklog: $worklog);
		$account     = $attributes['_Acount_'] ?? null;
		$description = (string)($worklog['description'] ?? '');

		$customer = null;
		if ($account !== null && $account !== '') {
			$customer = $customerByAccount[(string)$account] ?? null;
		}

		$full = null;
		if (mb_strlen($description) > self::MAX_DESCRIPTION_CHARS) {
			$full = $description;
		}

		return [
			'timeEntry'           => (new JiraIds())->uuid(kind: 'worklog', ident: $worklogId),
			'tempoWorklogId'      => $worklog['tempoWorklogId'],
			'jiraIssueId'         => $issueId,
			'jiraIssueKey'        => $issueKeys[$issueId] ?? null,
			'tempoAccount'        => $account,
			'tempoCustomer'       => $customer,
			'wbso'                => $attributes['_WBSO_'] ?? null,
			'jiraAuthorAccountId' => $worklog['author']['accountId'] ?? null,
			'createdAt'           => self::rfc3339(value: $worklog['createdAt'] ?? null),
			'updatedAt'           => self::rfc3339(value: $worklog['updatedAt'] ?? null),
			'fullDescription'     => $full,
		];
	}//end provenance()

	/**
	 * The unsplit TimeEntry payload of one worklog.
	 *
	 * @param array<string,mixed>  $worklog   The Tempo worklog.
	 * @param array<string,string> $issueKeys Jira issue id => issue key.
	 * @param array<string,string> $caseIndex Jira issue key => dossiq case uuid.
	 *
	 * @return array<string,mixed> The payload.
	 */
	private static function entry(array $worklog, array $issueKeys, array $caseIndex): array {
		$worklogId  = self::worklogId(worklog: $worklog);
		$issueKey   = $issueKeys[(string)($worklog['issue']['id'] ?? '')] ?? null;
		$projectKey = self::projectKeyOf(issueKey: $issueKey);
		$authorId   = $worklog['author']['accountId'] ?? null;
		$caseUuid   = null;
		if ($issueKey !== null) {
			$caseUuid = $caseIndex[$issueKey] ?? null;
		}

		$employeeId = null;
		if (is_string($authorId) === true && $authorId !== '') {
			$employeeId = (new JiraIds())->uuid(kind: 'employee', ident: $authorId);
		}

		$projectId = null;
		if ($projectKey !== null) {
			$projectId = (new JiraIds())->uuid(kind: 'project', ident: $projectKey);
		}

		$description = (string)($worklog['description'] ?? '');
		if ($description === '') {
			$description = (string)$issueKey;
		}

		$caseType = null;
		if ($caseUuid !== null) {
			$caseType = self::DOSSIQ_CASE_TYPE;
		}

		return [
			'@self'            => ['id' => (new JiraIds())->uuid(kind: 'worklog', ident: $worklogId)],
			'employeeId'       => $employeeId,
			'date'             => $worklog['startDate'] ?? null,
			'hours'            => round(((int)($worklog['timeSpentSeconds'] ?? 0) / 3600), 4),
			'description'      => self::truncate(text: $description, limit: self::MAX_DESCRIPTION_CHARS),
			'origin'           => 'migration',
			'billable'         => empty($worklog['billableSeconds']) === false,
			'projectId'        => $projectId,
			'allocationKey'    => self::attributes(worklog: $worklog)['_Acount_'] ?? null,
			'domainObjectType' => $caseType,
			'domainObjectRef'  => $caseUuid,
		];
	}//end entry()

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

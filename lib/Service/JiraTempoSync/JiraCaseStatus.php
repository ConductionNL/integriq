<?php

/**
 * The status of a dossiq Issue case and its history, from a Jira issue and its changelog.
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

use DateTimeImmutable;
use Exception;

/**
 * A port of the importer's `package_status()` and `status_history()`
 * (jira-migration `importer/pipelines/cases.py`).
 *
 * The case's `status` is the conduction-issues package status: by the Jira
 * status name where the package has a finer one, else by the status category.
 * The status changes of the changelog (`expand=changelog`) are the case's
 * `statusHistory` (`{status, enteredAt, actor, jiraStatus}`, oldest first, with
 * the original time and author), stored as JSON text as the importer stores it;
 * `currentStatusEnteredAt` is the last entry's time. A change to a status whose
 * category is unknown is skipped rather than guessed; a change that keeps the
 * same package status adds no entry.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-a-case-follows-the-jira-status-and-keeps-its-history-req-jts-012
 */
final class JiraCaseStatus {

	/**
	 * Jira status category => the package status (Nieuw, In behandeling, Gesloten).
	 *
	 * @var array<string, string>
	 */
	public const BY_CATEGORY = [
		'new'           => '4e7ee287-7751-5cd6-ac21-0b7ace3cd80e',
		'indeterminate' => 'deda0675-65ac-5f9d-a61a-c956ac409d44',
		'done'          => '72d80473-b811-5b77-ae61-9536ef937888',
	];

	/**
	 * The package status Opgepakt.
	 */
	public const PICKED_UP = '26c25b51-b738-591b-8f6f-c8d1a765fdd1';

	/**
	 * The package status In review (Te deployen waits here until the package has its own).
	 */
	public const IN_REVIEW = 'ee6e7430-e84c-59ce-b6cc-07ee753f6ddd';

	/**
	 * The package status Opgelost (not final).
	 */
	public const RESOLVED = 'cf44d0ed-b6b3-5423-a729-9da462f29c93';

	/**
	 * Jira status name (lower case, site language and English) => the finer package status.
	 *
	 * @var array<string, string>
	 */
	public const BY_NAME = [
		'selected for development' => self::PICKED_UP,
		'selected for sprint'      => self::PICKED_UP,
		'ready for sprint'         => self::PICKED_UP,
		'beoordelen'               => self::IN_REVIEW,
		'review'                   => self::IN_REVIEW,
		'in review'                => self::IN_REVIEW,
		'te deployen'              => self::IN_REVIEW,
		'opgelost'                 => self::RESOLVED,
		'resolved'                 => self::RESOLVED,
	];

	/**
	 * The package status of a Jira status: by name where the package is finer, else by category.
	 *
	 * @param mixed $name     The Jira status name.
	 * @param mixed $category The Jira status category key.
	 *
	 * @return string|null The package status, or null when neither is known.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-a-case-follows-the-jira-status-and-keeps-its-history-req-jts-012
	 */
	public static function packageStatus(mixed $name, mixed $category): string|null {
		if (is_string($name) === true) {
			$lower = strtolower(trim($name));
			if (isset(self::BY_NAME[$lower]) === true) {
				return self::BY_NAME[$lower];
			}
		}

		if (is_string($category) === true && isset(self::BY_CATEGORY[$category]) === true) {
			return self::BY_CATEGORY[$category];
		}

		return null;
	}//end packageStatus()

	/**
	 * The status fields of the case: `status`, and with a changelog `statusHistory` and `currentStatusEnteredAt`.
	 *
	 * @param array<string, mixed>  $issue      The Jira issue, with `changelog` when it was expanded.
	 * @param array<string, string> $userMap    Atlassian account id => Nextcloud user id.
	 * @param array<string, string> $categories Jira status id => status category key.
	 *
	 * @return array<string, string> The fields to merge into the case.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-a-case-follows-the-jira-status-and-keeps-its-history-req-jts-012
	 */
	public function fields(array $issue, array $userMap, array $categories=[]): array {
		$fields  = (array) ($issue['fields'] ?? []);
		$current = (array) ($fields['status'] ?? []);
		$status  = self::packageStatus(name: ($current['name'] ?? null), category: ($current['statusCategory']['key'] ?? null));
		$status ??= self::BY_CATEGORY['new'];
		$result  = ['status' => $status];

		$histories = ($issue['changelog']['histories'] ?? null);
		if (is_array($histories) === false) {
			return $result;
		}

		if (isset($current['id']) === true && isset($current['statusCategory']['key']) === true) {
			$categories += [(string) $current['id'] => (string) $current['statusCategory']['key']];
		}

		$history = $this->history(fields: $fields, histories: $histories, userMap: $userMap, categories: $categories);
		if ($history === []) {
			return $result;
		}

		$result['statusHistory']          = self::json(entries: $history);
		$result['currentStatusEnteredAt'] = (string) end($history)['enteredAt'];

		return $result;
	}//end fields()

	/**
	 * The history: the first status at creation, then every change to another package status.
	 *
	 * @param array<string, mixed>  $fields     The issue's fields.
	 * @param array<mixed>          $histories  The changelog's histories (any order).
	 * @param array<string, string> $userMap    Atlassian account id => Nextcloud user id.
	 * @param array<string, string> $categories Jira status id => status category key.
	 *
	 * @return list<array<string, string>> The entries, oldest first.
	 */
	private function history(array $fields, array $histories, array $userMap, array $categories): array {
		$changes = self::changes(histories: $histories);

		$first     = ($changes[0]['item']['from'] ?? ($fields['status']['id'] ?? null));
		$firstName = ($fields['status']['name'] ?? null);
		if ($changes !== []) {
			$firstName = ($changes[0]['item']['fromString'] ?? null);
		}

		$entries = [];
		$start   = (self::packageStatus(name: $firstName, category: ($categories[(string) $first] ?? null)) ?? self::BY_CATEGORY['new']);
		if (is_string($fields['created'] ?? null) === true && $fields['created'] !== '') {
			$creator   = ($fields['creator'] ?? $fields['reporter'] ?? null);
			$entries[] = self::entry(status: $start, moment: $fields['created'], author: $creator, name: $firstName, userMap: $userMap);
		}

		foreach ($changes as $change) {
			$item   = $change['item'];
			$status = self::packageStatus(name: ($item['toString'] ?? null), category: ($categories[(string) ($item['to'] ?? '')] ?? null));
			if ($status === null || ($entries !== [] && end($entries)['status'] === $status)) {
				continue;
			}

			$entries[] = self::entry(
				status: $status,
				moment: $change['created'],
				author: $change['author'],
				name: ($item['toString'] ?? null),
				userMap: $userMap
			);
		}

		return $entries;
	}//end history()

	/**
	 * The status changes of the changelog, oldest first; equal times keep their read order.
	 *
	 * @param array<mixed> $histories The changelog's histories (any order).
	 *
	 * @return list<array{created: string, author: mixed, item: array<string, mixed>, order: int}> The changes.
	 */
	private static function changes(array $histories): array {
		$changes = [];
		foreach ($histories as $history) {
			$created = ($history['created'] ?? null);
			if (is_string($created) === false || $created === '') {
				continue;
			}

			foreach ((array) ($history['items'] ?? []) as $item) {
				if (($item['field'] ?? null) === 'status') {
					$changes[] = ['created' => $created, 'author' => ($history['author'] ?? null), 'item' => (array) $item, 'order' => count($changes)];
				}
			}
		}

		usort(
			$changes,
			static fn (array $one, array $two): int => [self::moment(value: $one['created']), $one['order']]
				<=> [self::moment(value: $two['created']), $two['order']]
		);

		return $changes;
	}//end changes()

	/**
	 * One history entry, as the importer's `_history_entry()`.
	 *
	 * @param string                $status  The package status.
	 * @param string                $moment  The Jira timestamp.
	 * @param mixed                 $author  The Jira user.
	 * @param mixed                 $name    The Jira status name.
	 * @param array<string, string> $userMap Atlassian account id => Nextcloud user id.
	 *
	 * @return array<string, string> The entry.
	 */
	private static function entry(string $status, string $moment, mixed $author, mixed $name, array $userMap): array {
		$entry = ['status' => $status, 'enteredAt' => self::normalize(value: $moment)];
		$actor = (new JiraIssueCaseMapper())->user(userMap: $userMap, actor: $author);
		if ($actor !== null) {
			$entry['actor'] = $actor;
		}

		if (is_string($name) === true && $name !== '') {
			$entry['jiraStatus'] = $name;
		}

		return $entry;
	}//end entry()

	/**
	 * The entries as the importer's `json.dumps(history, ensure_ascii=False)` writes them.
	 *
	 * Python separates with `, ` and `: `; the same text on both sides keeps a
	 * re-read of a case from the historic load unchanged.
	 *
	 * @param list<array<string, string>> $entries The entries.
	 *
	 * @return string The JSON text.
	 */
	private static function json(array $entries): string {
		$flags   = (JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		$objects = [];
		foreach ($entries as $entry) {
			$pairs = [];
			foreach ($entry as $name => $value) {
				$pairs[] = json_encode((string) $name, $flags) . ': ' . json_encode($value, $flags);
			}

			$objects[] = '{' . implode(', ', $pairs) . '}';
		}

		return '[' . implode(', ', $objects) . ']';
	}//end json()

	/**
	 * A Jira timestamp with its `+0200` offset written `+02:00` (the importer's `normalize_datetime`).
	 *
	 * @param string $value The Jira timestamp.
	 *
	 * @return string The RFC 3339 timestamp.
	 */
	private static function normalize(string $value): string {
		return (string) preg_replace('/([+-]\d{2})(\d{2})$/', '$1:$2', trim($value));
	}//end normalize()

	/**
	 * A Jira timestamp as seconds, for ordering across offsets; unreadable sorts first.
	 *
	 * @param string $value The Jira timestamp.
	 *
	 * @return float The moment.
	 */
	private static function moment(string $value): float {
		try {
			return (float) (new DateTimeImmutable(self::normalize(value: $value)))->format('U.u');
		} catch (Exception) {
			return -INF;
		}
	}//end moment()
}//end class

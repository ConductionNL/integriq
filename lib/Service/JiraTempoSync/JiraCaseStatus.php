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
	 * The user map and status categories of the issue being mapped.
	 *
	 * @var array{userMap: array<string, string>, categories: array<string, string>}
	 */
	private array $scope = ['userMap' => [], 'categories' => []];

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
		if (is_string($name) === true && isset(self::BY_NAME[strtolower(trim($name))]) === true) {
			return self::BY_NAME[strtolower(trim($name))];
		}

		if (is_string($category) === true && isset(self::BY_CATEGORY[$category]) === true) {
			return self::BY_CATEGORY[$category];
		}

		return null;
	}//end packageStatus()

	/**
	 * The status fields of the case: `status`, and with a changelog `statusHistory` and `currentStatusEnteredAt`.
	 *
	 * @param array<string, mixed> $issue   The Jira issue, with `changelog` when it was expanded.
	 * @param array<string, mixed> $lookups `userMap` (Atlassian account id => Nextcloud user id) and optionally
	 *                                      `categories` (Jira status id => status category key).
	 *
	 * @return array<string, string> The fields to merge into the case.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-a-case-follows-the-jira-status-and-keeps-its-history-req-jts-012
	 */
	public function fields(array $issue, array $lookups): array {
		$fields    = (array) ($issue['fields'] ?? []);
		$current   = (array) ($fields['status'] ?? []);
		$result    = ['status' => self::currentStatus(current: $current)];
		$histories = ($issue['changelog']['histories'] ?? null);
		if (is_array($histories) === false) {
			return $result;
		}

		$this->prime(lookups: $lookups, current: $current);
		$history     = $this->history(fields: $fields, histories: $histories);
		if ($history === []) {
			return $result;
		}

		return $result + ['statusHistory' => self::json(entries: $history), 'currentStatusEnteredAt' => (string) end($history)['enteredAt']];
	}//end fields()

	/**
	 * Set the user map and the status categories (with the current status's own) for the history.
	 *
	 * @param array<string, mixed> $lookups `userMap` and optionally `categories`.
	 * @param array<string, mixed> $current The issue's current status.
	 *
	 * @return void
	 */
	private function prime(array $lookups, array $current): void {
		$categories  = ((array) ($lookups['categories'] ?? []) + self::currentCategory(current: $current));
		$this->scope = ['userMap' => (array) ($lookups['userMap'] ?? []), 'categories' => $categories];
	}//end prime()

	/**
	 * The package status of the current Jira status, `new` when it maps to none.
	 *
	 * @param array<string, mixed> $current The issue's current status.
	 *
	 * @return string The package status.
	 */
	private static function currentStatus(array $current): string {
		return (self::packageStatus(name: ($current['name'] ?? null), category: ($current['statusCategory']['key'] ?? null)) ?? self::BY_CATEGORY['new']);
	}//end currentStatus()

	/**
	 * The category of the current status, so a status the status list misses still maps.
	 *
	 * @param array<string, mixed> $current The issue's current status.
	 *
	 * @return array<string, string> Jira status id => status category key, or empty.
	 */
	private static function currentCategory(array $current): array {
		if (isset($current['id']) === false || isset($current['statusCategory']['key']) === false) {
			return [];
		}

		return [(string) $current['id'] => (string) $current['statusCategory']['key']];
	}//end currentCategory()

	/**
	 * The history: the first status at creation, then every change to another package status.
	 *
	 * @param array<string, mixed> $fields    The issue's fields.
	 * @param array<mixed>         $histories The changelog's histories (any order).
	 *
	 * @return list<array<string, string>> The entries, oldest first.
	 */
	private function history(array $fields, array $histories): array {
		$changes = self::changes(histories: $histories);
		$entries = $this->firstEntry(fields: $fields, changes: $changes);
		foreach ($changes as $change) {
			$entry = $this->changeEntry(change: $change);
			if ($entry === null || ($entries !== [] && end($entries)['status'] === $entry['status'])) {
				continue;
			}

			$entries[] = $entry;
		}

		return $entries;
	}//end history()

	/**
	 * The entry at creation: the status the first change left, else the current one.
	 *
	 * @param array<string, mixed>                                                              $fields  The issue's fields.
	 * @param list<array{created: string, author: mixed, item: array<string, mixed>, order: int}> $changes The status changes, oldest first.
	 *
	 * @return list<array<string, string>> The entry, or none without a creation time.
	 */
	private function firstEntry(array $fields, array $changes): array {
		if (is_string($fields['created'] ?? null) === false || $fields['created'] === '') {
			return [];
		}

		$first     = ($changes[0]['item']['from'] ?? ($fields['status']['id'] ?? null));
		$firstName = ($fields['status']['name'] ?? null);
		if ($changes !== []) {
			$firstName = ($changes[0]['item']['fromString'] ?? null);
		}

		$start = (self::packageStatus(name: $firstName, category: ($this->scope['categories'][(string) $first] ?? null)) ?? self::BY_CATEGORY['new']);

		$creator = ($fields['creator'] ?? $fields['reporter'] ?? null);

		return [$this->entry(at: ['status' => $start, 'moment' => $fields['created'], 'author' => $creator, 'name' => $firstName])];
	}//end firstEntry()

	/**
	 * The entry of one status change, or null when its status maps to no package status.
	 *
	 * @param array{created: string, author: mixed, item: array<string, mixed>, order: int} $change The change.
	 *
	 * @return array<string, string>|null The entry.
	 */
	private function changeEntry(array $change): array|null {
		$item   = $change['item'];
		$status = self::packageStatus(name: ($item['toString'] ?? null), category: ($this->scope['categories'][(string) ($item['to'] ?? '')] ?? null));
		if ($status === null) {
			return null;
		}

		$at = ['status' => $status, 'moment' => $change['created'], 'author' => $change['author'], 'name' => ($item['toString'] ?? null)];

		return $this->entry(at: $at);
	}//end changeEntry()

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
			foreach (self::statusItems(history: $history) as $item) {
				$changes[] = ['created' => $history['created'], 'author' => ($history['author'] ?? null), 'item' => $item, 'order' => count($changes)];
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
	 * The status items of one history, none when it has no creation time.
	 *
	 * @param mixed $history One changelog history.
	 *
	 * @return list<array<string, mixed>> The items.
	 */
	private static function statusItems(mixed $history): array {
		$created = ($history['created'] ?? null);
		if (is_string($created) === false || $created === '') {
			return [];
		}

		$items = array_filter((array) ($history['items'] ?? []), static fn (mixed $item): bool => ($item['field'] ?? null) === 'status');

		return array_values(array_map(static fn (mixed $item): array => (array) $item, $items));
	}//end statusItems()

	/**
	 * One history entry, as the importer's `_history_entry()`.
	 *
	 * @param array{status: string, moment: string, author: mixed, name: mixed} $at The package status, the Jira timestamp,
	 *                                                                             the Jira user and the Jira status name.
	 *
	 * @return array<string, string> The entry.
	 */
	private function entry(array $at): array {
		$entry = ['status' => $at['status'], 'enteredAt' => self::normalize(value: $at['moment'])];
		$actor = (new JiraIssueCaseMapper())->user(userMap: $this->scope['userMap'], actor: $at['author']);
		if ($actor !== null) {
			$entry['actor'] = $actor;
		}

		if (is_string($at['name']) === true && $at['name'] !== '') {
			$entry['jiraStatus'] = $at['name'];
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

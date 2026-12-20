<?php

/**
 * Value helpers of the CRM payloads: text, dates, metadata and folded notes.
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
 * Ports of the small helpers jira-migration `importer/pipelines/crm.py` uses.
 *
 * `text()` is `_text`, `date()` is `_date`, `datetime()` is `_datetime` over
 * `transform.normalize_datetime`, `simplify()` is `transform.simplify` and
 * `foldNotes()` is `fold_notes`. Python truthiness is kept exactly: an empty
 * string, a zero and an empty list are "no value".
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
 */
final class CrmValues {
	/**
	 * A Jira text field (string or ADF) as plain text.
	 *
	 * @param mixed $value The field value.
	 *
	 * @return string The text, '' when there is none.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function text(mixed $value): string {
		if ($value === null) {
			return '';
		}

		if (is_string($value) === true) {
			return $value;
		}

		return (new AdfText())->plain(node: $value);
	}//end text()

	/**
	 * The date part of a Jira date or timestamp.
	 *
	 * @param mixed $value The field value.
	 *
	 * @return string|null `YYYY-MM-DD`, or null without a value.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function date(mixed $value): string|null {
		if ($this->falsy(value: $value) === true) {
			return null;
		}

		return substr((string)$value, 0, 10);
	}//end date()

	/**
	 * A Jira timestamp as RFC 3339 (`+0200` becomes `+02:00`).
	 *
	 * @param mixed $value The field value.
	 *
	 * @return string|null The timestamp, or null without a value.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function datetime(mixed $value): string|null {
		if (is_string($value) === false || $this->falsy(value: $value) === true || trim($value) === '') {
			return null;
		}

		$value = trim($value);
		if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
			return $value;
		}

		return (string)preg_replace('/([+-]\d{2})(\d{2})$/', '$1:$2', $value);
	}//end datetime()

	/**
	 * A nested Jira value reduced to something a metadata blob can hold.
	 *
	 * @param mixed $value The value.
	 *
	 * @return mixed The simplified value.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function simplify(mixed $value): mixed {
		if (is_array($value) === false) {
			return $value;
		}

		if (array_is_list($value) === true) {
			return array_map(fn (mixed $item): mixed => $this->simplify(value: $item), $value);
		}

		return $this->simplifyMap(value: $value);
	}//end simplify()

	/**
	 * A Jira object reduced to its value, name or display name, its plain text, or its simplified entries.
	 *
	 * @param array<string, mixed> $value The object.
	 *
	 * @return mixed The simplified value.
	 */
	private function simplifyMap(array $value): mixed {
		$named = array_intersect_key(array_flip(['value', 'name', 'displayName']), $value);
		if ($named !== []) {
			return $value[array_key_first($named)];
		}

		if (($value['type'] ?? null) === 'doc') {
			return (new AdfText())->plain(node: $value);
		}

		return array_map(fn (mixed $item): mixed => $this->simplify(value: $item), array_filter($value, static fn (mixed $item): bool => $item !== null));
	}//end simplifyMap()

	/**
	 * The extra lines, then the comments oldest first with author and date.
	 *
	 * @param array<string, mixed> $prepared `text.comments` (the scrubbed comments: `created`, `body`) and `authors`
	 *                                       (the author of each comment, by position).
	 * @param array<int, string>   $extra    Lines that go first.
	 *
	 * @return string The notes.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function foldNotes(array $prepared, array $extra): string {
		$authors = (array) ($prepared['authors'] ?? []);
		$lines   = array_values(array_filter($extra, fn (string $line): bool => $line !== ''));
		foreach (array_values((array) ($prepared['text']['comments'] ?? [])) as $index => $comment) {
			if (array_key_exists($index, $authors) === false) {
				break;
			}

			$lines[] = self::noteLine(comment: $comment, author: (string)($authors[$index] ?? ''));
		}

		return implode("\n\n", $lines);
	}//end foldNotes()

	/**
	 * One folded comment: `[<date> <time>] <author>:` and its body; an unknown author is `onbekend`.
	 *
	 * @param array<string, mixed> $comment The scrubbed comment.
	 * @param string               $author  The author, '' when unknown.
	 *
	 * @return string The line.
	 */
	private static function noteLine(array $comment, string $author): string {
		if ($author === '') {
			$author = 'onbekend';
		}

		$stamp = str_replace('T', ' ', substr((string)($comment['created'] ?? ''), 0, 16));
		return '[' . $stamp . '] ' . $author . ":\n" . (string)$comment['body'];
	}//end noteLine()

	/**
	 * A Jira actor's uid: verified against the instance when its accounts are known, else `map_user`.
	 *
	 * @param array<string, mixed> $people `assignees` (CrmAssignees: the instance's accounts, or null) and `userMap`
	 *                                     (Atlassian account id => uid slug).
	 * @param mixed                $actor  The Jira user object.
	 *
	 * @return string|null The uid.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function actorUid(array $people, mixed $actor): string|null {
		$assignees = ($people['assignees'] ?? null);
		if ($assignees instanceof CrmAssignees) {
			return $assignees->uid(actor: $actor);
		}

		return (new JiraIssueCaseMapper())->user(userMap: (array) ($people['userMap'] ?? []), actor: $actor);
	}//end actorUid()

	/**
	 * The text, or the key when it is empty.
	 *
	 * @param mixed  $value The text.
	 * @param string $key   The Jira key.
	 *
	 * @return string The title.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function orKey(mixed $value, string $key): string {
		if ((string)$value === '') {
			return $key;
		}

		return (string)$value;
	}//end orKey()

	/**
	 * The text, or null when it is empty.
	 *
	 * @param mixed $value The text.
	 *
	 * @return string|null The text.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function orNull(mixed $value): string|null {
		if ((string)$value === '') {
			return null;
		}

		return (string)$value;
	}//end orNull()

	/**
	 * Python truthiness for the scalar values Jira sends.
	 *
	 * @param mixed $value The value.
	 *
	 * @return bool True when Python would read it as false.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function falsy(mixed $value): bool {
		return in_array($value, [null, false, '', 0, 0.0, []], true);
	}//end falsy()

	/**
	 * A payload field that is set only when it has a value.
	 *
	 * @param string $name  The field name.
	 * @param mixed  $value The value; null or '' leaves the field out.
	 *
	 * @return array<string, mixed> The field, or none.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function field(string $name, mixed $value): array {
		if ($value === null || $value === '') {
			return [];
		}

		return [$name => $value];
	}//end field()
}//end class

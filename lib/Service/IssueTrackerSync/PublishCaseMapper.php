<?php

/**
 * Reads a dossiq Issue case into a publish candidate and turns a publish outcome into case fields.
 *
 * @category Service
 * @package  OCA\Integriq\Service\IssueTrackerSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\IssueTrackerSync;

/**
 * The case's `properties` entries of package `conduction-issues` (dossiq change
 * `issue-case-publish-fields`): `publishTarget`, `publicatieStatus` (`klaar` means ready),
 * `publicatieVoorstel` and `publicatieGoedgekeurd`, beside the tracker entries of the sync.
 * Pure: no storage, so the store and the flow action share it.
 *
 * @spec openspec/changes/case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
 */
final class PublishCaseMapper {
	public const READY = 'klaar';

	public const NEEDS_REVIEW = 'review-nodig';

	public const PUBLISHED = 'gepubliceerd';

	/**
	 * The prefix of the case tag that mirrors `publicatieStatus`, so a saved view can filter on it:
	 * the entries in `properties` are not facetable, the case's `tags` are.
	 */
	public const TAG_PREFIX = 'publicatie:';

	/**
	 * The candidate a stored case makes.
	 *
	 * @param array<string, mixed>                                  $case  The case object (id, title, description, externalReference, properties).
	 * @param list<array{author: string, at: string, text: string}> $notes The case's public notes, oldest first.
	 *
	 * @return PublishCandidate
	 *
	 * @spec openspec/changes/case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	public function candidateOf(array $case, array $notes=[]): PublishCandidate {
		$values = self::values(properties: ($case['properties'] ?? []));

		return new PublishCandidate(
			caseId: (string) ($case['id'] ?? ''),
			externalKey: (string) ($values['externeSleutel'] ?? ''),
			title: (string) ($case['title'] ?? ''),
			body: (string) ($case['description'] ?? ''),
			comments: $notes,
			labels: self::labels(value: ($values['labels'] ?? [])),
			target: self::text(value: ($values['publishTarget'] ?? null)),
			ready: (($values['publicatieStatus'] ?? null) === self::READY),
			approved: self::approved(values: $values),
			reference: self::text(value: ($case[IssueCaseMapper::REFERENCE_PROPERTY] ?? null)),
		);
	}//end candidateOf()

	/**
	 * The case fields an outcome writes: the link and `gepubliceerd`, or `review-nodig` with the
	 * proposal; nothing for a skipped or planned case.
	 *
	 * @param array<string, mixed> $case    The stored case.
	 * @param array<string, mixed> $outcome One outcome of CasePublisher.
	 * @param array<string, string> $definitions The property definition ids by name.
	 *
	 * @return array<string, mixed> The fields to write over the case; empty for none.
	 *
	 * @spec openspec/changes/case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	public function fieldsFor(array $case, array $outcome, array $definitions=[]): array {
		$entries = self::entriesFor(outcome: $outcome);
		if ($entries === []) {
			return [];
		}

		$fields = [
			'properties' => self::merged(current: ($case['properties'] ?? []), entries: $entries, definitions: $definitions),
			'tags'       => self::tagged(tags: ($case['tags'] ?? []), status: (string) $entries['publicatieStatus']),
		];
		if (($outcome['outcome'] ?? null) === CasePublisher::PUBLISHED) {
			$fields[IssueCaseMapper::REFERENCE_PROPERTY] = (string) $outcome['reference'];
		}

		return $fields;
	}//end fieldsFor()

	/**
	 * The entries an outcome sets, by name.
	 *
	 * @param array<string, mixed> $outcome The outcome.
	 *
	 * @return array<string, mixed>
	 */
	private static function entriesFor(array $outcome): array {
		$kind = ($outcome['outcome'] ?? null);
		if ($kind === CasePublisher::NEEDS_REVIEW) {
			return ['publicatieStatus' => self::NEEDS_REVIEW, 'publicatieVoorstel' => $outcome['proposal'], 'publicatieGoedgekeurd' => false];
		}

		if ($kind !== CasePublisher::PUBLISHED) {
			return [];
		}

		return [
			'publicatieStatus' => self::PUBLISHED,
			'repository'       => (string) $outcome['repository'],
			'issueNummer'      => (string) $outcome['number'],
			'issueUrl'         => (string) $outcome['url'],
			'trackerStatus'    => 'open',
		];
	}//end entriesFor()

	/**
	 * The current entries with the named ones replaced, each with its definition id when known.
	 *
	 * @param mixed                 $current     The case's current entries.
	 * @param array<string, mixed>  $entries     The new values by name.
	 * @param array<string, string> $definitions The property definition ids by name.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function merged(mixed $current, array $entries, array $definitions): array {
		$kept = [];
		foreach ((array) $current as $entry) {
			if (is_array($entry) === true && array_key_exists((string) ($entry['name'] ?? ''), $entries) === false) {
				$kept[] = $entry;
			}
		}

		foreach ($entries as $name => $value) {
			$entry = ['name' => $name, 'value' => $value];
			if (isset($definitions[$name]) === true) {
				$entry = ['propertyDefinition' => $definitions[$name]] + $entry;
			}

			$kept[] = $entry;
		}

		return $kept;
	}//end merged()

	/**
	 * The case's tags with its publication tag set to the status: one `publicatie:<status>` tag,
	 * any earlier one replaced, every other tag kept in its place.
	 *
	 * @param mixed  $tags   The case's current `tags`.
	 * @param string $status The new `publicatieStatus`.
	 *
	 * @return list<string>
	 *
	 * @spec openspec/changes/case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	public static function tagged(mixed $tags, string $status): array {
		$kept = array_filter(
			(array) $tags,
			static fn (mixed $tag): bool => is_string($tag) === true && str_starts_with($tag, self::TAG_PREFIX) === false
		);

		return [...array_values($kept), self::TAG_PREFIX.$status];
	}//end tagged()

	/**
	 * The entries' values by name.
	 *
	 * @param mixed $properties The case's `properties`.
	 *
	 * @return array<string, mixed>
	 */
	private static function values(mixed $properties): array {
		$values = [];
		foreach ((array) $properties as $entry) {
			if (is_array($entry) === true && is_string($entry['name'] ?? null) === true) {
				$values[$entry['name']] = ($entry['value'] ?? null);
			}
		}

		return $values;
	}//end values()

	/**
	 * The approved proposal, when a reviewer approved one with a title and a body.
	 *
	 * @param array<string, mixed> $values The entries' values.
	 *
	 * @return array{title: string, body: string}|null
	 */
	private static function approved(array $values): ?array {
		$proposal = ($values['publicatieVoorstel'] ?? null);
		if (is_string($proposal) === true) {
			$proposal = json_decode($proposal, true);
		}

		if (($values['publicatieGoedgekeurd'] ?? false) !== true || is_array($proposal) === false) {
			return null;
		}

		if (is_string($proposal['title'] ?? null) === false || is_string($proposal['body'] ?? null) === false) {
			return null;
		}

		return ['title' => $proposal['title'], 'body' => $proposal['body']];
	}//end approved()

	/**
	 * Labels from an array or the JSON list the sync stores.
	 *
	 * @param mixed $value The entry value.
	 *
	 * @return list<string>
	 */
	private static function labels(mixed $value): array {
		if (is_string($value) === true) {
			$value = json_decode($value, true);
		}

		return array_values(array_filter((array) $value, 'is_string'));
	}//end labels()

	/**
	 * A non-empty string, or null.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string|null
	 */
	private static function text(mixed $value): ?string {
		if (is_string($value) === false || trim($value) === '') {
			return null;
		}

		return $value;
	}//end text()
}//end class

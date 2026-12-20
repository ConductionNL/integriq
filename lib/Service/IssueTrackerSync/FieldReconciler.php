<?php

/**
 * Reconciles one synced field pair: the later write wins and the losing value is kept.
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
 * Compares each field's stored hash of the last synced value with both sides (REQ-ITS-006). When
 * only one side changed, that side is copied; when both changed to different values, the later
 * change wins and the result names the losing value and both times, for the case's audit trail as
 * an `issue-sync.conflict` entry. Pure: no I/O, so the caller decides where hashes and entries go.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-later-write-wins-per-field-and-the-loser-is-kept-req-its-006
 */
final class FieldReconciler {
	/**
	 * Nothing to copy.
	 */
	public const NONE = 'none';

	/**
	 * Copy the issue's value to the case.
	 */
	public const TO_CASE = 'to-case';

	/**
	 * Copy the case's value to the issue.
	 */
	public const TO_ISSUE = 'to-issue';

	/**
	 * The hash a synced value is stored as.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string The SHA-256 of its JSON form.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-later-write-wins-per-field-and-the-loser-is-kept-req-its-006
	 */
	public static function hash(mixed $value): string {
		return hash(algo: 'sha256', data: json_encode(value: $value, flags: JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
	}//end hash()

	/**
	 * The decision for every field either side carries.
	 *
	 * @param array<string, string> $synced The hash of the last synced value per field.
	 * @param array<string, mixed>  $sides  `case` and `issue`, each `{values: array<string, mixed>, at: int}`: values and change time.
	 *
	 * @return array<string, array{action: string, value: mixed, conflict: array<string, mixed>|null}> Per field.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-later-write-wins-per-field-and-the-loser-is-kept-req-its-006
	 */
	public function reconcile(array $synced, array $sides): array {
		$decisions = [];
		foreach (array_keys($sides['case']['values'] + $sides['issue']['values']) as $field) {
			$pair = [
				'field' => (string) $field,
				'synced' => ($synced[$field] ?? null),
				'case' => ($sides['case']['values'][$field] ?? null),
				'issue' => ($sides['issue']['values'][$field] ?? null),
			];
			$decisions[$field] = self::decide(pair: $pair, times: ['case' => $sides['case']['at'], 'issue' => $sides['issue']['at']]);
		}

		return $decisions;
	}//end reconcile()

	/**
	 * The decision for one field.
	 *
	 * @param array{field: string, synced: string|null, case: mixed, issue: mixed} $pair  The field, its last synced hash and both values.
	 * @param array{case: int, issue: int}                                          $times Both sides' change times.
	 *
	 * @return array{action: string, value: mixed, conflict: array<string, mixed>|null}
	 */
	private static function decide(array $pair, array $times): array {
		$caseChanged  = self::changed(value: $pair['case'], synced: $pair['synced']);
		$issueChanged = self::changed(value: $pair['issue'], synced: $pair['synced']);
		if ($caseChanged === false && $issueChanged === false) {
			return ['action' => self::NONE, 'value' => $pair['case'], 'conflict' => null];
		}

		if ($caseChanged === $issueChanged) {
			return self::bothChanged(pair: $pair, times: $times);
		}

		if ($caseChanged === true) {
			return ['action' => self::TO_ISSUE, 'value' => $pair['case'], 'conflict' => null];
		}

		return ['action' => self::TO_CASE, 'value' => $pair['issue'], 'conflict' => null];
	}//end decide()

	/**
	 * Both sides changed: to the same value is nothing to do, else the later side wins.
	 *
	 * @param array{field: string, synced: string|null, case: mixed, issue: mixed} $pair  The field and both values.
	 * @param array{case: int, issue: int}                                          $times Both sides' change times.
	 *
	 * @return array{action: string, value: mixed, conflict: array<string, mixed>|null}
	 */
	private static function bothChanged(array $pair, array $times): array {
		if (self::hash(value: $pair['case']) === self::hash(value: $pair['issue'])) {
			return ['action' => self::NONE, 'value' => $pair['case'], 'conflict' => null];
		}

		return self::laterWins(pair: $pair, times: $times);
	}//end bothChanged()

	/**
	 * Both sides changed to different values: the later one wins, the loser goes in the conflict entry.
	 *
	 * @param array{field: string, synced: string|null, case: mixed, issue: mixed} $pair  The field and both values.
	 * @param array{case: int, issue: int}                                          $times Both sides' change times.
	 *
	 * @return array{action: string, value: mixed, conflict: array<string, mixed>}
	 */
	private static function laterWins(array $pair, array $times): array {
		$conflict = [
			'type' => 'issue-sync.conflict',
			'field' => $pair['field'],
			'case' => ['value' => $pair['case'], 'at' => $times['case']],
			'issue' => ['value' => $pair['issue'], 'at' => $times['issue']],
			'lost' => 'case',
		];
		if ($times['case'] > $times['issue']) {
			$conflict['lost'] = 'issue';
			return ['action' => self::TO_ISSUE, 'value' => $pair['case'], 'conflict' => $conflict];
		}

		return ['action' => self::TO_CASE, 'value' => $pair['issue'], 'conflict' => $conflict];
	}//end laterWins()

	/**
	 * Whether a side's value differs from the last synced one; a side without the field counts as
	 * unchanged while the field was never synced.
	 *
	 * @param mixed       $value  The side's value.
	 * @param string|null $synced The last synced hash, or null when the field was never synced.
	 *
	 * @return boolean True when the side changed.
	 */
	private static function changed(mixed $value, ?string $synced): bool {
		if ($synced === null) {
			return $value !== null;
		}

		return self::hash(value: $value) !== $synced;
	}//end changed()
}//end class

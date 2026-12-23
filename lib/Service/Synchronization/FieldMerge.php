<?php

/**
 * A three-way merge per field between a source record and its target, against the hashes of the last sync.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Synchronization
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

namespace OCA\Integriq\Service\Synchronization;

use DateTimeImmutable;
use Exception;
use InvalidArgumentException;

/**
 * Decides per field which side's value both sides end up with.
 *
 * The base is the contract's `fieldHashes`: per field the hash of the value both
 * sides agreed on at the last sync. A side whose value hashes differently changed.
 * One side changed: it wins. Both changed to the same value: nothing to do (an
 * echo of a write this sync made). Both changed to different values: the later
 * change wins, the earlier one on a tie of the target side, and the decision
 * carries a conflict for the audit trail. A field never synced counts as changed
 * on a side that has a value. The direction limits which side may be written: a
 * decision for the other side is kept as unchanged.
 *
 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-three-way-field-merge-decides-which-side-wins-req-fss-006
 */
final class FieldMerge {

	/**
	 * Neither side needs a write.
	 */
	public const UNCHANGED = 'unchanged';

	/**
	 * The source value goes to the target.
	 */
	public const TO_TARGET = 'toTarget';

	/**
	 * The target value goes to the source.
	 */
	public const TO_SOURCE = 'toSource';

	/**
	 * The directions a merge may write in.
	 *
	 * @var list<string>
	 */
	public const DIRECTIONS = ['both', self::TO_TARGET, self::TO_SOURCE];

	/**
	 * The audit trail action of a conflict.
	 */
	public const CONFLICT_ACTION = 'sync.conflict';

	/**
	 * The hash a field's agreed value is stored under: sha256 over its JSON.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string The hex hash.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-three-way-field-merge-decides-which-side-wins-req-fss-006
	 */
	public static function hash(mixed $value): string {
		return hash(algo: 'sha256', data: json_encode(value: $value, flags: JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
	}//end hash()

	/**
	 * The decision for every field.
	 *
	 * @param array<string, string|null>         $synced    The agreed hash per field at the last sync.
	 * @param array{source: array, target: array} $values    The source and target value per field.
	 * @param array{source: mixed, target: mixed} $times     When each side last changed: a number or a date string.
	 * @param string                              $direction `both`, `toTarget` or `toSource`.
	 *
	 * @return array<string, array{action: string, value: mixed, conflict: array<string, mixed>|null}> The decisions.
	 *
	 * @throws InvalidArgumentException When the direction is unknown.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-three-way-field-merge-decides-which-side-wins-req-fss-006
	 */
	public function merge(array $synced, array $values, array $times, string $direction='both'): array {
		if (in_array($direction, self::DIRECTIONS, true) === false) {
			throw new InvalidArgumentException(sprintf('Unknown merge direction "%s"; known: %s.', $direction, implode(', ', self::DIRECTIONS)));
		}

		$times     = ['source' => ($times['source'] ?? null), 'target' => ($times['target'] ?? null)];
		$decisions = [];
		foreach (array_keys($values['target'] + $values['source']) as $field) {
			$pair = [
				'field' => (string)$field,
				'synced' => ($synced[$field] ?? null),
				'source' => ($values['source'][$field] ?? null),
				'target' => ($values['target'][$field] ?? null),
			];
			$decisions[$field] = self::directed(decision: self::decide(pair: $pair, times: $times), pair: $pair, direction: $direction);
		}

		return $decisions;
	}//end merge()

	/**
	 * One field's decision.
	 *
	 * @param array{field: string, synced: string|null, source: mixed, target: mixed} $pair  The field's values.
	 * @param array{source: mixed, target: mixed}                                    $times When each side changed.
	 *
	 * @return array{action: string, value: mixed, conflict: array<string, mixed>|null}
	 */
	private static function decide(array $pair, array $times): array {
		$sourceChanged = self::changed(value: $pair['source'], synced: $pair['synced']);
		$targetChanged = self::changed(value: $pair['target'], synced: $pair['synced']);

		if ($sourceChanged === false && $targetChanged === false) {
			return ['action' => self::UNCHANGED, 'value' => $pair['target'], 'conflict' => null];
		}

		if ($sourceChanged === true && $targetChanged === true) {
			return self::bothChanged(pair: $pair, times: $times);
		}

		if ($targetChanged === true) {
			return ['action' => self::TO_SOURCE, 'value' => $pair['target'], 'conflict' => null];
		}

		return ['action' => self::TO_TARGET, 'value' => $pair['source'], 'conflict' => null];
	}//end decide()

	/**
	 * Both sides changed: an equal value is an echo, otherwise the later change wins.
	 *
	 * @param array{field: string, synced: string|null, source: mixed, target: mixed} $pair  The field's values.
	 * @param array{source: mixed, target: mixed}                                    $times When each side changed.
	 *
	 * @return array{action: string, value: mixed, conflict: array<string, mixed>|null}
	 */
	private static function bothChanged(array $pair, array $times): array {
		if (self::hash(value: $pair['source']) === self::hash(value: $pair['target'])) {
			return ['action' => self::UNCHANGED, 'value' => $pair['target'], 'conflict' => null];
		}

		$conflict = [
			'type' => self::CONFLICT_ACTION,
			'field' => $pair['field'],
			'source' => ['value' => $pair['source'], 'at' => $times['source']],
			'target' => ['value' => $pair['target'], 'at' => $times['target']],
			'lost' => 'target',
		];
		if (self::moment(value: $times['target']) > self::moment(value: $times['source'])) {
			$conflict['lost'] = 'source';
			return ['action' => self::TO_SOURCE, 'value' => $pair['target'], 'conflict' => $conflict];
		}

		return ['action' => self::TO_TARGET, 'value' => $pair['source'], 'conflict' => $conflict];
	}//end bothChanged()

	/**
	 * A decision limited to the direction: a write to the other side is kept as unchanged.
	 *
	 * @param array{action: string, value: mixed, conflict: array<string, mixed>|null} $decision  The decision.
	 * @param array{field: string, synced: string|null, source: mixed, target: mixed}  $pair      The field's values.
	 * @param string                                                                    $direction The direction.
	 *
	 * @return array{action: string, value: mixed, conflict: array<string, mixed>|null}
	 */
	private static function directed(array $decision, array $pair, string $direction): array {
		if ($direction === 'both' || $decision['action'] === self::UNCHANGED || $decision['action'] === $direction) {
			return $decision;
		}

		$kept = $pair['target'];
		if ($direction === self::TO_SOURCE) {
			$kept = $pair['source'];
		}

		return ['action' => self::UNCHANGED, 'value' => $kept, 'conflict' => $decision['conflict']];
	}//end directed()

	/**
	 * Whether a value differs from the agreed hash; without a hash, whether it has a value.
	 *
	 * @param mixed       $value  The value.
	 * @param string|null $synced The agreed hash.
	 *
	 * @return bool
	 */
	private static function changed(mixed $value, ?string $synced): bool {
		if ($synced === null) {
			return $value !== null;
		}

		return self::hash(value: $value) !== $synced;
	}//end changed()

	/**
	 * A change time as seconds: a number as is, a date string parsed, anything else earliest.
	 *
	 * @param mixed $value The time.
	 *
	 * @return float The moment.
	 */
	private static function moment(mixed $value): float {
		if (is_int($value) === true || is_float($value) === true) {
			return (float)$value;
		}

		if (is_string($value) === false || trim($value) === '') {
			return -INF;
		}

		if (is_numeric($value) === true) {
			return (float)$value;
		}

		try {
			return (float)(new DateTimeImmutable(trim($value)))->format('U.u');
		} catch (Exception) {
			return -INF;
		}
	}//end moment()
}//end class

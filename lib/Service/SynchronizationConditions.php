<?php

/**
 * A synchronization's `conditions`, as a step-level gate on the generated flow.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The legacy engine screens each source item against `conditions` before its
 * contract is looked up: an item they do not hold for is skipped, earns no
 * target id, and is therefore swept from the target like any item the source
 * no longer returns. OpenRegister's flow engine now lets any step carry a
 * per-item `condition` with `conditionMode: "drop"` (integriq#1969,
 * openregister#14528), which is that screen exactly: put on the first step
 * after `explode`, a dropped item never reaches the contract or the sweep's
 * synced set, and the step's log entry says how many were dropped.
 *
 * Two differences in reading are bridged here, not papered over:
 *
 * - The legacy engine evaluates against the bare source object; the flow item
 *   carries it under `source`. Every `var` path is rewritten onto
 *   `json.source`.
 * - The legacy engine keeps an item when the expression is anything but a
 *   strict `false` (`JsonLogic::apply(...) !== false`, so `null` keeps it);
 *   the flow keeps it only when the expression is truthy. Each condition is
 *   wrapped in `!== false` so the two agree.
 *
 * What cannot be carried over is named instead of guessed at: a path into the
 * legacy flow token, a key with an encoded dot, and operators that rebind
 * `var` inside their own scope.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-a-synchronizations-conditions-become-a-drop-gate-on-the-generated-flow
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

/**
 * Translates `conditions` into a drop gate, or says why it cannot.
 */
final class SynchronizationConditions {

	/**
	 * Where the generated pipeline keeps the source object on each item.
	 *
	 * @var string
	 */
	private const ITEM_ROOT = 'json.source';

	/**
	 * The legacy data root no flow item carries.
	 *
	 * @var string
	 */
	private const FLOW_TOKEN = 'flowToken';

	/**
	 * How the legacy engine encodes a dot inside a key.
	 *
	 * @var string
	 */
	private const ENCODED_DOT = '&#46;';

	/**
	 * JsonLogic operators that rebind `var` inside their own scope.
	 *
	 * @var array<int, string>
	 */
	private const SCOPE_OPERATORS = ['map', 'filter', 'reduce', 'all', 'some', 'none'];

	/**
	 * Whether the synchronization declares any condition at all.
	 *
	 * @param mixed $conditions The synchronization's `conditions`.
	 *
	 * @return boolean True when there is something to evaluate.
	 */
	public function declared(mixed $conditions): bool {
		return ($conditions !== null && $conditions !== []);
	}//end declared()

	/**
	 * What in the conditions cannot be translated.
	 *
	 * @param mixed $conditions The synchronization's `conditions`.
	 *
	 * @return array{scopes: array<int, string>, paths: array<int, string>, shape: bool} What blocks translation.
	 */
	public function problemsIn(mixed $conditions): array {
		$found = ['scopes' => [], 'paths' => []];
		$groups = $this->groups(conditions: $conditions);
		foreach ($groups as $group) {
			$this->collect(logic: $group, found: $found);
		}

		return [
			'scopes' => array_values(array_unique($found['scopes'])),
			'paths' => array_values(array_unique($found['paths'])),
			'shape' => ($this->declared(conditions: $conditions) === true && $groups === []),
		];
	}//end problemsIn()

	/**
	 * Whether {@see self::problemsIn()} found nothing.
	 *
	 * @param mixed $conditions The synchronization's `conditions`.
	 *
	 * @return boolean True when the conditions translate.
	 */
	public function translatable(mixed $conditions): bool {
		$problems = $this->problemsIn(conditions: $conditions);

		return ($problems['scopes'] === [] && $problems['paths'] === [] && $problems['shape'] === false);
	}//end translatable()

	/**
	 * The step keys that gate the first per-item step, or none.
	 *
	 * Only called once {@see self::translatable()} said yes; the generator
	 * refuses the synchronization otherwise.
	 *
	 * @param mixed $conditions The synchronization's `conditions`.
	 *
	 * @return array<string, mixed> `condition` + `conditionMode`, or an empty array.
	 */
	public function gate(mixed $conditions): array {
		if ($this->declared(conditions: $conditions) === false || $this->translatable(conditions: $conditions) === false) {
			return [];
		}

		$rules = [];
		foreach ($this->groups(conditions: $conditions) as $group) {
			$rules[] = ['!==' => [$this->translate(logic: $group), false]];
		}

		$condition = $rules[0];
		if (count($rules) > 1) {
			$condition = ['and' => $rules];
		}

		return ['condition' => $condition, 'conditionMode' => 'drop'];
	}//end gate()

	/**
	 * The conditions as a list of expressions that must all hold.
	 *
	 * The schema types `conditions` as one JsonLogic object or a list of them.
	 * A list nested in a list is flattened, as the legacy engine reads it.
	 *
	 * @param mixed $conditions The synchronization's `conditions`.
	 *
	 * @return array<int, array> The expressions; empty when there are none or the shape is unreadable.
	 */
	private function groups(mixed $conditions): array {
		if (is_array($conditions) === false || $conditions === []) {
			return [];
		}

		if (array_is_list($conditions) === false) {
			return [$conditions];
		}

		$groups = [];
		foreach ($conditions as $group) {
			if (is_array($group) === false) {
				return [];
			}

			$groups = array_merge($groups, $this->groups(conditions: $group));
		}

		return $groups;
	}//end groups()

	/**
	 * Walk an expression, collecting what cannot be translated.
	 *
	 * @param mixed $logic The expression (or sub-expression).
	 * @param array $found Accumulator with `scopes` and `paths`.
	 *
	 * @return void
	 */
	private function collect(mixed $logic, array &$found): void {
		if (is_array($logic) === false) {
			return;
		}

		foreach ($logic as $operator => $operand) {
			if (is_string($operator) === true && in_array($operator, self::SCOPE_OPERATORS, true) === true) {
				$found['scopes'][] = $operator;
			}

			if ($operator === 'var') {
				$path = $this->pathOf(operand: $operand);
				if ($this->pathFor(path: $path) === null) {
					$found['paths'][] = '"' . $path . '"';
				}

				continue;
			}

			$this->collect(logic: $operand, found: $found);
		}
	}//end collect()

	/**
	 * The path a `var` operand names.
	 *
	 * @param mixed $operand `"a.b"` or `["a.b", default]`.
	 *
	 * @return string The path.
	 */
	private function pathOf(mixed $operand): string {
		if (is_array($operand) === true) {
			$operand = ($operand[0] ?? '');
		}

		if (is_scalar($operand) === false) {
			return '';
		}

		return trim((string)$operand);
	}//end pathOf()

	/**
	 * The item path for a legacy path, or null when the item has no equivalent.
	 *
	 * @param string $path The path as the synchronization wrote it.
	 *
	 * @return string|null The flow item path.
	 */
	private function pathFor(string $path): ?string {
		if ($path === self::FLOW_TOKEN || str_starts_with($path, self::FLOW_TOKEN . '.') === true) {
			return null;
		}

		if (str_contains($path, self::ENCODED_DOT) === true) {
			return null;
		}

		if ($path === '') {
			return self::ITEM_ROOT;
		}

		return self::ITEM_ROOT . '.' . $path;
	}//end pathFor()

	/**
	 * The expression with every `var` rewritten onto the flow item.
	 *
	 * @param mixed $logic The expression (or sub-expression).
	 *
	 * @return mixed The rewritten expression.
	 */
	private function translate(mixed $logic): mixed {
		if (is_array($logic) === false) {
			return $logic;
		}

		$translated = [];
		foreach ($logic as $operator => $operand) {
			if ($operator !== 'var') {
				$translated[$operator] = $this->translate(logic: $operand);
				continue;
			}

			if (is_array($operand) === false) {
				$translated[$operator] = $this->pathFor(path: $this->pathOf(operand: $operand));
				continue;
			}

			$operand[0] = $this->pathFor(path: $this->pathOf(operand: $operand));
			$translated[$operator] = $operand;
		}

		return $translated;
	}//end translate()
}//end class

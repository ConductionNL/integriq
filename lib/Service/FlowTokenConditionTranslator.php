<?php

/**
 * Rewrites a legacy branch condition from the FlowToken slots onto a flow item.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * THE TWO DOCUMENTS
 * -----------------
 * The retired step-list runner evaluated a branch condition against four FlowToken
 * slots: `syncInputAmended` and `syncOutputAmended` (both the previous step's
 * result, or the flow's input before any step ran, where `syncOutputAmended`
 * is still empty) and `requestOriginal`/`requestAmended` (the request the run
 * was started for). OpenRegister's engine evaluates an exit condition against
 * `{json, binary, itemIndex, itemCount, context, subject}`. Copied verbatim, a
 * condition on `syncOutputAmended.status` reads a key the engine's document
 * does not have, so it is false on every run and the flow always takes the
 * else, while reporting success.
 *
 * WHERE THE PREVIOUS RESULT LIVES ON THE ITEM
 * -------------------------------------------
 * That depends on the step whose result reaches the branch (its "feed",
 * {@see FlowBranchFeeds}):
 * - the flow's input (no step ran yet) and a `mapping` step: the item's
 *   record itself, `json`;
 * - a `call` step: the node writes its response under `json.response`, as
 *   `status`/`statusMessage`/`headers`/`body` where the runner had
 *   `statusCode`/`statusMessage`/`headers`/`body`.
 * A `synchronization` or `event` result has no faithful counterpart (the node
 * emits one item per synchronised object, the event node writes its own
 * summary), and neither has a feed that differs between paths into the
 * branch. A condition reading the previous result there is refused by name,
 * never approximated: an approximated condition still runs and picks the
 * wrong branch without telling anyone.
 *
 * A `var` path with any other root reads nothing in the runner's document,
 * and reads nothing in the engine's either unless its root is one of the
 * engine's own keys, so it is kept verbatim; a root that would suddenly read
 * an engine key is refused. Sub-scope operators (`map`, `filter`, `reduce`,
 * `all`, `some`, `none`) rebind `var`, and `missing`/`missing_some` name data
 * paths without `var`, so a path rewrite cannot be trusted inside them: they
 * are refused too.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/retire-integriq-flow-schema/specs/flow-orchestration/spec.md#requirement-the-migration-must-translate-branch-conditions-onto-the-engines-item
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

/**
 * Translates FlowToken-slot conditions onto the engine's item, and names what it cannot.
 *
 * @spec openspec/changes/retire-integriq-flow-schema/specs/flow-orchestration/spec.md#requirement-the-migration-must-translate-branch-conditions-onto-the-engines-item
 */
final class FlowTokenConditionTranslator {

	/**
	 * The feed of a branch no step has run before: the flow's input.
	 *
	 * @var string
	 */
	public const FEED_INPUT = 'input';

	/**
	 * The two slots that carry the previous step's result.
	 *
	 * @var array<int, string>
	 */
	private const RESULT_SLOTS = ['syncInputAmended', 'syncOutputAmended'];

	/**
	 * The two slots that carry the request the run was started for.
	 *
	 * @var array<int, string>
	 */
	private const REQUEST_SLOTS = ['requestOriginal', 'requestAmended'];

	/**
	 * The top-level keys of the engine's evaluation document.
	 *
	 * @var array<int, string>
	 */
	private const ENGINE_ROOTS = ['json', 'binary', 'itemIndex', 'itemCount', 'context', 'subject'];

	/**
	 * Operators a path rewrite cannot be trusted inside.
	 *
	 * @var array<int, string>
	 */
	private const UNSAFE_OPERATORS = ['map', 'filter', 'reduce', 'all', 'some', 'none', 'missing', 'missing_some'];

	/**
	 * A `call` result key -> the key the source-call node writes it under.
	 *
	 * @var array<string, string>
	 */
	private const CALL_KEYS = [
		'statusCode' => 'status',
		'statusMessage' => 'statusMessage',
		'headers' => 'headers',
		'body' => 'body',
	];

	/**
	 * Why each part of this condition cannot be translated for this feed.
	 *
	 * An empty list means {@see self::translate()} rewrites the whole tree.
	 *
	 * @param array       $condition The branch's JsonLogic condition.
	 * @param string|null $feed      The step type whose result reaches the branch, {@see self::FEED_INPUT},
	 *                               or null when the paths into the branch disagree.
	 *
	 * @return array<int, string> One phrase per problem, deduplicated, in the order met.
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/specs/flow-orchestration/spec.md#requirement-the-migration-must-translate-branch-conditions-onto-the-engines-item
	 */
	public function problemsIn(array $condition, ?string $feed): array {
		$found = [];
		$this->collect(logic: $condition, feed: $feed, found: $found);

		return array_values(array_unique($found));

	}//end problemsIn()

	/**
	 * The condition, rewritten onto the engine's item.
	 *
	 * Only called once {@see self::problemsIn()} came back empty, so every
	 * path it meets has an answer by construction.
	 *
	 * @param mixed       $logic The condition (or a sub-expression).
	 * @param string|null $feed  The feed, as for {@see self::problemsIn()}.
	 *
	 * @return mixed The rewritten condition.
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/specs/flow-orchestration/spec.md#requirement-the-migration-must-translate-branch-conditions-onto-the-engines-item
	 */
	public function translate(mixed $logic, ?string $feed): mixed {
		if (is_array($logic) === false) {
			return $logic;
		}

		$translated = [];
		foreach ($logic as $operator => $operand) {
			$translated[$operator] = $this->translate(logic: $operand, feed: $feed);
			if ($operator === 'var') {
				$translated[$operator] = $this->translatedVar(operand: $operand, feed: $feed);
			}
		}

		return $translated;

	}//end translate()

	/**
	 * One `var` operand, its path rewritten onto the engine's item.
	 *
	 * @param mixed       $operand The operand: a path, or `[path, default]`.
	 * @param string|null $feed    The feed.
	 *
	 * @return mixed The operand in the same form, path rewritten.
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/specs/flow-orchestration/spec.md#requirement-the-migration-must-translate-branch-conditions-onto-the-engines-item
	 */
	private function translatedVar(mixed $operand, ?string $feed): mixed {
		$path   = $this->pathOf(operand: $operand);
		$engine = ($this->rewrite(path: $path, feed: $feed)['path'] ?? $path);
		if (is_array($operand) === false) {
			return $engine;
		}

		$operand[0] = $engine;

		return $operand;

	}//end translatedVar()

	/**
	 * The path a `var` operand names.
	 *
	 * @param mixed $operand The operand: a path, or `[path, default]`.
	 *
	 * @return string The path.
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/specs/flow-orchestration/spec.md#requirement-the-migration-must-translate-branch-conditions-onto-the-engines-item
	 */
	private function pathOf(mixed $operand): string {
		if (is_array($operand) === true) {
			return (string)($operand[0] ?? '');
		}

		return (string)$operand;

	}//end pathOf()

	/**
	 * Walk a condition, collecting what cannot be translated.
	 *
	 * @param mixed                $logic The condition (or a sub-expression).
	 * @param string|null          $feed  The feed.
	 * @param array<int, string>   $found Accumulator.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/specs/flow-orchestration/spec.md#requirement-the-migration-must-translate-branch-conditions-onto-the-engines-item
	 */
	private function collect(mixed $logic, ?string $feed, array &$found): void {
		if (is_array($logic) === false) {
			return;
		}

		foreach ($logic as $operator => $operand) {
			if (is_string($operator) === true && in_array($operator, self::UNSAFE_OPERATORS, true) === true) {
				$found[] = sprintf('the `%s` operator, inside which a path rewrite cannot be trusted', $operator);
			}

			if ($operator !== 'var') {
				$this->collect(logic: $operand, feed: $feed, found: $found);
				continue;
			}

			$problem = ($this->rewrite(path: $this->pathOf(operand: $operand), feed: $feed)['problem'] ?? null);
			if ($problem !== null) {
				$found[] = $problem;
			}
		}//end foreach

	}//end collect()

	/**
	 * Rewrite one `var` path, or say why it cannot be.
	 *
	 * @param string      $path The path as the legacy condition wrote it.
	 * @param string|null $feed The feed.
	 *
	 * @return array{path?: string, problem?: string} The engine path, or the problem.
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/specs/flow-orchestration/spec.md#requirement-the-migration-must-translate-branch-conditions-onto-the-engines-item
	 */
	private function rewrite(string $path, ?string $feed): array {
		$trimmed  = trim($path);
		$segments = explode('.', $trimmed);
		$root     = $segments[0];
		$rest     = array_slice($segments, 1);

		if (in_array($root, self::REQUEST_SLOTS, true) === true) {
			return ['problem' => sprintf('`%s`, the request the run was started for, which the engine\'s item does not carry', $trimmed)];
		}

		if (in_array($root, self::RESULT_SLOTS, true) === true) {
			return $this->rewriteResult(path: $trimmed, slot: $root, rest: $rest, feed: $feed);
		}

		if ($root === '' || in_array($root, self::ENGINE_ROOTS, true) === true) {
			return ['problem' => sprintf('`%s`, which reads nothing in the runner but would read the engine\'s own `%s`', $trimmed, $root)];
		}

		// Reads nothing in the runner's document and nothing in the engine's.
		return ['path' => $path];

	}//end rewrite()

	/**
	 * Rewrite a path into the previous step's result for this feed.
	 *
	 * @param string             $path The whole path, for messages.
	 * @param string             $slot The slot it starts with.
	 * @param array<int, string> $rest The segments after the slot.
	 * @param string|null        $feed The feed.
	 *
	 * @return array{path?: string, problem?: string} The engine path, or the problem.
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/specs/flow-orchestration/spec.md#requirement-the-migration-must-translate-branch-conditions-onto-the-engines-item
	 */
	private function rewriteResult(string $path, string $slot, array $rest, ?string $feed): array {
		if ($feed === self::FEED_INPUT && $slot === 'syncOutputAmended') {
			return ['problem' => sprintf('`%s` before any step has run, which is always empty in the runner', $path)];
		}

		if ($feed === self::FEED_INPUT || $feed === 'mapping') {
			return ['path' => implode('.', array_merge(['json'], $rest))];
		}

		if ($feed === 'call') {
			$key = ($rest[0] ?? '');
			if (isset(self::CALL_KEYS[$key]) === false) {
				return [
					'problem' => sprintf(
						'`%s`, a part of a call result the source-call node does not write (it writes %s)',
						$path,
						implode(', ', array_keys(self::CALL_KEYS))
					),
				];
			}

			return ['path' => implode('.', array_merge(['json', 'response', self::CALL_KEYS[$key]], array_slice($rest, 1)))];
		}

		if ($feed === null) {
			return ['problem' => sprintf('`%s`, while the paths into this branch carry different step results', $path)];
		}

		return ['problem' => sprintf('`%s`, the result of the %s step before it, which its node does not write in the runner\'s shape', $path, $feed)];

	}//end rewriteResult()
}//end class

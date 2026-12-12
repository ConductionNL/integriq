<?php

/**
 * Which step's result reaches each branch of a legacy flow.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * In the retired step-list runner a branch condition read the result of the last
 * service step that ran before it. Branch and approval steps leave that
 * result alone, so a branch reached through them reads what reached them. On
 * the graph the same holds per path, so this walks every edge into a branch
 * (the sequential one and every branch exit that names it) back to the step
 * that produced the result. When every path agrees, that step's type is the
 * branch's feed; when they disagree the feed is null, and a condition that
 * reads the previous result has no single translation.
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
 * @spec openspec/specs/flow-orchestration/spec.md#requirement-the-migration-must-translate-branch-conditions-onto-the-engines-item
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

/**
 * Pure feed resolution over a flow's sorted steps.
 *
 * @spec openspec/specs/flow-orchestration/spec.md#requirement-the-migration-must-translate-branch-conditions-onto-the-engines-item
 */
final class FlowBranchFeeds {

	/**
	 * Step types that pass the previous result through unchanged.
	 *
	 * @var array<int, string>
	 */
	private const PASS_THROUGH = ['branch', 'approval'];

	/**
	 * The steps, sorted by `order`, keyed by position.
	 *
	 * @var array<int, array>
	 */
	private array $steps;

	/**
	 * Step order -> position in {@see self::$steps}.
	 *
	 * @var array<int, int>
	 */
	private array $positions = [];

	/**
	 * Constructor.
	 *
	 * @param array<int, array> $steps The flow's steps, sorted by `order`, orders unique.
	 */
	public function __construct(array $steps) {
		$this->steps = array_values($steps);
		foreach ($this->steps as $position => $step) {
			$this->positions[(int)($step['order'] ?? 0)] = $position;
		}

	}//end __construct()

	/**
	 * The feed of the step with this order: the type of the step whose result reaches it.
	 *
	 * @param int $order The step's `order`.
	 *
	 * @return string|null The step type, {@see FlowTokenConditionTranslator::FEED_INPUT}, or null when paths disagree.
	 *
	 * @spec openspec/specs/flow-orchestration/spec.md#requirement-the-migration-must-translate-branch-conditions-onto-the-engines-item
	 */
	public function feedOf(int $order): ?string {
		$visited = [$order => true];
		$feeds   = $this->feedsInto(order: $order, visited: $visited);

		if (count($feeds) !== 1) {
			return null;
		}

		return $feeds[0];

	}//end feedOf()

	/**
	 * The distinct results that reach this step over every path into it.
	 *
	 * @param int                $order   The step's `order`.
	 * @param array<int, bool>   $visited Steps already on the walk, so a loop ends.
	 *
	 * @return array<int, string> The distinct feeds.
	 *
	 * @spec openspec/specs/flow-orchestration/spec.md#requirement-the-migration-must-translate-branch-conditions-onto-the-engines-item
	 */
	private function feedsInto(int $order, array &$visited): array {
		$feeds = [];
		foreach ($this->predecessorsOf(order: $order) as $predecessor) {
			if ($predecessor === null) {
				$feeds[] = FlowTokenConditionTranslator::FEED_INPUT;
				continue;
			}

			$type = (string)($this->steps[$this->positions[$predecessor]]['type'] ?? '');
			if (in_array($type, self::PASS_THROUGH, true) === false) {
				$feeds[] = $type;
				// A step with a run-if condition may be skipped, and a skipped
				// step leaves the previous result in place: what reached IT can
				// reach this step too.
				if ($this->runsConditionally(order: $predecessor) === false) {
					continue;
				}
			}

			if (isset($visited[$predecessor]) === true) {
				continue;
			}

			$visited[$predecessor] = true;
			$feeds = array_merge($feeds, $this->feedsInto(order: $predecessor, visited: $visited));
		}

		return array_values(array_unique($feeds));

	}//end feedsInto()

	/**
	 * Whether the step with this order carries a run-if `condition`.
	 *
	 * @param int $order The step's `order`.
	 *
	 * @return boolean True when it may be skipped.
	 *
	 * @spec openspec/specs/flow-orchestration/spec.md#requirement-a-run-if-step-condition-migrates-to-a-skip-gate
	 */
	private function runsConditionally(int $order): bool {
		$step = ($this->steps[$this->positions[$order]] ?? []);

		return empty($step['condition']) === false;
	}//end runsConditionally()

	/**
	 * Every step with an edge into this one; null stands for the trigger.
	 *
	 * @param int $order The step's `order`.
	 *
	 * @return array<int, int|null> The predecessors' orders.
	 *
	 * @spec openspec/specs/flow-orchestration/spec.md#requirement-the-migration-must-translate-branch-conditions-onto-the-engines-item
	 */
	private function predecessorsOf(int $order): array {
		$position = ($this->positions[$order] ?? null);
		if ($position === null) {
			return [];
		}

		$predecessors = [];
		if ($position === 0) {
			$predecessors[] = null;
		}

		$previous = ($this->steps[($position - 1)] ?? null);
		if ($previous !== null && (string)($previous['type'] ?? '') !== 'branch') {
			$predecessors[] = (int)($previous['order'] ?? 0);
		}

		foreach ($this->steps as $candidate => $step) {
			if ((string)($step['type'] ?? '') === 'branch' && in_array($order, $this->branchTargetsOf(position: $candidate), true) === true) {
				$predecessors[] = (int)($step['order'] ?? 0);
			}
		}

		return array_values(array_unique($predecessors, SORT_REGULAR));

	}//end predecessorsOf()

	/**
	 * The orders a branch step's edges lead to, as the translator draws them.
	 *
	 * A conditioned `branches[]` entry with a target, then the default: the
	 * declared `defaultNextStepOrder`, else the next step in order.
	 *
	 * @param int $position The branch step's position.
	 *
	 * @return array<int, int> The targets.
	 *
	 * @spec openspec/specs/flow-orchestration/spec.md#requirement-the-migration-must-translate-branch-conditions-onto-the-engines-item
	 */
	private function branchTargetsOf(int $position): array {
		$step    = $this->steps[$position];
		$targets = [];
		foreach ((array)($step['branches'] ?? []) as $branch) {
			if (is_array($branch) === true && empty($branch['condition']) === false && isset($branch['nextStepOrder']) === true) {
				$targets[] = (int)$branch['nextStepOrder'];
			}
		}

		if (isset($step['defaultNextStepOrder']) === true) {
			$targets[] = (int)$step['defaultNextStepOrder'];
		} elseif (isset($this->steps[($position + 1)]) === true) {
			$targets[] = (int)($this->steps[($position + 1)]['order'] ?? 0);
		}

		return $targets;

	}//end branchTargetsOf()
}//end class

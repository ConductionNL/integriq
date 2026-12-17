<?php

/**
 * Integriq Flow Item Run.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The per-item loop a call node runs: one call per item, the result under the
 * output key, and a failure either raised or, under `onError: continue`,
 * carried on the item as explicit error state.
 *
 * @category Flow
 * @package  OCA\Integriq\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use Closure;
use OCA\OpenRegister\Service\Flow\FlowItems;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs one call per item and applies the step's `onError` policy to each failure.
 *
 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/tasks.md#task-1-flow-node-scaffolding-guarded-registration-shared-helpers
 */
final class FlowItemRun {

	/**
	 * Constructor.
	 *
	 * @param string          $stepId  The step id, named in the error state.
	 * @param string          $onError The step's `onError` policy.
	 * @param string          $output  The json key the result is written to.
	 * @param LoggerInterface $logger  The logger for absorbed failures.
	 * @param string          $node    The node's class name, for the log line.
	 * @param Closure         $failure Builds the exception that stops the step: fn (Throwable): FlowNodeException.
	 */
	public function __construct(
		private readonly string $stepId,
		private readonly string $onError,
		private readonly string $output,
		private readonly LoggerInterface $logger,
		private readonly string $node,
		private readonly Closure $failure
	) {
	}//end __construct()

	/**
	 * Call $perItem for every item and write its result under the output key.
	 *
	 * @param array<int|string, mixed> $items   The node's input items.
	 * @param Closure                  $perItem fn (array $json): mixed, the result of one item.
	 *
	 * @return list<array<string, mixed>> The items, each with its result or its error state.
	 *
	 * @throws FlowNodeException When an item fails and onError is not `continue`.
	 */
	public function run(array $items, Closure $perItem): array {
		$out = [];
		foreach ($items as $index => $item) {
			$item = (array)$item;
			$json = (array)($item[FlowItems::JSON] ?? []);
			try {
				$json[$this->output] = $perItem($json);
			} catch (Throwable $error) {
				$json[FlowNodeSupport::ERROR_KEY] = $this->absorb(error: $error);
			}

			$item[FlowItems::JSON] = $json;
			if (array_key_exists(FlowItems::PAIRED_ITEM, $item) === false) {
				$item[FlowItems::PAIRED_ITEM] = ['item' => $index];
			}

			$out[] = $item;
		}//end foreach

		return $out;
	}//end run()

	/**
	 * Raise a failure, or under `continue` log it and return it as error state.
	 *
	 * @param Throwable $error The failure of one item.
	 *
	 * @return array{failed: true, stepId: string, message: string} The error state.
	 *
	 * @throws FlowNodeException When the `onError` policy does not absorb the failure.
	 */
	private function absorb(Throwable $error): array {
		if ($this->onError !== 'continue') {
			throw ($this->failure)($error);
		}

		$this->logger->warning(
			$this->node.': item failed, carried as error state (onError: continue)',
			['stepId' => $this->stepId, 'exception' => $error]
		);
		return ['failed' => true, 'stepId' => $this->stepId, 'message' => $error->getMessage()];
	}//end absorb()
}//end class

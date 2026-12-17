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
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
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
	 * The step is one array so the run stays a single value: `stepId` (named in
	 * the error state), `onError` (the step's policy), `output` (the json key the
	 * result goes to), `node` (the class name in the log line), `logger`, and
	 * `failure`, which builds the exception that stops the step.
	 *
	 * @param array{stepId: string, onError: string, output: string, node: string, logger: LoggerInterface, failure: Closure} $step The step.
	 */
	public function __construct(private readonly array $step) {
	}//end __construct()

	/**
	 * The run of one node's step: the step id, policy and output key read from the call.
	 *
	 * `$node` names the node: `id` (its node id), `name` (its class name, for the
	 * log line), `output` (its default output key), `logger`, and `failure`,
	 * fn (string $stepId, Throwable $error): FlowNodeException.
	 *
	 * @param FlowNodeCall                                                                               $call The call.
	 * @param array{id: string, name: string, output: string, logger: LoggerInterface, failure: Closure} $node The node.
	 *
	 * @return self The run.
	 */
	public static function of(FlowNodeCall $call, array $node): self {
		$stepId = FlowNodeSupport::stepId(config: $call->config, context: $call->context, nodeId: $node['id']);
		$output = trim((string)($call->config['output'] ?? ''));
		return new self(
			step: [
				'stepId' => $stepId,
				'onError' => FlowNodeSupport::onErrorPolicy(config: $call->config, context: $call->context),
				'output' => ($output === '') ? $node['output'] : $output,
				'node' => $node['name'],
				'logger' => $node['logger'],
				'failure' => fn (Throwable $error): Throwable => ($node['failure'])($stepId, $error),
			]
		);
	}//end of()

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
			$item = $this->one(item: (array)$item, perItem: $perItem);
			if (array_key_exists(FlowItems::PAIRED_ITEM, $item) === false) {
				$item[FlowItems::PAIRED_ITEM] = ['item' => $index];
			}

			$out[] = $item;
		}

		return $out;
	}//end run()

	/**
	 * One item with its result, or its error state under `continue`.
	 *
	 * @param array<string, mixed> $item    The item.
	 * @param Closure              $perItem fn (array $json): mixed.
	 *
	 * @return array<string, mixed> The item with its json updated.
	 *
	 * @throws FlowNodeException When the item fails and onError is not `continue`.
	 */
	private function one(array $item, Closure $perItem): array {
		$json = (array)($item[FlowItems::JSON] ?? []);
		try {
			$json[$this->step['output']] = $perItem($json);
		} catch (Throwable $error) {
			$json[FlowNodeSupport::ERROR_KEY] = $this->absorb(error: $error);
		}

		$item[FlowItems::JSON] = $json;
		return $item;
	}//end one()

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
		if ($this->step['onError'] !== 'continue') {
			throw ($this->step['failure'])($error);
		}

		$this->step['logger']->warning(
			$this->step['node'].': item failed, carried as error state (onError: continue)',
			['stepId' => $this->step['stepId'], 'exception' => $error]
		);
		return ['failed' => true, 'stepId' => $this->step['stepId'], 'message' => $error->getMessage()];
	}//end absorb()
}//end class

<?php

/**
 * Contract of the ContractCommitNode.
 *
 * @category Contract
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
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCA\Integriq\Kernel\FlowNodeIds;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use UnexpectedValueException;

/**
 * Public operations of {@see ContractCommitNode} that other components call.
 */
interface ContractCommitNodeInterface {
	/**
	 * The step type this node answers to.
	 *
	 * FROZEN on `openconnector.*` across the openconnector -> integriq app-id
	 * rename: this value is written into stored flow documents (OpenRegister
	 * objects). Renaming it makes every existing flow reference a node type
	 * nothing answers to.
	 *
	 * @var string
	 */
	public const NODE_ID = FlowNodeIds::CONTRACT_COMMIT;

	/**
	 * The step type.
	 *
	 * @return string The type identifier.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function getId(): string;

	/**
	 * Palette name.
	 *
	 * @return string The display name.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function getDisplayName(): string;

	/**
	 * Palette description.
	 *
	 * @return string The description.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function getDescription(): string;

	/**
	 * Palette icon.
	 *
	 * @return string The icon URL.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function getIcon(): string;

	/**
	 * Whether the node is offered in the given scope.
	 *
	 * @param int $scope The scope constant.
	 *
	 * @return boolean Whether it is available.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function isAvailableForScope(int $scope): bool;

	/**
	 * The node's whole config vocabulary.
	 *
	 * @return array<int, string> The accepted top-level config keys.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function configKeys(): array;

	/**
	 * The fields this node's configuration is edited through.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function configForm(): array;

	/**
	 * Reject a configuration the author cannot have meant, at flow-save time.
	 *
	 * @param array $config The step's authored configuration.
	 *
	 * @return void
	 *
	 * @throws UnexpectedValueException When the configuration is unusable.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function validateConfig(array $config): void;

	/**
	 * Commit the page's contracts in one bulk upsert.
	 *
	 * @param FlowNodeCall $call The input items, the step's configuration and the run context.
	 *
	 * @return array The output items, one per input item, in input order.
	 *
	 * @throws FlowNodeException On an unattributed run, an uncommittable update
	 *                           under `onError: stop`, or a failed bulk upsert.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function execute(FlowNodeCall $call): array;
}

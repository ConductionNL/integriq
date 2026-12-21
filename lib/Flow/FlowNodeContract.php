<?php

/**
 * Operations every Integriq flow node offers.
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

use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use UnexpectedValueException;

/**
 * The palette, configuration and execution operations shared by the node interfaces.
 *
 * Each node interface extends this one and adds its own frozen `NODE_ID`.
 */
interface FlowNodeContract {
	/**
	 * The step type.
	 *
	 * @return string The type identifier.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	public function getId(): string;

	/**
	 * Palette name.
	 *
	 * @return string The display name.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	public function getDisplayName(): string;

	/**
	 * Palette description.
	 *
	 * @return string The description.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	public function getDescription(): string;

	/**
	 * Palette icon.
	 *
	 * @return string The icon URL.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	public function getIcon(): string;

	/**
	 * Whether the node is offered in the given scope.
	 *
	 * @param int $scope The scope constant.
	 *
	 * @return boolean Whether it is available.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	public function isAvailableForScope(int $scope): bool;

	/**
	 * The config vocabulary of the node.
	 *
	 * Naming the vocabulary is what lets the preflight refuse a key this node
	 * would silently ignore.
	 *
	 * @return array<int, string> The accepted top-level config keys.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	public function configKeys(): array;

	/**
	 * The fields this node is edited through.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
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
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	public function validateConfig(array $config): void;

	/**
	 * Run the node over its input items.
	 *
	 * @param FlowNodeCall $call The input items, the step's configuration and the run context.
	 *
	 * @return array The output items.
	 *
	 * @throws FlowNodeException When the node fails and its policy is `stop`.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	public function execute(FlowNodeCall $call): array;
}

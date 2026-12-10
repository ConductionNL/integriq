<?php

/**
 * Contract of the ResolveReferencesNode.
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
 * Public operations of {@see ResolveReferencesNode} that other components call.
 */
interface ResolveReferencesNodeInterface {
	/**
	 * The step type this node answers to; stored in flow documents, so frozen.
	 *
	 * @var string
	 */
	public const NODE_ID = FlowNodeIds::RESOLVE_REFERENCES;

	/**
	 * Reject a configuration the author cannot have meant, at flow-save time.
	 *
	 * @param array $config The step's authored configuration.
	 *
	 * @return void
	 *
	 * @throws UnexpectedValueException When the configuration is unusable.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-embedded-origin-references-are-resolved-to-target-ids-in-a-generated-flow
	 */
	public function validateConfig(array $config): void;

	/**
	 * Rewrite the embedded origin references of every item.
	 *
	 * @param FlowNodeCall $call The input items, the step's configuration and the run context.
	 *
	 * @return array The output items, one per input item.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-embedded-origin-references-are-resolved-to-target-ids-in-a-generated-flow
	 */
	public function execute(FlowNodeCall $call): array;
}//end interface

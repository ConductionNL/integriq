<?php

/**
 * An agent's action was refused before anything ran.
 *
 * @category Service
 * @package  OCA\Integriq\Service\AgentTools
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-107--run-replay-and-discard-must-be-two-phase-with-a-server-verified-human-approval-bound-to-the-batch
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\AgentTools;

use RuntimeException;

/**
 * Carries a short machine reason (for example `binding-mismatch`) so the audit
 * record and the agent both see why, and nothing about what was not run.
 *
 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-107--run-replay-and-discard-must-be-two-phase-with-a-server-verified-human-approval-bound-to-the-batch
 */
class AgentActionRefusedException extends RuntimeException {

	/**
	 * Build the refusal.
	 *
	 * @param string $reason A short machine reason.
	 *
	 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-107--run-replay-and-discard-must-be-two-phase-with-a-server-verified-human-approval-bound-to-the-batch
	 */
	public function __construct(public readonly string $reason) {
		parent::__construct(message: 'Refused: ' . $reason);
	}//end __construct()
}//end class

<?php

/**
 * Unit tests for BatchApproval: which staged batch to run and on which approval.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Mcp
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Mcp;

use OCA\Integriq\Mcp\BatchApproval;
use PHPUnit\Framework\TestCase;

/**
 * A call is phase 1 until it names a staged batch.
 *
 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-107--run-replay-and-discard-must-be-two-phase-with-a-server-verified-human-approval-bound-to-the-batch
 */
final class BatchApprovalTest extends TestCase {

	/**
	 * No batch id, or an empty one, means the batch is still to be staged.
	 *
	 * @return void
	 */
	public function testNoBatchNamedIsFirstPhase(): void {
		$this->assertTrue(condition: (new BatchApproval(proposalId: null, approvalId: null))->isFirstPhase());
		$this->assertTrue(condition: (new BatchApproval(proposalId: '', approvalId: 'a1'))->isFirstPhase());
	}//end testNoBatchNamedIsFirstPhase()

	/**
	 * A named batch is phase 2, and both ids are kept as given.
	 *
	 * @return void
	 */
	public function testNamedBatchIsSecondPhaseAndKeepsIds(): void {
		$approval = new BatchApproval(proposalId: 'p1', approvalId: 'a1');

		$this->assertFalse(condition: $approval->isFirstPhase());
		$this->assertSame(expected: 'p1', actual: $approval->proposalId);
		$this->assertSame(expected: 'a1', actual: $approval->approvalId);
	}//end testNamedBatchIsSecondPhaseAndKeepsIds()
}//end class

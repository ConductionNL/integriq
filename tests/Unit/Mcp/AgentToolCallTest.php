<?php

/**
 * Unit tests for AgentToolCall: the record of who called which tool on which ids.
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

use OCA\Integriq\Mcp\AgentToolCall;
use OCP\IUser;
use PHPUnit\Framework\TestCase;

/**
 * A call starts with its tool and granting user, no agent and no ids; the audit trail fills in the rest.
 *
 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-108--every-invocation-including-refusals-must-be-attributed-to-the-agent-principal-in-the-audit-trail
 */
final class AgentToolCallTest extends TestCase {

	/**
	 * The tool and the granting user are kept as given, and nothing else is attributed yet.
	 *
	 * @return void
	 */
	public function testStartsWithToolAndUserAndNoAgentOrIds(): void {
		$user = $this->createStub(originalClassName: IUser::class);

		$call = new AgentToolCall(tool: 'integriq_contract_match', user: $user);

		$this->assertSame(expected: 'integriq_contract_match', actual: $call->tool);
		$this->assertSame(expected: $user, actual: $call->user);
		$this->assertNull(actual: $call->agentId);
		$this->assertSame(expected: [], actual: $call->ids);
	}//end testStartsWithToolAndUserAndNoAgentOrIds()

	/**
	 * The acting agent and the target ids can be attributed after the call is made.
	 *
	 * @return void
	 */
	public function testTheAgentAndTheTargetIdsCanBeAttributed(): void {
		$call = new AgentToolCall(tool: 'integriq_contract_match', user: $this->createStub(originalClassName: IUser::class));

		$call->agentId = 'agent-7';
		$call->ids     = ['case-1', 'case-2'];

		$this->assertSame(expected: 'agent-7', actual: $call->agentId);
		$this->assertSame(expected: ['case-1', 'case-2'], actual: $call->ids);
	}//end testTheAgentAndTheTargetIdsCanBeAttributed()

	/**
	 * Two calls never share their target ids.
	 *
	 * @return void
	 */
	public function testCallsDoNotShareTheirIds(): void {
		$user  = $this->createStub(originalClassName: IUser::class);
		$first = new AgentToolCall(tool: 'a', user: $user);
		$other = new AgentToolCall(tool: 'b', user: $user);

		$first->ids[] = 'case-1';

		$this->assertSame(expected: [], actual: $other->ids);
	}//end testCallsDoNotShareTheirIds()

	/**
	 * The tool and the user are fixed once the call exists.
	 *
	 * @return void
	 */
	public function testToolAndUserAreReadOnly(): void {
		$call = new AgentToolCall(tool: 'a', user: $this->createStub(originalClassName: IUser::class));

		$this->expectException(exception: \Error::class);
		$call->tool = 'b';
	}//end testToolAndUserAreReadOnly()
}//end class

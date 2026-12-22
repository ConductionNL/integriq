<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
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

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\ApplyMappingNode;
use OCA\Integriq\Flow\ContractCommitNode;
use OCA\Integriq\Flow\ContractMatchNode;
use OCA\Integriq\Flow\ContractMergeNode;
use OCA\Integriq\Flow\FlowNodeSupport;
use OCA\Integriq\Flow\SourceCallNode;
use OCA\Integriq\Flow\SourcePaginateNode;
use OCA\Integriq\Flow\SourceProbeNode;
use OCA\OpenRegister\Service\Flow\IFlowReadOnly;
use OCA\OpenRegister\Service\Flow\IFlowWriteSimulation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which integriq steps a dry run performs, which it simulates, and the one flag they read.
 *
 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-a-dry-run-performs-the-reading-steps-and-simulates-the-writing-steps-req-fng-003
 */
class DryRunParticipationTest extends TestCase {

	/**
	 * The steps that only read, so a dry run performs them.
	 *
	 * @return array<string, array{class-string}>
	 */
	public static function readers(): array {
		return [
			'apply-mapping' => [ApplyMappingNode::class],
			'contract-match' => [ContractMatchNode::class],
			'source-paginate' => [SourcePaginateNode::class],
			'source-probe' => [SourceProbeNode::class],
		];
	}//end readers()

	/**
	 * The steps that write, so a dry run simulates them.
	 *
	 * @return array<string, array{class-string}>
	 */
	public static function writers(): array {
		return [
			'source-call' => [SourceCallNode::class],
			'contract-commit' => [ContractCommitNode::class],
			'contract-merge' => [ContractMergeNode::class],
		];
	}//end writers()

	/**
	 * A reading step declares it only reads, and does not also claim to simulate.
	 *
	 * @param class-string $class The node class.
	 *
	 * @return void
	 */
	#[DataProvider('readers')]
	public function testAReaderIsPerformed(string $class): void {
		$this->assertContains(IFlowReadOnly::class, class_implements($class));
		$this->assertNotContains(IFlowWriteSimulation::class, class_implements($class));
	}//end testAReaderIsPerformed()

	/**
	 * A writing step is simulated, never performed as a reader.
	 *
	 * @param class-string $class The node class.
	 *
	 * @return void
	 */
	#[DataProvider('writers')]
	public function testAWriterIsSimulated(string $class): void {
		$this->assertContains(IFlowWriteSimulation::class, class_implements($class));
		$this->assertNotContains(IFlowReadOnly::class, class_implements($class));
	}//end testAWriterIsSimulated()

	/**
	 * The dry-run flag is OpenRegister's: its mode key, and the older payload key read as the same flag.
	 *
	 * @return void
	 */
	public function testTheFlagIsOpenRegistersOne(): void {
		$this->assertTrue(FlowNodeSupport::isDryRun(context: ['mode' => 'dry-run']));
		$this->assertTrue(FlowNodeSupport::isDryRun(context: ['dryRun' => true]));
		$this->assertFalse(FlowNodeSupport::isDryRun(context: ['mode' => 'run']));
		$this->assertFalse(FlowNodeSupport::isDryRun(context: ['dryRun' => 'yes']));
		$this->assertFalse(FlowNodeSupport::isDryRun(context: []));
	}//end testTheFlagIsOpenRegistersOne()
}//end class

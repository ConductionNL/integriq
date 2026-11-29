<?php

/**
 * Unit tests for EngineFlowRunner.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use JsonSerializable;
use OCA\Integriq\Exception\EngineFlowRefusedException;
use OCA\Integriq\Service\EngineFlowRunner;
use OCA\OpenRegister\Exception\FlowRunRefused;
use OCA\OpenRegister\Service\Flow\FlowService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * A manual run goes to OpenRegister's FlowService; a missing flow answers null; a refusal keeps its status.
 */
class EngineFlowRunnerTest extends TestCase {

	/**
	 * A runner over a container that answers the given flow service.
	 *
	 * @param FlowService $flows The flow service the container returns.
	 *
	 * @return EngineFlowRunner
	 */
	private function runnerOver(FlowService $flows): EngineFlowRunner {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(EngineFlowRunner::FLOW_SERVICE_CLASS)->willReturn($flows);

		return new EngineFlowRunner(container: $container);
	}//end runnerOver()

	/**
	 * The run is started inline, as the manual trigger, with the caller's context.
	 *
	 * @return void
	 */
	public function testRunsTheFlowInlineAsAManualRun(): void {
		$run = new class implements JsonSerializable {
			/**
			 * The serialised run.
			 *
			 * @return array
			 */
			public function jsonSerialize(): array {
				return ['uuid' => 'run-1', 'status' => 'completed'];
			}
		};

		$flows = $this->createMock(FlowService::class);
		$flows->expects($this->once())
			->method('run')
			->with('flow-1', [], ['triggerSource' => 'manual'], true, 'manual')
			->willReturn($run);

		$result = $this->runnerOver(flows: $flows)->runManually(flowId: 'flow-1', context: ['triggerSource' => 'manual']);

		$this->assertSame(['uuid' => 'run-1', 'status' => 'completed'], $result);
	}//end testRunsTheFlowInlineAsAManualRun()

	/**
	 * A flow OpenRegister does not have answers null, so the caller can fall back.
	 *
	 * @return void
	 */
	public function testAnUnknownFlowAnswersNull(): void {
		$flows = $this->createMock(FlowService::class);
		$flows->method('run')->willThrowException(new DoesNotExistException('No such flow'));

		$this->assertNull($this->runnerOver(flows: $flows)->runManually(flowId: 'legacy-flow'));
	}//end testAnUnknownFlowAnswersNull()

	/**
	 * An empty id never reaches the engine.
	 *
	 * @return void
	 */
	public function testAnEmptyIdNeverReachesTheEngine(): void {
		$flows = $this->createMock(FlowService::class);
		$flows->expects($this->never())->method('run');

		$this->assertNull($this->runnerOver(flows: $flows)->runManually(flowId: '  '));
	}//end testAnEmptyIdNeverReachesTheEngine()

	/**
	 * A run the caller may not start is a 403 with the engine's reason.
	 *
	 * @return void
	 */
	public function testARefusedRunKeepsItsReasonAsA403(): void {
		$flows = $this->createMock(FlowService::class);
		$flows->method('run')->willThrowException(new FlowRunRefused('This flow has no owner'));

		try {
			$this->runnerOver(flows: $flows)->runManually(flowId: 'flow-1');
			$this->fail('A refused run must throw');
		} catch (EngineFlowRefusedException $e) {
			$this->assertSame(403, $e->getHttpStatus());
			$this->assertSame('This flow has no owner', $e->getMessage());
			$this->assertInstanceOf(FlowRunRefused::class, $e->getPrevious());
		}
	}//end testARefusedRunKeepsItsReasonAsA403()

	/**
	 * An exception the engine does not document as a refusal is a 500.
	 *
	 * @return void
	 */
	public function testAnUndocumentedFailureIsA500(): void {
		$flows = $this->createMock(FlowService::class);
		$flows->method('run')->willThrowException(new RuntimeException('database gone'));

		try {
			$this->runnerOver(flows: $flows)->runManually(flowId: 'flow-1');
			$this->fail('A failing run must throw');
		} catch (EngineFlowRefusedException $e) {
			$this->assertSame(500, $e->getHttpStatus());
		}
	}//end testAnUndocumentedFailureIsA500()

	/**
	 * A container that cannot build the flow service answers null rather than failing.
	 *
	 * @return void
	 */
	public function testAContainerWithoutTheFlowServiceAnswersNull(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException('not registered'));

		$this->assertNull((new EngineFlowRunner(container: $container))->runManually(flowId: 'flow-1'));
	}//end testAContainerWithoutTheFlowServiceAnswersNull()
}//end class

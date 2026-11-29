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
use OCA\Integriq\Service\FlowRunnerServiceInterface;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Exception\FlowRunRefused;
use OCA\OpenRegister\Service\Flow\FlowService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * A manual run goes to OpenRegister's FlowService; an id it lacks runs as a legacy flow; a refusal keeps its status.
 */
class EngineFlowRunnerTest extends TestCase {

	/**
	 * The legacy runner the fallback asks.
	 *
	 * @var FlowRunnerServiceInterface&MockObject
	 */
	private $legacyRunner;

	/**
	 * Set up fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->legacyRunner = $this->createMock(originalClassName: FlowRunnerServiceInterface::class);

	}//end setUp()

	/**
	 * A runner over a container that answers the given flow service.
	 *
	 * @param FlowService $flows The flow service the container returns.
	 *
	 * @return EngineFlowRunner
	 */
	private function runnerOver(FlowService $flows): EngineFlowRunner {
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->with(EngineFlowRunner::FLOW_SERVICE_CLASS)->willReturn($flows);

		return new EngineFlowRunner(container: $container, legacyRunner: $this->legacyRunner);

	}//end runnerOver()

	/**
	 * The run is started inline, as the manual trigger, with the caller's context; no legacy lookup.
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

		$flows = $this->createMock(originalClassName: FlowService::class);
		$flows->expects($this->once())
			->method('run')
			->with('flow-1', [], ['triggerSource' => 'manual'], true, 'manual')
			->willReturn($run);
		$this->legacyRunner->expects($this->never())->method('findFlow');

		$result = $this->runnerOver(flows: $flows)->runManually(flowId: 'flow-1', context: ['triggerSource' => 'manual']);

		$this->assertSame(expected: ['uuid' => 'run-1', 'status' => 'completed'], actual: $result);

	}//end testRunsTheFlowInlineAsAManualRun()

	/**
	 * A flow OpenRegister does not have runs as the legacy integriq flow of that id.
	 *
	 * @return void
	 */
	public function testAnIdTheEngineLacksRunsAsALegacyFlow(): void {
		$flows = $this->createMock(originalClassName: FlowService::class);
		$flows->method('run')->willThrowException(new DoesNotExistException(msg: 'No such flow'));

		$flow = ObjectServiceMockBuilder::objectEntity(test: $this, body: ['name' => 'Legacy flow'], uuid: 'legacy-flow');
		$flowRun = ObjectServiceMockBuilder::objectEntity(test: $this, body: ['status' => 'completed', 'flowId' => 'legacy-flow'], uuid: 'flow-run-1');
		$this->legacyRunner->method('findFlow')->with('legacy-flow')->willReturn($flow);
		$this->legacyRunner->expects($this->once())
			->method('run')
			->with($this->identicalTo($flow), [], 'manual')
			->willReturn($flowRun);

		$result = $this->runnerOver(flows: $flows)->runManually(flowId: 'legacy-flow');

		$this->assertSame(expected: 'completed', actual: $result['status']);

	}//end testAnIdTheEngineLacksRunsAsALegacyFlow()

	/**
	 * A flow neither side has throws DoesNotExistException for the caller's 404.
	 *
	 * @return void
	 */
	public function testAnIdNeitherSideHasIsNotFound(): void {
		$flows = $this->createMock(originalClassName: FlowService::class);
		$flows->method('run')->willThrowException(new DoesNotExistException(msg: 'No such flow'));
		$this->legacyRunner->method('findFlow')->willThrowException(new DoesNotExistException(msg: 'not found'));

		$this->expectException(exception: DoesNotExistException::class);
		$this->runnerOver(flows: $flows)->runManually(flowId: 'missing');

	}//end testAnIdNeitherSideHasIsNotFound()

	/**
	 * An empty id never reaches the engine.
	 *
	 * @return void
	 */
	public function testAnEmptyIdNeverReachesTheEngine(): void {
		$flows = $this->createMock(originalClassName: FlowService::class);
		$flows->expects($this->never())->method('run');
		$this->legacyRunner->method('findFlow')->willThrowException(new DoesNotExistException(msg: 'not found'));

		$this->expectException(exception: DoesNotExistException::class);
		$this->runnerOver(flows: $flows)->runManually(flowId: '  ');

	}//end testAnEmptyIdNeverReachesTheEngine()

	/**
	 * A run the caller may not start is a 403 with the engine's reason, and does not fall back.
	 *
	 * @return void
	 */
	public function testARefusedRunKeepsItsReasonAsA403(): void {
		$flows = $this->createMock(originalClassName: FlowService::class);
		$flows->method('run')->willThrowException(new FlowRunRefused(message: 'This flow has no owner'));
		$this->legacyRunner->expects($this->never())->method('findFlow');

		try {
			$this->runnerOver(flows: $flows)->runManually(flowId: 'flow-1');
			$this->fail(message: 'A refused run must throw');
		} catch (EngineFlowRefusedException $e) {
			$this->assertSame(expected: 403, actual: $e->getHttpStatus());
			$this->assertSame(expected: 'This flow has no owner', actual: $e->getMessage());
			$this->assertInstanceOf(expected: FlowRunRefused::class, actual: $e->getPrevious());
		}

	}//end testARefusedRunKeepsItsReasonAsA403()

	/**
	 * An exception the engine does not document as a refusal is a 500.
	 *
	 * @return void
	 */
	public function testAnUndocumentedFailureIsA500(): void {
		$flows = $this->createMock(originalClassName: FlowService::class);
		$flows->method('run')->willThrowException(new RuntimeException(message: 'database gone'));

		try {
			$this->runnerOver(flows: $flows)->runManually(flowId: 'flow-1');
			$this->fail(message: 'A failing run must throw');
		} catch (EngineFlowRefusedException $e) {
			$this->assertSame(expected: 500, actual: $e->getHttpStatus());
		}

	}//end testAnUndocumentedFailureIsA500()

	/**
	 * A container that cannot build the flow service falls through to the legacy runner.
	 *
	 * @return void
	 */
	public function testAContainerWithoutTheFlowServiceFallsThrough(): void {
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException(message: 'not registered'));
		$this->legacyRunner->expects($this->once())->method('findFlow')
			->willThrowException(new DoesNotExistException(msg: 'not found'));

		$this->expectException(exception: DoesNotExistException::class);
		(new EngineFlowRunner(container: $container, legacyRunner: $this->legacyRunner))->runManually(flowId: 'flow-1');

	}//end testAContainerWithoutTheFlowServiceFallsThrough()
}//end class

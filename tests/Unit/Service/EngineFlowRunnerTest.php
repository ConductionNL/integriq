<?php

/**
 * Unit tests for EngineFlowRunner.
 *
 * OpenRegister's FlowService is a fake here, not a mock of the class: CI runs
 * these tests against the real OpenRegister, whose `run()` is typed to return
 * its `FlowRun` entity, and the runner only ever calls `run()` by name. The
 * fake records the call and answers what the test sets.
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
use OCA\Integriq\Exception\FlowRunException;
use OCA\Integriq\Service\ActingUser;
use OCA\Integriq\Service\EngineFlowRunner;
use OCA\Integriq\Service\FlowRunnerServiceInterface;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Exception\FlowRunRefused;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IL10N;
use OCP\IUser;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Throwable;

/**
 * A manual run goes to OpenRegister's FlowService; an id it lacks runs as a legacy flow; refusals keep their status.
 */
class EngineFlowRunnerTest extends TestCase {

	/**
	 * The legacy runner the fallback asks.
	 *
	 * @var FlowRunnerServiceInterface&MockObject
	 */
	private $legacyRunner;

	/**
	 * Who a run acts as.
	 *
	 * @var ActingUser&MockObject
	 */
	private $actingUser;

	/**
	 * Set up fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->legacyRunner = $this->createMock(originalClassName: FlowRunnerServiceInterface::class);
		$this->actingUser = $this->createMock(originalClassName: ActingUser::class);

	}//end setUp()

	/**
	 * A fake of OpenRegister's FlowService: records each run() call and answers or throws as told.
	 *
	 * @param JsonSerializable|null $run   What run() answers.
	 * @param Throwable|null        $error What run() throws instead.
	 *
	 * @return object
	 */
	private function fakeFlows(?JsonSerializable $run = null, ?Throwable $error = null): object {
		return new class ($run, $error) {
			/**
			 * The arguments of every run() call.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			public array $calls = [];

			/**
			 * Constructor.
			 *
			 * @param JsonSerializable|null $answer What run() answers.
			 * @param Throwable|null        $error  What run() throws instead.
			 */
			public function __construct(private readonly ?JsonSerializable $answer, private readonly ?Throwable $error) {
			}

			/**
			 * OpenRegister's FlowService::run(), recorded.
			 *
			 * @param string $uuid    The flow uuid.
			 * @param array  $subject The run's subject.
			 * @param array  $context Run-level metadata.
			 * @param bool   $sync    Whether to execute inline.
			 * @param string $trigger What started the run.
			 *
			 * @return JsonSerializable|null
			 */
			public function run(string $uuid, array $subject=[], array $context=[], bool $sync=false, string $trigger='manual'): ?JsonSerializable {
				$this->calls[] = ['uuid' => $uuid, 'subject' => $subject, 'context' => $context, 'sync' => $sync, 'trigger' => $trigger];
				if ($this->error !== null) {
					throw $this->error;
				}

				return $this->answer;
			}
		};

	}//end fakeFlows()

	/**
	 * A runner over a container that answers the given flow service (or throws).
	 *
	 * @param object|null $flows The flow service the container returns; null makes it throw.
	 *
	 * @return EngineFlowRunner
	 */
	private function runnerOver(?object $flows): EngineFlowRunner {
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		if ($flows === null) {
			$container->method('get')->willThrowException(new RuntimeException(message: 'not registered'));
		} else {
			$container->method('get')->with(EngineFlowRunner::FLOW_SERVICE_CLASS)->willReturn($flows);
		}

		$l10n = $this->createMock(originalClassName: IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static function (string $text, array $params = []) {
				return vsprintf(format: $text, values: $params);
			}
		);

		return new EngineFlowRunner(container: $container, legacyRunner: $this->legacyRunner, l10n: $l10n, actingUser: $this->actingUser);

	}//end runnerOver()

	/**
	 * A serialisable run with this status.
	 *
	 * @param string $status The run's status.
	 *
	 * @return JsonSerializable
	 */
	private function runWith(string $status): JsonSerializable {
		return new class ($status) implements JsonSerializable {
			/**
			 * Constructor.
			 *
			 * @param string $status The run's status.
			 */
			public function __construct(private readonly string $status) {
			}

			/**
			 * The serialised run.
			 *
			 * @return array
			 */
			public function jsonSerialize(): array {
				return ['uuid' => 'run-1', 'status' => $this->status];
			}
		};

	}//end runWith()

	/**
	 * The engine's own refusal: the caller may not run this flow.
	 *
	 * @return FlowRunRefused
	 */
	private static function refusal(): FlowRunRefused {
		return new FlowRunRefused(verdict: 'no_owner', message: 'This flow has no owner');

	}//end refusal()

	/**
	 * The run is started inline, as the manual trigger, with the caller's context; no legacy lookup.
	 *
	 * @return void
	 */
	public function testRunsTheFlowInlineAsAManualRun(): void {
		$flows = $this->fakeFlows(run: $this->runWith(status: 'completed'));
		$this->legacyRunner->expects($this->never())->method('findFlow');

		$answer = $this->runnerOver(flows: $flows)->runManually(flowId: 'flow-1', context: ['triggerSource' => 'manual']);

		$this->assertSame(expected: ['status' => 200, 'data' => ['uuid' => 'run-1', 'status' => 'completed']], actual: $answer);
		$this->assertSame(
			expected: [['uuid' => 'flow-1', 'subject' => [], 'context' => ['triggerSource' => 'manual'], 'sync' => true, 'trigger' => 'manual']],
			actual: $flows->calls
		);

	}//end testRunsTheFlowInlineAsAManualRun()

	/**
	 * An engine run that ended failed, stopped or dead-lettered answers 500 with the run.
	 *
	 * @return void
	 */
	public function testAFailedEngineRunAnswers500(): void {
		foreach (['failed', 'stopped', 'dead_letter'] as $status) {
			$answer = $this->runnerOver(flows: $this->fakeFlows(run: $this->runWith(status: $status)))->runManually(flowId: 'flow-1');

			$this->assertSame(expected: 500, actual: $answer['status'], message: $status);
			$this->assertSame(expected: $status, actual: $answer['data']['status']);
		}

	}//end testAFailedEngineRunAnswers500()

	/**
	 * A flow OpenRegister does not have runs as the legacy integriq flow of that id.
	 *
	 * @return void
	 */
	public function testAnIdTheEngineLacksRunsAsALegacyFlow(): void {
		$flow = ObjectServiceMockBuilder::objectEntity(test: $this, body: ['name' => 'Legacy flow'], uuid: 'legacy-flow');
		$flowRun = ObjectServiceMockBuilder::objectEntity(test: $this, body: ['status' => 'completed', 'flowId' => 'legacy-flow'], uuid: 'flow-run-1');
		$this->legacyRunner->method('findFlow')->with('legacy-flow')->willReturn($flow);
		$this->legacyRunner->expects($this->once())
			->method('run')
			->with($this->identicalTo(value: $flow), [], 'manual')
			->willReturn($flowRun);

		$answer = $this->runnerOver(flows: $this->fakeFlows(error: new DoesNotExistException(msg: 'No such flow')))
			->runManually(flowId: 'legacy-flow');

		$this->assertSame(expected: 200, actual: $answer['status']);
		$this->assertSame(expected: 'completed', actual: $answer['data']['status']);

	}//end testAnIdTheEngineLacksRunsAsALegacyFlow()

	/**
	 * A flow neither side has answers 404.
	 *
	 * @return void
	 */
	public function testAnIdNeitherSideHasIsA404(): void {
		$this->legacyRunner->method('findFlow')->willThrowException(new DoesNotExistException(msg: 'not found'));

		$answer = $this->runnerOver(flows: $this->fakeFlows(error: new DoesNotExistException(msg: 'No such flow')))
			->runManually(flowId: 'missing');

		$this->assertSame(expected: ['status' => 404, 'data' => ['error' => 'Flow not found']], actual: $answer);

	}//end testAnIdNeitherSideHasIsA404()

	/**
	 * A legacy flow whose definition cannot run answers 422; another legacy failure 500.
	 *
	 * @return void
	 */
	public function testLegacyFailuresKeepTheirStatus(): void {
		$flow = ObjectServiceMockBuilder::objectEntity(test: $this, body: ['name' => 'Legacy flow'], uuid: 'legacy-flow');
		$this->legacyRunner->method('findFlow')->willReturn($flow);
		$this->legacyRunner->method('run')->willReturnOnConsecutiveCalls(
			$this->throwException(exception: new FlowRunException(message: 'duplicate step order')),
			$this->throwException(exception: new RuntimeException(message: 'database gone'))
		);
		$runner = $this->runnerOver(flows: null);

		$this->assertSame(expected: 422, actual: $runner->runManually(flowId: 'legacy-flow')['status']);
		$this->assertSame(
			expected: ['status' => 500, 'data' => ['error' => 'Failed to run flow: database gone'], 'reason' => 'database gone'],
			actual: $runner->runManually(flowId: 'legacy-flow')
		);

	}//end testLegacyFailuresKeepTheirStatus()

	/**
	 * An empty id never reaches the engine.
	 *
	 * @return void
	 */
	public function testAnEmptyIdNeverReachesTheEngine(): void {
		$flows = $this->fakeFlows(run: $this->runWith(status: 'completed'));
		$this->legacyRunner->method('findFlow')->willThrowException(new DoesNotExistException(msg: 'not found'));

		$this->assertSame(expected: 404, actual: $this->runnerOver(flows: $flows)->runManually(flowId: '  ')['status']);
		$this->assertSame(expected: [], actual: $flows->calls);

	}//end testAnEmptyIdNeverReachesTheEngine()

	/**
	 * A run the caller may not start is a 403 with the engine's reason, and does not fall back.
	 *
	 * @return void
	 */
	public function testARefusedRunKeepsItsReasonAsA403(): void {
		$this->legacyRunner->expects($this->never())->method('findFlow');

		$answer = $this->runnerOver(flows: $this->fakeFlows(error: self::refusal()))->runManually(flowId: 'flow-1');

		$this->assertSame(
			expected: ['status' => 403, 'data' => ['error' => 'This flow has no owner'], 'reason' => 'This flow has no owner'],
			actual: $answer
		);

	}//end testARefusedRunKeepsItsReasonAsA403()

	/**
	 * An exception the engine does not document as a refusal is a 500.
	 *
	 * @return void
	 */
	public function testAnUndocumentedFailureIsA500(): void {
		$answer = $this->runnerOver(flows: $this->fakeFlows(error: new RuntimeException(message: 'database gone')))
			->runManually(flowId: 'flow-1');

		$this->assertSame(expected: 500, actual: $answer['status']);

	}//end testAnUndocumentedFailureIsA500()

	/**
	 * A container that cannot build the flow service falls through to the legacy runner.
	 *
	 * @return void
	 */
	public function testAContainerWithoutTheFlowServiceFallsThrough(): void {
		$this->legacyRunner->expects($this->once())->method('findFlow')
			->willThrowException(new DoesNotExistException(msg: 'not found'));

		$this->assertSame(expected: 404, actual: $this->runnerOver(flows: null)->runManually(flowId: 'flow-1')['status']);

	}//end testAContainerWithoutTheFlowServiceFallsThrough()
	/**
	 * A job's run tells the engine and the legacy runner which Integriq path asked.
	 *
	 * @return void
	 */
	public function testTheTriggerSourceReachesBothRunners(): void {
		$flows = $this->fakeFlows(run: $this->runWith(status: 'completed'));

		$answer = $this->runnerOver(flows: $flows)->run(flowId: 'flow-1', triggerSource: 'cron', context: ['jobId' => 'job-1']);

		$this->assertSame(expected: 200, actual: $answer['status']);
		$this->assertSame(expected: ['jobId' => 'job-1', 'triggerSource' => 'cron'], actual: $flows->calls[0]['context']);
		$this->assertSame(expected: 'manual', actual: $flows->calls[0]['trigger']);

		$flow = ObjectServiceMockBuilder::objectEntity(test: $this, body: ['name' => 'Legacy flow'], uuid: 'legacy-flow');
		$flowRun = ObjectServiceMockBuilder::objectEntity(test: $this, body: ['status' => 'completed'], uuid: 'flow-run-1');
		$this->legacyRunner->method('findFlow')->willReturn($flow);
		$this->legacyRunner->expects($this->once())
			->method('run')
			->with($this->identicalTo(value: $flow), [], 'cron')
			->willReturn($flowRun);

		$this->runnerOver(flows: null)->run(flowId: 'legacy-flow', triggerSource: 'cron');

	}//end testTheTriggerSourceReachesBothRunners()

	/**
	 * An endpoint's or event's data reaches the engine as the run's subject, and a legacy run as its input.
	 *
	 * @return void
	 */
	public function testTheSubjectReachesBothRunners(): void {
		$flows = $this->fakeFlows(run: $this->runWith(status: 'completed'));

		$this->runnerOver(flows: $flows)->run(flowId: 'flow-1', triggerSource: 'endpoint', subject: ['foo' => 'bar']);

		$this->assertSame(expected: ['foo' => 'bar'], actual: $flows->calls[0]['subject']);

		$flow = ObjectServiceMockBuilder::objectEntity(test: $this, body: ['name' => 'Legacy flow'], uuid: 'legacy-flow');
		$flowRun = ObjectServiceMockBuilder::objectEntity(test: $this, body: ['status' => 'completed'], uuid: 'flow-run-1');
		$this->legacyRunner->method('findFlow')->willReturn($flow);
		$this->legacyRunner->expects($this->once())
			->method('run')
			->with($this->identicalTo(value: $flow), ['foo' => 'bar'], 'endpoint')
			->willReturn($flowRun);

		$this->runnerOver(flows: null)->run(flowId: 'legacy-flow', triggerSource: 'endpoint', subject: ['foo' => 'bar']);

	}//end testTheSubjectReachesBothRunners()

	/**
	 * A run for a path without a session user runs as the uid an administrator named, inside that identity.
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 *
	 * @return void
	 */
	public function testRunAsUserRunsTheFlowAsTheNamedUser(): void {
		$flows = $this->fakeFlows(run: $this->runWith(status: 'completed'));
		$user = $this->createMock(originalClassName: IUser::class);
		$inside = false;
		$this->actingUser->method('find')->with('flow-operator')->willReturn($user);
		$this->actingUser->expects($this->once())
			->method('runAs')
			->with($this->identicalTo(value: $user))
			->willReturnCallback(
				static function (IUser $as, \Closure $work) use (&$inside) {
					$inside = true;
					$answer = $work();
					$inside = false;
					return $answer;
				}
			);

		$answer = $this->runnerOver(flows: $flows)->runAsUser(
			flowId: 'flow-1',
			triggerSource: 'event',
			runAs: 'flow-operator',
			subject: ['zaak' => 'z-1'],
			context: ['eventMessage' => 'm-1']
		);

		$this->assertSame(expected: 200, actual: $answer['status']);
		$this->assertFalse(condition: $inside);
		$this->assertSame(
			expected: [['uuid' => 'flow-1', 'subject' => ['zaak' => 'z-1'], 'context' => ['eventMessage' => 'm-1', 'triggerSource' => 'event'], 'sync' => true, 'trigger' => 'manual']],
			actual: $flows->calls
		);

	}//end testRunAsUserRunsTheFlowAsTheNamedUser()

	/**
	 * No uid named, or one nobody has, refuses with 422 before the engine is asked: no system context.
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 *
	 * @return void
	 */
	public function testRunAsUserWithoutAUserIsRefused(): void {
		$flows = $this->fakeFlows(run: $this->runWith(status: 'completed'));
		$this->actingUser->method('find')->willReturn(null);
		$this->actingUser->expects($this->never())->method('runAs');
		$runner = $this->runnerOver(flows: $flows);

		$none = $runner->runAsUser(flowId: 'flow-1', triggerSource: 'event', runAs: '  ');
		$gone = $runner->runAsUser(flowId: 'flow-1', triggerSource: 'event', runAs: 'deleted-user');

		$this->assertSame(expected: 422, actual: $none['status']);
		$this->assertSame(expected: 'No user to run the flow as: an administrator sets runAs', actual: $none['reason']);
		$this->assertSame(expected: 422, actual: $gone['status']);
		$this->assertSame(expected: 'The user deleted-user to run the flow as does not exist', actual: $gone['data']['error']);
		$this->assertSame(expected: [], actual: $flows->calls);

	}//end testRunAsUserWithoutAUserIsRefused()
}//end class

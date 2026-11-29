<?php

/**
 * Unit tests for FlowsController — the manual "Run" trigger (REQ-007d).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/flow-orchestration/spec.md#requirement-a-flow-runs-via-cron-endpoint-rule-event-or-manual-trigger-req-007
 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\FlowsController;
use OCA\Integriq\Exception\EngineFlowRefusedException;
use OCA\Integriq\Exception\FlowRunException;
use OCA\Integriq\Service\ActionAuthService;
use OCA\Integriq\Service\EngineFlowRunnerInterface;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * FlowsController::run() answers the run the engine runner reports, and maps its refusals.
 */
class FlowsControllerTest extends TestCase {

	/**
	 * @var EngineFlowRunnerInterface|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $engineFlowRunner;

	/**
	 * @var ActionAuthService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $actionAuth;

	/**
	 * @var FlowsController
	 */
	private FlowsController $controller;

	/**
	 * Set up fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->engineFlowRunner = $this->createMock(originalClassName: EngineFlowRunnerInterface::class);
		$this->actionAuth = $this->createMock(originalClassName: ActionAuthService::class);
		$userSession = $this->createMock(originalClassName: IUserSession::class);
		$l10n = $this->createMock(originalClassName: IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static function (string $text, array $params = []) {
				return vsprintf(format: $text, values: $params);
			}
		);

		$user = $this->createMock(originalClassName: IUser::class);
		$user->method('getUID')->willReturn('alice');
		$userSession->method('getUser')->willReturn($user);

		$this->controller = new FlowsController(
			appName: 'integriq',
			request: $this->createMock(originalClassName: IRequest::class),
			engineFlowRunner: $this->engineFlowRunner,
			actionAuth: $this->actionAuth,
			userSession: $userSession,
			l: $l10n,
		);

	}//end setUp()

	/**
	 * TC-17: a manual run returns 200 with the run's status when it completes,
	 * and the run is started as the manual trigger.
	 *
	 * @return void
	 */
	public function testRunReturnsCompletedFlowRun(): void {
		$this->engineFlowRunner->expects($this->once())
			->method('runManually')
			->with('flow-1', ['triggerSource' => 'manual'])
			->willReturn(['uuid' => 'run-1', 'status' => 'completed']);

		$response = $this->controller->run(id: 'flow-1');

		$this->assertSame(expected: 200, actual: $response->getStatus());
		$this->assertSame(expected: 'completed', actual: $response->getData()['status']);

	}//end testRunReturnsCompletedFlowRun()

	/**
	 * A run ending `stopped`, `failed` or `dead_letter` is surfaced as a 500 —
	 * the flow itself failed, distinct from a transport-level error.
	 *
	 * @return void
	 */
	public function testRunReturnsErrorStatusForAFailedFlowRun(): void {
		$this->engineFlowRunner->method('runManually')->willReturnOnConsecutiveCalls(
			['status' => 'stopped'],
			['status' => 'failed'],
			['status' => 'dead_letter']
		);

		$this->assertSame(expected: 500, actual: $this->controller->run(id: 'flow-1')->getStatus());
		$this->assertSame(expected: 500, actual: $this->controller->run(id: 'flow-1')->getStatus());
		$this->assertSame(expected: 500, actual: $this->controller->run(id: 'flow-1')->getStatus());

	}//end testRunReturnsErrorStatusForAFailedFlowRun()

	/**
	 * A flow neither the engine nor integriq has returns 404.
	 *
	 * @return void
	 */
	public function testRunUnknownFlowReturns404(): void {
		$this->engineFlowRunner->method('runManually')->willThrowException(new DoesNotExistException(msg: 'not found'));

		$this->assertSame(expected: 404, actual: $this->controller->run(id: 'missing-flow')->getStatus());

	}//end testRunUnknownFlowReturns404()

	/**
	 * A legacy flow whose definition cannot run returns 422.
	 *
	 * @return void
	 */
	public function testALegacyDefinitionErrorReturns422(): void {
		$this->engineFlowRunner->method('runManually')->willThrowException(new FlowRunException(message: 'duplicate step order'));

		$this->assertSame(expected: 422, actual: $this->controller->run(id: 'legacy-flow')->getStatus());

	}//end testALegacyDefinitionErrorReturns422()

	/**
	 * An engine refusal answers its own status and reason.
	 *
	 * @return void
	 */
	public function testAnEngineRefusalAnswersItsStatus(): void {
		$this->engineFlowRunner->method('runManually')
			->willThrowException(new EngineFlowRefusedException(message: 'This flow has no published version', httpStatus: 409));

		$response = $this->controller->run(id: 'or-flow-1');

		$this->assertSame(expected: 409, actual: $response->getStatus());
		$this->assertSame(expected: 'This flow has no published version', actual: $response->getData()['error']);

	}//end testAnEngineRefusalAnswersItsStatus()

	/**
	 * A caller outside the `flow.run` action matrix is denied with 403 —
	 * ADR-023 action authorization — and nothing is run.
	 *
	 * @return void
	 */
	public function testRunDeniedByActionMatrixReturns403(): void {
		$this->actionAuth->method('requireAction')->willThrowException(new OCSForbiddenException(message: 'nope'));
		$this->engineFlowRunner->expects($this->never())->method('runManually');

		$this->assertSame(expected: 403, actual: $this->controller->run(id: 'flow-1')->getStatus());

	}//end testRunDeniedByActionMatrixReturns403()
}//end class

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
 * @spec openspec/changes/archive/2026-12-07-retire-integriq-flow-schema/tasks.md#3-retire-the-runner
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\FlowsController;
use OCA\Integriq\Service\ActionAuthService;
use OCA\Integriq\Service\EngineFlowRunnerInterface;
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
	 * Without a logged-in user the run is refused with 401 and nothing runs.
	 *
	 * @return void
	 */
	public function testRunWithoutAUserIsUnauthorized(): void {
		$userSession = $this->createMock(originalClassName: IUserSession::class);
		$userSession->method('getUser')->willReturn(null);
		$l10n = $this->createMock(originalClassName: IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->engineFlowRunner->expects($this->never())->method('runManually');
		$this->actionAuth->expects($this->never())->method('requireAction');

		$controller = new FlowsController(
			appName: 'integriq',
			request: $this->createMock(originalClassName: IRequest::class),
			engineFlowRunner: $this->engineFlowRunner,
			actionAuth: $this->actionAuth,
			userSession: $userSession,
			l: $l10n,
		);
		$response = $controller->run('flow-1');

		$this->assertSame(401, $response->getStatus());
		$this->assertSame(['error' => 'Not authenticated'], $response->getData());
	}//end testRunWithoutAUserIsUnauthorized()

	/**
	 * TC-17: the Run action answers the run the engine runner reports, with its status,
	 * and the run is started as the manual trigger.
	 *
	 * @return void
	 */
	public function testRunAnswersTheRunnersStatusAndRun(): void {
		$this->engineFlowRunner->expects($this->once())
			->method('runManually')
			->with('flow-1', ['triggerSource' => 'manual'])
			->willReturn(['status' => 200, 'data' => ['uuid' => 'run-1', 'status' => 'completed']]);

		$response = $this->controller->run(id: 'flow-1');

		$this->assertSame(expected: 200, actual: $response->getStatus());
		$this->assertSame(expected: 'completed', actual: $response->getData()['status']);

	}//end testRunAnswersTheRunnersStatusAndRun()

	/**
	 * A refusal answers the runner's status and reason.
	 *
	 * @return void
	 */
	public function testARefusalAnswersItsStatus(): void {
		$this->engineFlowRunner->method('runManually')
			->willReturn(['status' => 409, 'data' => ['error' => 'This flow has no published version']]);

		$response = $this->controller->run(id: 'or-flow-1');

		$this->assertSame(expected: 409, actual: $response->getStatus());
		$this->assertSame(expected: 'This flow has no published version', actual: $response->getData()['error']);

	}//end testARefusalAnswersItsStatus()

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

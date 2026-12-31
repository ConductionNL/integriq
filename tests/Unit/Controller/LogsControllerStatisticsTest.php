<?php

/**
 * Unit tests for the level counts of LogsController::statistics.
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
 * @spec openspec/specs/logs-and-statistics/spec.md#scenario-statistics-aggregates-5-levels
 */

declare(strict_types=1);

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit assertion helpers use positional args.

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\LogsController;
use OCA\Integriq\Service\ActionAuthService;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Http;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * One count per level, composed into the per-level keys and the level distribution.
 */
class LogsControllerStatisticsTest extends TestCase {

	/**
	 * The OpenRegister object service.
	 *
	 * @var OrObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $orObjectService;

	/**
	 * Build the collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->orObjectService = $this->createMock(OrObjectService::class);

	}//end setUp()

	/**
	 * Construct the controller with an administrator in the session.
	 *
	 * @return LogsController
	 */
	private function controller(): LogsController {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('tester');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturn('{}');
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('isAdmin')->willReturn(true);
		$groupManager->method('getUserGroupIds')->willReturn([]);

		return new LogsController(
			'integriq',
			$this->createMock(IRequest::class),
			$this->orObjectService,
			$l10n,
			$session,
			new ActionAuthService($appConfig, $groupManager)
		);

	}//end controller()

	/**
	 * Five reads fire, one per level, and each level's total lands in its own key and in the distribution.
	 *
	 * @return void
	 */
	public function testStatisticsAsksOncePerLevelAndComposesTheDistribution(): void {
		$totals = ['error' => 4, 'warning' => 3, 'info' => 2, 'success' => 1, 'debug' => 0];
		$levels = [];
		$this->orObjectService->expects($this->exactly(5))
			->method('findAll')
			->willReturnCallback(
				function (array $config) use ($totals, &$levels): array {
					$level    = $config['filters']['level'];
					$levels[] = $level;
					$this->assertSame('synchronization_log', $config['filters']['schema']);

					return ['results' => [], 'total' => $totals[$level]];
				}
			);

		$response = $this->controller()->statistics();
		$data     = $response->getData();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertEqualsCanonicalizing(['error', 'warning', 'info', 'success', 'debug'], $levels);
		$this->assertSame(4, $data['errorCount']);
		$this->assertSame(3, $data['warningCount']);
		$this->assertSame(2, $data['infoCount']);
		$this->assertSame(1, $data['successCount']);
		$this->assertSame(0, $data['debugCount']);
		$this->assertSame($totals, $data['levelDistribution']);

	}//end testStatisticsAsksOncePerLevelAndComposesTheDistribution()

	/**
	 * Without a `total`, the count is the number of results, so a plain list still counts.
	 *
	 * @return void
	 */
	public function testALevelAnsweredWithoutATotalIsCountedFromItsResults(): void {
		$this->orObjectService->method('findAll')->willReturn(['results' => [['id' => 'a'], ['id' => 'b']]]);

		$data = $this->controller()->statistics()->getData();

		$this->assertSame(2, $data['errorCount']);
		$this->assertSame(2, $data['levelDistribution']['debug']);

	}//end testALevelAnsweredWithoutATotalIsCountedFromItsResults()

	/**
	 * A failing read answers 500 with the message, not a half-filled distribution.
	 *
	 * @return void
	 */
	public function testAFailedReadAnswers500(): void {
		$this->orObjectService->method('findAll')->willThrowException(new \RuntimeException('down'));

		$response = $this->controller()->statistics();

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame(['error' => 'Could not fetch statistics'], $response->getData());

	}//end testAFailedReadAnswers500()

}//end class

<?php

/**
 * Tests for the RemoveRetiredActions repair step.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\Integriq\Repair\RemoveRetiredActions;
use OCA\Integriq\Service\ActionAuthServiceInterface;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The step drops the retired rows and nothing else (integriq#1219).
 */
class RemoveRetiredActionsTest extends TestCase {

	/**
	 * The retired rows go, a customised row stays as it is.
	 *
	 * @return void
	 */
	public function testRetiredRowsGoAndOthersStay(): void {
		$auth = $this->createMock(ActionAuthServiceInterface::class);
		$auth->method('getMatrix')->willReturn([
			'job.logs' => ['admin'],
			'synchronization.logs-export' => ['admin', 'auditors'],
			'job.run' => ['admin', 'operators'],
		]);
		$auth->expects($this->once())->method('setMatrix')->with(['job.run' => ['admin', 'operators']]);

		(new RemoveRetiredActions($auth, $this->createMock(LoggerInterface::class)))->run($this->createMock(IOutput::class));
	}//end testRetiredRowsGoAndOthersStay()

	/**
	 * A matrix without the rows, as on a fresh install, is not written.
	 *
	 * @return void
	 */
	public function testAMatrixWithoutTheRowsIsLeftAlone(): void {
		$auth = $this->createMock(ActionAuthServiceInterface::class);
		$auth->method('getMatrix')->willReturn(['job.run' => ['admin']]);
		$auth->expects($this->never())->method('setMatrix');

		(new RemoveRetiredActions($auth, $this->createMock(LoggerInterface::class)))->run($this->createMock(IOutput::class));
	}//end testAMatrixWithoutTheRowsIsLeftAlone()

	/**
	 * A failure is logged and never stops the upgrade.
	 *
	 * @return void
	 */
	public function testAFailureIsLoggedNotRaised(): void {
		$auth = $this->createMock(ActionAuthServiceInterface::class);
		$auth->method('getMatrix')->willThrowException(new RuntimeException('config down'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');

		(new RemoveRetiredActions($auth, $logger))->run($this->createMock(IOutput::class));
	}//end testAFailureIsLoggedNotRaised()

	/**
	 * No retired action is still in the seed, and every seeded action has a label and an area.
	 *
	 * @return void
	 */
	public function testTheSeedNoLongerCarriesTheRetiredActions(): void {
		$seed = json_decode((string)file_get_contents(__DIR__ . '/../../../lib/actions.seed.json'), true);

		foreach (RemoveRetiredActions::RETIRED_ACTIONS as $action) {
			$this->assertArrayNotHasKey($action, $seed['actions']);
			$this->assertArrayNotHasKey($action, $seed['labels']);
			$this->assertArrayNotHasKey($action, $seed['areas']);
		}

		$actions = array_keys($seed['actions']);
		$labels = array_keys($seed['labels']);
		$areas = array_keys($seed['areas']);
		sort($actions);
		sort($labels);
		sort($areas);
		$this->assertSame($actions, $labels);
		$this->assertSame($actions, $areas);
	}//end testTheSeedNoLongerCarriesTheRetiredActions()

	/**
	 * The step names itself for the upgrade output.
	 *
	 * @return void
	 */
	public function testTheStepNamesWhatItRemoves(): void {
		$step = new RemoveRetiredActions($this->createMock(ActionAuthServiceInterface::class), $this->createMock(LoggerInterface::class));

		$this->assertSame('Remove the actions of the retired job, synchronization and mapping pages from the action matrix', $step->getName());
	}//end testTheStepNamesWhatItRemoves()
}//end class

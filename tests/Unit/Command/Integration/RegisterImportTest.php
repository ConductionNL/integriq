<?php

/**
 * Tests for the integriq:register:import command and its console output.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Command\Integration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Command\Integration;

use OCA\Integriq\Command\Integration\ConsoleRepairOutput;
use OCA\Integriq\Command\Integration\RegisterImport;
use OCA\Integriq\Repair\InitializeRegister;
use OCA\Integriq\Repair\InitializeRegisterInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The command runs the repair step, forced on request.
 */
class RegisterImportTest extends TestCase {

	/**
	 * Without --force the step itself runs; with it, its forced copy runs.
	 *
	 * @return void
	 */
	public function testItRunsTheStepAndItsForcedCopyOnRequest(): void {
		$forced = $this->createMock(InitializeRegisterInterface::class);
		$forced->expects($this->once())->method('run');

		$step = $this->createMock(InitializeRegisterInterface::class);
		$step->method('forced')->willReturn($forced);
		$step->expects($this->once())->method('run');

		$tester = new CommandTester(new RegisterImport(initializeRegister: $step));
		$this->assertSame(expected: 0, actual: $tester->execute([]));
		$this->assertSame(expected: 0, actual: $tester->execute(['--force' => true]));
	}//end testItRunsTheStepAndItsForcedCopyOnRequest()

	/**
	 * Info and warnings are written; debug only verbosely; progress is silent.
	 *
	 * @return void
	 */
	public function testTheOutputWritesWhatTheStepReports(): void {
		$buffer = new BufferedOutput();
		$output = new ConsoleRepairOutput(output: $buffer);
		$output->info('imported');
		$output->warning('lagging');
		$output->debug('detail');
		$output->startProgress(3);
		$output->advance(1, 'x');
		$output->finishProgress();

		$this->assertSame(expected: "imported\nlagging\n", actual: $buffer->fetch());

		$verbose = new BufferedOutput(verbosity: OutputInterface::VERBOSITY_VERBOSE);
		(new ConsoleRepairOutput(output: $verbose))->debug('detail');
		$this->assertSame(expected: "detail\n", actual: $verbose->fetch());
	}//end testTheOutputWritesWhatTheStepReports()

	/**
	 * The forced copy is a new step; the original keeps importing only on a new version.
	 *
	 * @return void
	 */
	public function testForcedIsACopy(): void {
		$step = new InitializeRegister(
			container: $this->createMock(\Psr\Container\ContainerInterface::class),
			appConfig: $this->createMock(\OCP\IAppConfig::class),
			logger: $this->createMock(\Psr\Log\LoggerInterface::class)
		);

		$this->assertNotSame(expected: $step, actual: $step->forced());
	}//end testForcedIsACopy()
}//end class

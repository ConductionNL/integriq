<?php

/**
 * A repair step's output, written to a console.
 *
 * @category Command
 * @package  OCA\Integriq\Command\Integration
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

namespace OCA\Integriq\Command\Integration;

use OCP\Migration\IOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Writes what a repair step reports to an occ command's output; progress is not shown.
 *
 * @SuppressWarnings(PHPMD.UnusedFormalParameter) IOutput's progress methods take parameters this output does not show.
 *
 * @spec openspec/changes/source-read-only-guard/specs/http-call-engine/spec.md#requirement-the-guard-survives-a-source-schema-that-lags-req-rog-002
 */
final class ConsoleRepairOutput implements IOutput {

	/**
	 * Constructor.
	 *
	 * @param OutputInterface $output The console output.
	 */
	public function __construct(
		private readonly OutputInterface $output,
	) {

	}//end __construct()

	/**
	 * A debug line, shown with -v.
	 *
	 * @param string $message The line.
	 *
	 * @return void
	 */
	public function debug(string $message): void {
		$this->output->writeln(messages: $message, options: OutputInterface::VERBOSITY_VERBOSE);
	}//end debug()

	/**
	 * An info line.
	 *
	 * @param string $message The line.
	 *
	 * @return void
	 */
	public function info($message) {
		$this->output->writeln(messages: (string)$message);
	}//end info()

	/**
	 * A warning line.
	 *
	 * @param string $message The line.
	 *
	 * @return void
	 */
	public function warning($message) {
		$this->output->writeln(messages: '<comment>'.(string)$message.'</comment>');
	}//end warning()

	/**
	 * Progress is not shown.
	 *
	 * @param integer $max The number of steps.
	 *
	 * @return void
	 */
	public function startProgress($max=0) {
	}//end startProgress()

	/**
	 * Progress is not shown.
	 *
	 * @param integer $step        The steps done.
	 * @param string  $description The step's description.
	 *
	 * @return void
	 */
	public function advance($step=1, $description='') {
	}//end advance()

	/**
	 * Progress is not shown.
	 *
	 * @return void
	 */
	public function finishProgress() {
	}//end finishProgress()
}//end class

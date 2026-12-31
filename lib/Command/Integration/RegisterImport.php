<?php

/**
 * OCC command: integriq:register:import, (re)imports the register and its register.d fragments.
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

use OCA\Integriq\Repair\InitializeRegisterInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs the register import the app upgrade runs, on demand and idempotently.
 *
 * Without --force the import is skipped when the stored register already has
 * this version (which carries a signature of the fragments); --force imports
 * it again, so a stored schema that lags (such as a source schema without the
 * read-only switch) is brought up to date.
 *
 * @spec openspec/changes/source-read-only-guard/specs/http-call-engine/spec.md#requirement-the-guard-survives-a-source-schema-that-lags-req-rog-002
 */
class RegisterImport extends Command {

	/**
	 * Constructor.
	 *
	 * @param InitializeRegisterInterface $initializeRegister The repair step the upgrade runs.
	 */
	public function __construct(
		private readonly InitializeRegisterInterface $initializeRegister,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * Name, description and options.
	 *
	 * @return void
	 */
	protected function configure(): void {
		$this->setName(name: 'integriq:register:import')
			->setDescription(description: 'Import the integriq register and its register.d fragments into OpenRegister')
			->addOption(
				name: 'force',
				shortcut: null,
				mode: InputOption::VALUE_NONE,
				description: 'Import even when the stored register has the same version'
			);
	}//end configure()

	/**
	 * Run the import.
	 *
	 * @param InputInterface  $input  The options.
	 * @param OutputInterface $output Where the import reports.
	 *
	 * @return int 0; the import reports its own failures as warnings.
	 *
	 * @spec openspec/changes/source-read-only-guard/specs/http-call-engine/spec.md#requirement-the-guard-survives-a-source-schema-that-lags-req-rog-002
	 */
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$step = $this->initializeRegister;
		if ($input->getOption('force') === true) {
			$step = $step->forced();
		}

		$step->run(output: new ConsoleRepairOutput(output: $output));

		return self::SUCCESS;
	}//end execute()
}//end class

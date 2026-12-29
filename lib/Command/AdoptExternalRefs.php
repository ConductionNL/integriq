<?php

/**
 * OCC command: integriq:contracts:adopt-external-refs.
 *
 * Cleans the external references that core objects carried before the packages stopped writing
 * them, in one run: the Jira and GitHub ids on dossiq cases and the Tempo worklog id on humaniq
 * time entries move onto the objects' contracts and are removed from the objects. Prints, per
 * schema, how many objects it changes and how many had no contract.
 *
 * Usage:
 *   occ integriq:contracts:adopt-external-refs --dry-run  # counts only, writes nothing
 *   occ integriq:contracts:adopt-external-refs            # move the references
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Command
 * @package  OCA\Integriq\Command
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://github.com/ConductionNL/integriq
 *
 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
 */

declare(strict_types=1);

namespace OCA\Integriq\Command;

use OCA\Integriq\Command\ContractIds\CaseGitHubIdsMigration;
use OCA\Integriq\Command\ContractIds\ExternalReferenceMigration;
use OCA\Integriq\Command\ContractIds\TimeEntryTempoRefsMigration;
use OCA\Integriq\Service\CaseJiraIdsMigration;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs every external-reference migration and prints one line per schema.
 *
 * @category Command
 * @package  OCA\Integriq\Command
 * @author   Conduction Development Team <info@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://github.com/ConductionNL/integriq
 *
 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
 */
class AdoptExternalRefs extends Command {

	/**
	 * The migrations, in the order they run.
	 *
	 * @var list<ExternalReferenceMigration>
	 */
	private readonly array $migrations;

	/**
	 * Constructor.
	 *
	 * @param CaseJiraIdsMigration        $caseJira    Jira ids on dossiq cases
	 * @param CaseGitHubIdsMigration      $caseGitHub  GitHub ids on dossiq cases
	 * @param TimeEntryTempoRefsMigration $timeEntries Tempo worklog ids on humaniq time entries
	 */
	public function __construct(
		CaseJiraIdsMigration $caseJira,
		CaseGitHubIdsMigration $caseGitHub,
		TimeEntryTempoRefsMigration $timeEntries,
	) {
		parent::__construct();
		$this->migrations = [$caseJira, $caseGitHub, $timeEntries];
	}//end __construct()

	/**
	 * Configure the command.
	 *
	 * @return void
	 */
	protected function configure(): void {
		$this->setName(name: 'integriq:contracts:adopt-external-refs')
			->setDescription(
				description: 'Move the external references of existing cases and time entries onto their contracts and remove them '
				. 'from the objects. With --dry-run it only counts.'
			)
			->addOption(name: 'dry-run', mode: InputOption::VALUE_NONE, description: 'Count per schema what would change, and write nothing.');
	}//end configure()

	/**
	 * Run every migration and print its line.
	 *
	 * @param InputInterface  $input  The input
	 * @param OutputInterface $output The output
	 *
	 * @return int 0 when nothing failed, 1 otherwise.
	 */
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$apply = ((bool)$input->getOption(name: 'dry-run')) === false;
		$mode = 'DRY RUN: nothing is saved.';
		$verb = 'to change';
		if ($apply === true) {
			$mode = 'Applying.';
			$verb = 'changed';
		}

		$output->writeln(messages: $mode);

		$failed = 0;
		foreach ($this->migrations as $migration) {
			$counts  = $migration->run(apply: $apply);
			$failed += ($counts['failed'] ?? 0);
			$output->writeln(
				messages: sprintf(
					'%-28s %d %s, %d without a contract, %d failed',
					$migration->label(),
					$migration->changed(counts: $counts),
					$verb,
					$migration->withoutContract(counts: $counts),
					($counts['failed'] ?? 0)
				)
			);
		}

		return (int)($failed > 0);
	}//end execute()
}//end class

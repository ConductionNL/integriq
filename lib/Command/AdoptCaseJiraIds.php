<?php

/**
 * OCC command: integriq:contracts:adopt-case-jira-ids.
 *
 * Moves the Jira ids that dossiq cases carried before the Jira package stopped writing them
 * (`originSystem`, `originIdentifier`, the `externeSleutel` and `issueUrl` properties) onto the
 * cases' `jira-issues` contracts, then removes them from the cases. Dry run unless --apply.
 *
 * Usage:
 *   occ integriq:contracts:adopt-case-jira-ids          # dry run: counts only
 *   occ integriq:contracts:adopt-case-jira-ids --apply  # move the ids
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
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
 */

declare(strict_types=1);

namespace OCA\Integriq\Command;

use OCA\Integriq\Service\CaseJiraIdsMigration;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs CaseJiraIdsMigration and prints its counts.
 *
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
 */
class AdoptCaseJiraIds extends Command {

	/**
	 * Constructor.
	 *
	 * @param CaseJiraIdsMigration $migration The migration.
	 */
	public function __construct(
		private readonly CaseJiraIdsMigration $migration,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * Name, description and the --apply option.
	 *
	 * @return void
	 */
	protected function configure(): void {
		$this->setName(name: 'integriq:contracts:adopt-case-jira-ids')
			->setDescription(
				description: 'Move the Jira ids of existing dossiq cases onto their jira-issues contracts and remove them from the cases. '
				. 'Dry run unless --apply is given.'
			)
			->addOption(name: 'apply', mode: InputOption::VALUE_NONE, description: 'Move the ids. Without it the command only counts.');
	}//end configure()

	/**
	 * Run and print the counts; exit 1 when a case could not be moved.
	 *
	 * @param InputInterface  $input  The input.
	 * @param OutputInterface $output The output.
	 *
	 * @return integer The exit code.
	 */
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$apply = ((bool)$input->getOption(name: 'apply'));
		$mode = 'DRY RUN: nothing is saved.';
		if ($apply === true) {
			$mode = 'Applying.';
		}

		$output->writeln(messages: $mode);
		$counts = $this->migration->run(apply: $apply);
		foreach ($counts as $name => $count) {
			$output->writeln(messages: sprintf('%-17s %d', $name, $count));
		}

		return (int)($counts['failed'] > 0);
	}//end execute()
}//end class

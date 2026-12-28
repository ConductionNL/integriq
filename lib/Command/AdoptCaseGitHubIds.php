<?php

/**
 * OCC command: integriq:contracts:adopt-case-github-ids.
 *
 * Moves the GitHub ids that dossiq cases carried before the GitHub package stopped writing them
 * (`externalReference`, the `externeSleutel`, `repository`, `issueNummer` and `issueUrl`
 * properties) onto the cases' `github-issues` contracts, then removes them. Dry run unless --apply.
 *
 * Usage:
 *   occ integriq:contracts:adopt-case-github-ids          # dry run: counts only
 *   occ integriq:contracts:adopt-case-github-ids --apply  # move the ids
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
 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
 */

declare(strict_types=1);

namespace OCA\Integriq\Command;

use OCA\Integriq\Command\ContractIds\CaseGitHubIdsMigration;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs CaseGitHubIdsMigration and prints its counts.
 *
 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
 */
class AdoptCaseGitHubIds extends Command {

	/**
	 * Constructor.
	 *
	 * @param CaseGitHubIdsMigration $migration The migration.
	 */
	public function __construct(
		private readonly CaseGitHubIdsMigration $migration,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * Name, description and the --apply option.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
	 */
	protected function configure(): void {
		$this->setName(name: 'integriq:contracts:adopt-case-github-ids')
			->setDescription(
				description: 'Move the GitHub ids of existing dossiq cases (externalReference and the externeSleutel, repository, issueNummer '
				. 'and issueUrl properties) onto their github-issues contracts and remove them from the cases. '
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
	 *
	 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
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

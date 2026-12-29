<?php

/**
 * Integriq AdoptIdsCommand: the dry-run-unless-applied command around a case id migration.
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
 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
 */

declare(strict_types=1);

namespace OCA\Integriq\Command;

use OCA\Integriq\Command\ContractIds\CaseGitHubIdsMigration;
use OCA\Integriq\Command\ContractIds\CaseJiraIdsMigration;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs a migration as a dry run unless --apply is given, and prints its counts.
 *
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
 */
abstract class AdoptIdsCommand extends Command {

	/**
	 * Constructor.
	 *
	 * @param CaseJiraIdsMigration|CaseGitHubIdsMigration $migration The migration.
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
	 */
	public function __construct(
		private readonly CaseJiraIdsMigration|CaseGitHubIdsMigration $migration,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * Name, description and the --apply option.
	 *
	 * @param string $name        The command name.
	 * @param string $description The command description.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
	 */
	protected function withApply(string $name, string $description): void {
		$this->setName(name: $name)
			->setDescription(description: $description)
			->addOption(name: 'apply', mode: InputOption::VALUE_NONE, description: 'Move the ids. Without it the command only counts.');
	}//end withApply()

	/**
	 * Run and print the counts; exit 1 when a case could not be moved.
	 *
	 * @param InputInterface  $input  The input.
	 * @param OutputInterface $output The output.
	 *
	 * @return integer The exit code.
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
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

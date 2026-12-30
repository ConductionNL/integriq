<?php

/**
 * OCC command: integriq:contracts:adopt-crm-jira-ids.
 *
 * Moves the Jira key that pipelinq leads and tickets carried before the CRM flow stopped writing it
 * (`externalSystem`, `externalKey`) onto their `crm-issues` contracts, then removes it from them.
 * Dry run unless --apply.
 *
 * Usage:
 *   occ integriq:contracts:adopt-crm-jira-ids [--site=https://example.atlassian.net]          # dry run: counts only
 *   occ integriq:contracts:adopt-crm-jira-ids [--site=https://example.atlassian.net] --apply  # move the ids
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
 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
 */

declare(strict_types=1);

namespace OCA\Integriq\Command;

use OCA\Integriq\Command\ContractIds\CrmJiraIdsMigration;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs CrmJiraIdsMigration and prints its counts.
 *
 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
 */
class AdoptCrmJiraIds extends Command {

	/**
	 * Constructor.
	 *
	 * @param CrmJiraIdsMigration $migration The migration.
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	public function __construct(
		private readonly CrmJiraIdsMigration $migration,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * Name, description and the options.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	protected function configure(): void {
		$this->setName(name: 'integriq:contracts:adopt-crm-jira-ids');
		$this->setDescription(
			description: 'Move the Jira key of existing pipelinq leads and tickets onto their crm-issues contracts and remove it from them; '
			. 'one without a contract gets it from the issue id Jira gives for its key. Dry run unless --apply is given.'
		);
		$this->addOption(
			name: 'site',
			mode: InputOption::VALUE_REQUIRED,
			description: 'The Jira site address, for the browse address. Without it a new contract takes the site Jira answers from.',
			default: ''
		);
		$this->addOption(name: 'apply', mode: InputOption::VALUE_NONE, description: 'Move the ids. Without it the command only counts.');
	}//end configure()

	/**
	 * Run and print the counts; exit 1 when an object could not be moved.
	 *
	 * @param InputInterface  $input  The input.
	 * @param OutputInterface $output The output.
	 *
	 * @return integer The exit code.
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$apply = ((bool)$input->getOption(name: 'apply'));
		$site  = (string)$input->getOption(name: 'site');
		$mode  = 'DRY RUN: nothing is saved.';
		if ($apply === true) {
			$mode = 'Applying.';
		}

		$output->writeln(messages: $mode);

		$counts = $this->migration->run(apply: $apply, site: $site);
		$lines  = array_map(static fn (string $name, int $count): string => sprintf('%-17s %d', $name, $count), array_keys($counts), $counts);
		$output->writeln(messages: $lines);

		return (int)($counts['failed'] > 0);
	}//end execute()
}//end class

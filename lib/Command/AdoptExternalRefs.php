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
use OCA\Integriq\Command\ContractIds\TimeEntryTempoRefsMigration;
use OCA\Integriq\Command\ContractIds\CaseJiraIdsMigration;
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
	 * The first line, for a dry run (0) and a real run (1).
	 */
	private const MODES = ['DRY RUN: nothing is saved.', 'Applying.'];

	/**
	 * The word for the changed count, for a dry run (0) and a real run (1).
	 */
	private const VERBS = ['to change', 'changed'];

	/**
	 * The words for a count of objects left without a contract.
	 */
	private const NO_CONTRACT = ['without a contract', 'without a contract'];

	/**
	 * The words for a count of contracts the run creates.
	 */
	private const CREATED = ['contracts to create', 'contracts created'];

	/**
	 * What each migration cleans and how its counts read, in the order the constructor takes them.
	 */
	private const REPORTS = [
		[
			'label'           => 'dossiq case (Jira)',
			'changed'         => 'casesCleared',
			'withoutContract' => 'noContract',
			'contractWords'   => self::NO_CONTRACT,
		],
		[
			'label'           => 'dossiq case (GitHub)',
			'changed'         => 'casesCleared',
			'withoutContract' => 'contractsCreated',
			'contractWords'   => self::CREATED,
		],
		[
			'label'           => 'humaniq timeEntry (Tempo)',
			'changed'         => 'entriesCleared',
			'withoutContract' => 'contractsCreated',
			'contractWords'   => self::CREATED,
		],
	];

	/**
	 * Per migration, in the order they run: what it cleans, which of its counts mean
	 * changed and had no contract, and how that second count reads in a dry run (0) and
	 * a real run (1). Jira cases without a contract are left for the case sync; GitHub
	 * cases and Tempo entries get a contract, so their count says so.
	 *
	 * @var list<array{
	 *     migration: CaseJiraIdsMigration|CaseGitHubIdsMigration|TimeEntryTempoRefsMigration,
	 *     label: string,
	 *     changed: string,
	 *     withoutContract: string,
	 *     contractWords: list<string>
	 * }>
	 */
	private readonly array $reports;

	/**
	 * This run's mode: 0 for a dry run, 1 for a real run.
	 *
	 * @var integer
	 */
	private int $mode = 0;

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
		$migrations    = [$caseJira, $caseGitHub, $timeEntries];
		$this->reports = array_map(
			static fn (array $report, object $migration): array => ['migration' => $migration] + $report,
			self::REPORTS,
			$migrations
		);
	}//end __construct()

	/**
	 * Configure the command.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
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
	 *
	 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
	 */
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$apply = ((bool)$input->getOption(name: 'dry-run')) === false;
		$output->writeln(messages: self::MODES[(int)$apply]);
		$this->mode = (int)$apply;

		$failed = 0;
		foreach ($this->reports as $report) {
			$counts  = $report['migration']->run(apply: $apply);
			$failed += ($counts['failed'] ?? 0);
			$output->writeln(messages: $this->line(report: $report, counts: $counts));
		}

		return (int)($failed > 0);
	}//end execute()

	/**
	 * One schema's line of the report.
	 *
	 * @param array{label: string, changed: string, withoutContract: string, contractWords: list<string>} $report The report keys.
	 * @param array<string, int>                                                                          $counts The counts.
	 *
	 * @return string
	 */
	private function line(array $report, array $counts): string {
		return sprintf(
			'%-28s %d %s, %d %s, %d failed',
			$report['label'],
			($counts[$report['changed']] ?? 0),
			self::VERBS[$this->mode],
			($counts[$report['withoutContract']] ?? 0),
			$report['contractWords'][$this->mode],
			($counts['failed'] ?? 0)
		);
	}//end line()
}//end class

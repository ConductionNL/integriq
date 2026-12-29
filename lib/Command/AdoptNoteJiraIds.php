<?php

/**
 * OCC command: integriq:contracts:adopt-note-jira-ids.
 *
 * Gives every synced note of an existing Jira case a `jira-comments` contract that holds its Jira
 * comment id, so the comment id no longer has to live on the note. Dry run unless --apply.
 *
 * Usage:
 *   occ integriq:contracts:adopt-note-jira-ids          # dry run: counts only
 *   occ integriq:contracts:adopt-note-jira-ids --apply  # link the notes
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
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-synced-notes-hand-their-jira-comment-ids-to-contracts
 */

declare(strict_types=1);

namespace OCA\Integriq\Command;

use OCA\Integriq\Service\NoteJiraIdsMigration;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs NoteJiraIdsMigration and prints its counts.
 *
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-synced-notes-hand-their-jira-comment-ids-to-contracts
 */
class AdoptNoteJiraIds extends Command {

	/**
	 * Constructor.
	 *
	 * @param NoteJiraIdsMigration $migration The migration.
	 */
	public function __construct(
		private readonly NoteJiraIdsMigration $migration,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * Name, description and the --apply option.
	 *
	 * @return void
	 */
	protected function configure(): void {
		$this->setName(name: 'integriq:contracts:adopt-note-jira-ids')
			->setDescription(
				description: 'Give the synced notes of existing Jira cases a jira-comments contract with their comment id. '
				. 'Dry run unless --apply is given.'
			)
			->addOption(name: 'apply', mode: InputOption::VALUE_NONE, description: 'Create and fill the contracts. Without it the command only counts.');
	}//end configure()

	/**
	 * Run and print the counts; exit 1 when a note could not be linked.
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

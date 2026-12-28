<?php

/**
 * OCC command: integriq:contracts:adopt-note-ids.
 *
 * Moves the comment ids of notes copied from Jira or GitHub before the packages linked notes by
 * contract onto `jira-comments` and `github-comments` contracts, then removes the ids and the
 * source link from the notes. Dry run unless --apply.
 *
 * Usage:
 *   occ integriq:contracts:adopt-note-ids          # dry run: counts only
 *   occ integriq:contracts:adopt-note-ids --apply  # move the ids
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
 * @spec openspec/changes/notes-by-contract/specs/integrations/spec.md#scenario-existing-notes-are-moved
 */

declare(strict_types=1);

namespace OCA\Integriq\Command;

use OCA\Integriq\Command\ContractIds\NoteIdsMigration;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs NoteIdsMigration and prints its counts.
 *
 * @spec openspec/changes/notes-by-contract/specs/integrations/spec.md#scenario-existing-notes-are-moved
 */
class AdoptNoteIds extends Command {

	/**
	 * Constructor.
	 *
	 * @param NoteIdsMigration $migration The migration.
	 */
	public function __construct(
		private readonly NoteIdsMigration $migration,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * Name, description and the --apply option.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/notes-by-contract/specs/integrations/spec.md#scenario-existing-notes-are-moved
	 */
	protected function configure(): void {
		$this->setName(name: 'integriq:contracts:adopt-note-ids')
			->setDescription(
				description: 'Move the Jira and GitHub comment ids of existing notes on cases, leads and tickets onto their '
				. 'jira-comments and github-comments contracts, and remove the ids and the source link from the notes. '
				. 'Dry run unless --apply is given.'
			)
			->addOption(name: 'apply', mode: InputOption::VALUE_NONE, description: 'Move the ids. Without it the command only counts.');
	}//end configure()

	/**
	 * Run and print the counts; exit 1 when a note could not be moved.
	 *
	 * @param InputInterface  $input  The input.
	 * @param OutputInterface $output The output.
	 *
	 * @return integer The exit code.
	 *
	 * @spec openspec/changes/notes-by-contract/specs/integrations/spec.md#scenario-existing-notes-are-moved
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
			$output->writeln(messages: sprintf('%-16s %d', $name, $count));
		}

		return (int)($counts['failed'] > 0);
	}//end execute()
}//end class

<?php

/**
 * Integriq CleanSeededSources command.
 *
 * The occ command integriq:sources:clean-seeded: removes, or with the dry-run option only lists, the seeded sources nobody touched.
 *
 * @category Command
 * @package  OCA\Integriq\Command
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/connector-templates-not-sources/specs/connector-templates-not-sources/spec.md#requirement-untouched-seeded-sources-are-cleaned-up-req-cts-003
 */

declare(strict_types=1);

namespace OCA\Integriq\Command;

use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Service\Source\SeededSourceCleanup;
use OCP\IAppConfig;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Shows each candidate and each kept source with its reason; removes the candidates unless --dry-run is given.
 *
 * @spec openspec/changes/connector-templates-not-sources/specs/connector-templates-not-sources/spec.md#requirement-untouched-seeded-sources-are-cleaned-up-req-cts-003
 */
class CleanSeededSources extends Command {

	/**
	 * Constructor.
	 *
	 * @param SeededSourceCleanup $cleanup   The clean-up service.
	 * @param IAppConfig          $appConfig Where the repair step records that the clean-up ran.
	 */
	public function __construct(
		private readonly SeededSourceCleanup $cleanup,
		private readonly IAppConfig $appConfig,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * Name, description and options.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/connector-templates-not-sources/specs/connector-templates-not-sources/spec.md#requirement-untouched-seeded-sources-are-cleaned-up-req-cts-003
	 */
	protected function configure(): void {
		$this->setName(name: 'integriq:sources:clean-seeded')
			->setDescription(description: 'List (default) or, with --apply, remove the seeded sources nobody enabled, called, edited or uses')
			->addOption(name: 'dry-run', shortcut: null, mode: InputOption::VALUE_NONE, description: 'List only; remove nothing (the default)')
			->addOption(name: 'apply', shortcut: null, mode: InputOption::VALUE_NONE, description: 'Remove the candidates (refused once the upgrade ran it)')
			->addOption(name: 'force', shortcut: null, mode: InputOption::VALUE_NONE, description: 'With --apply: remove anyway');
	}//end configure()

	/**
	 * Run the clean-up and print its report.
	 *
	 * @param InputInterface  $input  The input.
	 * @param OutputInterface $output The output.
	 *
	 * @return int
	 *
	 * @spec openspec/changes/connector-templates-not-sources/specs/connector-templates-not-sources/spec.md#requirement-untouched-seeded-sources-are-cleaned-up-req-cts-003
	 */
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$dryRun = $this->listsOnly(input: $input);
		if ($dryRun === false && $this->refused(input: $input) === true) {
			return $this->refuse(output: $output);
		}

		$report = $this->cleanup->run(apply: $dryRun === false);
		if ($report['complete'] === false) {
			$output->writeln('OpenRegister could not be read; nothing was removed.');
			return Command::FAILURE;
		}

		$report['dryRun'] = $dryRun;
		$this->listRows(output: $output, report: $report);

		return $this->summary(output: $output, report: $report);
	}//end execute()

	/**
	 * Whether this run only lists: the default, and always with --dry-run.
	 *
	 * @param InputInterface $input The input.
	 *
	 * @return bool
	 */
	private function listsOnly(InputInterface $input): bool {
		return (bool)$input->getOption('apply') === false || (bool)$input->getOption('dry-run') === true;
	}//end listsOnly()

	/**
	 * Whether a removal must be refused: the repair step already ran and --force was not given.
	 *
	 * @param InputInterface $input The input.
	 *
	 * @return bool
	 */
	private function refused(InputInterface $input): bool {
		$ran = $this->appConfig->getValueBool(AppIdentity::APP_ID, SeededSourceCleanup::MARKER_KEY, false);

		return $ran === true && (bool)$input->getOption('force') === false;
	}//end refused()

	/**
	 * Say why nothing was removed, and fail.
	 *
	 * @param OutputInterface $output The output.
	 *
	 * @return int
	 */
	private function refuse(OutputInterface $output): int {
		$output->writeln('The upgrade clean-up already ran: an untouched source with a template slug is now one an administrator created.');
		$output->writeln('Nothing removed; add --force to remove anyway.');

		return Command::FAILURE;
	}//end refuse()

	/**
	 * Print one line per kept source, with its reason, and one per candidate.
	 *
	 * @param OutputInterface     $output The output.
	 * @param array<string,mixed> $report The clean-up report, with `dryRun`.
	 *
	 * @return void
	 */
	private function listRows(OutputInterface $output, array $report): void {
		foreach ($report['kept'] as $kept) {
			$output->writeln(sprintf('keep    %s (%s)', $kept['slug'], $kept['reason']));
		}

		$verb = 'remove ';
		if ($report['dryRun'] === true) {
			$verb = 'would remove';
		}

		foreach ($report['candidates'] as $candidate) {
			$output->writeln(sprintf('%s %s (%s)', $verb, $candidate['slug'], $candidate['name']));
		}
	}//end listRows()

	/**
	 * Print the totals and choose the exit code.
	 *
	 * @param OutputInterface     $output The output.
	 * @param array<string,mixed> $report The clean-up report, with `dryRun`: whether nothing was removed on purpose.
	 *
	 * @return int
	 *
	 * @spec openspec/changes/connector-templates-not-sources/specs/connector-templates-not-sources/spec.md#requirement-untouched-seeded-sources-are-cleaned-up-req-cts-003
	 */
	private function summary(OutputInterface $output, array $report): int {
		if ($report['dryRun'] === true) {
			$output->writeln(sprintf('Dry run: %d source(s) would be removed, %d kept.', count($report['candidates']), count($report['kept'])));
			return Command::SUCCESS;
		}

		$output->writeln(sprintf('Removed %d source(s), %d failed, %d kept.', $report['removed'], $report['failed'], count($report['kept'])));
		if ($report['failed'] > 0) {
			return Command::FAILURE;
		}

		return Command::SUCCESS;
	}//end summary()
}//end class

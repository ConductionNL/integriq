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

use OCA\Integriq\Service\Source\SeededSourceCleanup;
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
	 * @param SeededSourceCleanup $cleanup The clean-up service.
	 */
	public function __construct(
		private readonly SeededSourceCleanup $cleanup,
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
			->setDescription(description: 'Remove the sources an earlier install seeded that nobody enabled, called, edited or uses')
			->addOption(name: 'dry-run', shortcut: null, mode: InputOption::VALUE_NONE, description: 'List what would be removed; remove nothing');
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
		$dryRun = ((bool)$input->getOption('dry-run') === true);
		$report = $this->cleanup->run(apply: $dryRun === false);
		if ($report['complete'] === false) {
			$output->writeln('OpenRegister could not be read; nothing was removed.');
			return Command::FAILURE;
		}

		$this->listRows(output: $output, report: $report + ['dryRun' => $dryRun]);

		return $this->summary(output: $output, report: $report, dryRun: $dryRun);
	}//end execute()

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
	 * @param array<string,mixed> $report The clean-up report.
	 * @param bool                $dryRun Whether nothing was removed on purpose.
	 *
	 * @return int
	 *
	 * @spec openspec/changes/connector-templates-not-sources/specs/connector-templates-not-sources/spec.md#requirement-untouched-seeded-sources-are-cleaned-up-req-cts-003
	 */
	private function summary(OutputInterface $output, array $report, bool $dryRun): int {
		if ($dryRun === true) {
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

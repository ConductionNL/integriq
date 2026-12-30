<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Command;

use OCA\Integriq\Command\AdoptIdsCommand;
use OCA\Integriq\Command\ContractIds\CaseGitHubIdsMigration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The shared run of the ids commands: dry run by default, apply on request, counts printed, failures in the exit code.
 *
 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
 */
#[CoversClass(\OCA\Integriq\Command\AdoptIdsCommand::class)]
final class AdoptIdsCommandTest extends TestCase {

	/**
	 * A command over a migration that returns these counts, and the apply flags it was run with.
	 *
	 * @param array<string, int> $counts The counts the migration returns.
	 * @param array<int, bool>   $runs   Collects the apply flag of every run.
	 *
	 * @return CommandTester
	 */
	private function tester(array $counts, array &$runs): CommandTester {
		return new CommandTester($this->command($counts, $runs));
	}//end tester()

	/**
	 * The command over a migration that returns these counts.
	 *
	 * @param array<string, int> $counts The counts the migration returns.
	 * @param array<int, bool>   $runs   Collects the apply flag of every run.
	 *
	 * @return AdoptIdsCommand
	 */
	private function command(array $counts, array &$runs): AdoptIdsCommand {
		$migration = $this->createMock(CaseGitHubIdsMigration::class);
		$migration->method('run')->willReturnCallback(
			function (bool $apply) use ($counts, &$runs): array {
				$runs[] = $apply;
				return $counts;
			}
		);

		return new class($migration) extends AdoptIdsCommand {

			public function __construct(CaseGitHubIdsMigration $migration) {
				parent::__construct($migration);
			}

			protected function configure(): void {
				$this->withApply('integriq:adopt-test', 'Test command.');
			}
		};
	}//end command()

	/**
	 * Without --apply it is a dry run: the migration is told not to save, and the counts are printed.
	 *
	 * @return void
	 */
	public function testWithoutApplyItIsADryRunThatPrintsTheCounts(): void {
		$runs   = [];
		$tester = $this->tester(['scanned' => 12, 'failed' => 0], $runs);

		$status = $tester->execute([]);

		$this->assertSame([false], $runs);
		$this->assertSame(0, $status);
		$this->assertStringContainsString('DRY RUN: nothing is saved.', $tester->getDisplay());
		$this->assertStringContainsString('scanned           12', $tester->getDisplay());
		$this->assertStringContainsString('failed            0', $tester->getDisplay());
	}//end testWithoutApplyItIsADryRunThatPrintsTheCounts()

	/**
	 * With --apply the migration is told to save, and the output says it is applying.
	 *
	 * @return void
	 */
	public function testWithApplyTheMigrationSaves(): void {
		$runs   = [];
		$tester = $this->tester(['scanned' => 3, 'failed' => 0], $runs);

		$tester->execute(['--apply' => true]);

		$this->assertSame([true], $runs);
		$this->assertStringContainsString('Applying.', $tester->getDisplay());
		$this->assertStringNotContainsString('DRY RUN', $tester->getDisplay());
	}//end testWithApplyTheMigrationSaves()

	/**
	 * A run in which an object failed exits non-zero, so a script notices.
	 *
	 * @return void
	 */
	public function testAFailedObjectMakesTheExitCodeNonZero(): void {
		$runs   = [];
		$tester = $this->tester(['scanned' => 5, 'failed' => 2], $runs);

		$this->assertSame(1, $tester->execute(['--apply' => true]));
	}//end testAFailedObjectMakesTheExitCodeNonZero()

	/**
	 * The command offers the apply option and describes what it does.
	 *
	 * @return void
	 */
	public function testTheCommandOffersTheApplyOption(): void {
		$runs    = [];
		$command = $this->command(['failed' => 0], $runs);

		$this->assertTrue($command->getDefinition()->hasOption('apply'));
		$this->assertSame('integriq:adopt-test', $command->getName());
		$this->assertSame('Test command.', $command->getDescription());
	}//end testTheCommandOffersTheApplyOption()
}//end class

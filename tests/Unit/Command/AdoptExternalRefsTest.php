<?php

/**
 * AdoptExternalRefsTest
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Command
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://github.com/ConductionNL/integriq
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Command;

use OCA\Integriq\Command\AdoptExternalRefs;
use OCA\Integriq\Command\ContractIds\CaseGitHubIdsMigration;
use OCA\Integriq\Command\ContractIds\TimeEntryTempoRefsMigration;
use OCA\Integriq\Command\ContractIds\CaseJiraIdsMigration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The command runs every migration, prints per schema what changes and what lacks a contract,
 * writes nothing with --dry-run, and fails when a migration failed.
 *
 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
 */
final class AdoptExternalRefsTest extends TestCase {

	/**
	 * A migration mock that expects one run with $apply and answers $counts.
	 *
	 * @param class-string       $class  The migration class.
	 * @param bool               $apply  The apply flag the command must pass.
	 * @param array<string, int> $counts What run() answers.
	 *
	 * @return object
	 */
	private function migration(string $class, bool $apply, array $counts): object {
		$migration = $this->createMock($class);
		$migration->expects($this->once())->method('run')->with($apply)->willReturn($counts);
		return $migration;
	}//end migration()

	/**
	 * The command over migrations that answer these counts.
	 *
	 * @param bool                              $apply  The apply flag each migration must get.
	 * @param array<string, array<string, int>> $counts Counts per migration: jira, github, time.
	 *
	 * @return CommandTester
	 */
	private function tester(bool $apply, array $counts): CommandTester {
		return new CommandTester(
			new AdoptExternalRefs(
				caseJira: $this->migration(CaseJiraIdsMigration::class, $apply, $counts['jira']),
				caseGitHub: $this->migration(CaseGitHubIdsMigration::class, $apply, $counts['github']),
				timeEntries: $this->migration(TimeEntryTempoRefsMigration::class, $apply, $counts['time']),
			)
		);
	}//end tester()

	/**
	 * A dry run asks every migration only to count and prints, per schema, its own changed and without-contract counts.
	 *
	 * @return void
	 */
	public function testADryRunCountsPerSchemaAndWritesNothing(): void {
		$tester = $this->tester(
			apply: false,
			counts: [
				'jira'   => ['casesCleared' => 12, 'noContract' => 3, 'contractsUpdated' => 9, 'failed' => 0],
				'github' => ['casesCleared' => 4, 'contractsCreated' => 1, 'failed' => 0],
				'time'   => ['entriesCleared' => 0, 'contractsCreated' => 0, 'failed' => 0],
			]
		);
		$code  = $tester->execute(['--dry-run' => true]);
		$lines = array_map('rtrim', explode("\n", trim($tester->getDisplay())));

		$this->assertSame(0, $code);
		$this->assertSame('DRY RUN: nothing is saved.', $lines[0]);
		$this->assertMatchesRegularExpression('/^dossiq case \(Jira\)\s+12 to change, 3 without a contract, 0 failed$/', $lines[1]);
		$this->assertMatchesRegularExpression('/^dossiq case \(GitHub\)\s+4 to change, 1 contracts to create, 0 failed$/', $lines[2]);
		$this->assertMatchesRegularExpression('/^humaniq timeEntry \(Tempo\)\s+0 to change, 0 contracts to create, 0 failed$/', $lines[3]);
		$this->assertCount(4, $lines);
	}//end testADryRunCountsPerSchemaAndWritesNothing()

	/**
	 * Without --dry-run every migration applies, and a failure in one makes the command fail.
	 *
	 * @return void
	 */
	public function testARealRunAppliesAndFailsOnAFailedObject(): void {
		$tester = $this->tester(
			apply: true,
			counts: [
				'jira'   => ['casesCleared' => 12, 'noContract' => 3, 'failed' => 0],
				'github' => ['casesCleared' => 3, 'contractsCreated' => 1, 'failed' => 1],
				'time'   => ['entriesCleared' => 0, 'contractsCreated' => 0, 'failed' => 0],
			]
		);
		$code = $tester->execute([]);

		$this->assertSame(1, $code);
		$this->assertStringStartsWith('Applying.', $tester->getDisplay());
		$this->assertStringContainsString('12 changed, 3 without a contract, 0 failed', $tester->getDisplay());
		$this->assertStringContainsString('3 changed, 1 contracts created, 1 failed', $tester->getDisplay());
	}//end testARealRunAppliesAndFailsOnAFailedObject()
}//end class

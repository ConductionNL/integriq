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
use OCA\Integriq\Service\CaseJiraIdsMigration;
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
	 * @template T of object
	 *
	 * @param class-string<T>    $class   The migration class.
	 * @param string             $label   Its label.
	 * @param bool               $apply   The apply flag the command must pass.
	 * @param array<string, int> $counts  What run() answers.
	 * @param int                $changed What changed() answers.
	 * @param int                $missing What withoutContract() answers.
	 *
	 * @return T
	 */
	private function migration(string $class, string $label, bool $apply, array $counts, int $changed, int $missing): object {
		$migration = $this->createMock($class);
		$migration->expects($this->once())->method('run')->with($apply)->willReturn($counts);
		$migration->method('label')->willReturn($label);
		$migration->method('changed')->with($counts)->willReturn($changed);
		$migration->method('withoutContract')->with($counts)->willReturn($missing);
		return $migration;
	}//end migration()

	/**
	 * A dry run asks every migration only to count and prints one line per schema.
	 *
	 * @return void
	 */
	public function testADryRunCountsPerSchemaAndWritesNothing(): void {
		$command = new AdoptExternalRefs(
			caseJira: $this->migration(CaseJiraIdsMigration::class, 'dossiq case (Jira)', false, ['failed' => 0], 12, 3),
			caseGitHub: $this->migration(CaseGitHubIdsMigration::class, 'dossiq case (GitHub)', false, ['failed' => 0], 4, 1),
			timeEntries: $this->migration(TimeEntryTempoRefsMigration::class, 'humaniq timeEntry (Tempo)', false, ['failed' => 0], 0, 0),
		);

		$tester = new CommandTester($command);
		$code   = $tester->execute(['--dry-run' => true]);
		$lines  = array_map('rtrim', explode("\n", trim($tester->getDisplay())));

		$this->assertSame(0, $code);
		$this->assertSame('DRY RUN: nothing is saved.', $lines[0]);
		$this->assertMatchesRegularExpression('/^dossiq case \(Jira\)\s+12 to change, 3 without a contract, 0 failed$/', $lines[1]);
		$this->assertMatchesRegularExpression('/^dossiq case \(GitHub\)\s+4 to change, 1 without a contract, 0 failed$/', $lines[2]);
		$this->assertMatchesRegularExpression('/^humaniq timeEntry \(Tempo\)\s+0 to change, 0 without a contract, 0 failed$/', $lines[3]);
		$this->assertCount(4, $lines);
	}//end testADryRunCountsPerSchemaAndWritesNothing()

	/**
	 * Without --dry-run every migration applies, and a failure in one makes the command fail.
	 *
	 * @return void
	 */
	public function testARealRunAppliesAndFailsOnAFailedObject(): void {
		$command = new AdoptExternalRefs(
			caseJira: $this->migration(CaseJiraIdsMigration::class, 'dossiq case (Jira)', true, ['failed' => 0], 12, 3),
			caseGitHub: $this->migration(CaseGitHubIdsMigration::class, 'dossiq case (GitHub)', true, ['failed' => 1], 3, 1),
			timeEntries: $this->migration(TimeEntryTempoRefsMigration::class, 'humaniq timeEntry (Tempo)', true, ['failed' => 0], 0, 0),
		);

		$tester = new CommandTester($command);
		$code   = $tester->execute([]);

		$this->assertSame(1, $code);
		$this->assertStringStartsWith('Applying.', $tester->getDisplay());
		$this->assertStringContainsString('3 changed, 1 without a contract, 1 failed', $tester->getDisplay());
	}//end testARealRunAppliesAndFailsOnAFailedObject()
}//end class

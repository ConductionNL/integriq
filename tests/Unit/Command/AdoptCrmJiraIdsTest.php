<?php

/**
 * Unit tests for the command that moves the Jira ids of leads and tickets onto their contracts.
 *
 * The move itself is pinned by CrmJiraIdsMigrationTest. These tests pin what the
 * command passes to it and what it prints and exits with.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Command
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Command;

use OCA\Integriq\Command\AdoptCrmJiraIds;
use OCA\Integriq\Command\ContractIds\CrmJiraIdsMigration;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Dry run by default, apply and site on request, and a non-zero exit when an object failed.
 */
class AdoptCrmJiraIdsTest extends TestCase {

	/**
	 * The migration the command hands its options to.
	 *
	 * @var CrmJiraIdsMigration&MockObject
	 */
	private CrmJiraIdsMigration&MockObject $migration;

	/**
	 * A fresh migration mock for each test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->migration = $this->createMock(CrmJiraIdsMigration::class);
	}//end setUp()

	/**
	 * Run the command with these options.
	 *
	 * @param array<string, mixed> $input The command input.
	 *
	 * @return CommandTester
	 */
	private function runCommand(array $input): CommandTester {
		$tester = new CommandTester(new AdoptCrmJiraIds($this->migration));
		$tester->execute($input);
		return $tester;
	}//end runCommand()

	/**
	 * Without --apply the migration is asked for a dry run, and the counts are printed.
	 *
	 * @return void
	 */
	public function testItIsADryRunUnlessApplyIsGiven(): void {
		$this->migration->expects($this->once())->method('run')
			->with(false, '')
			->willReturn(['scanned' => 5, 'jiraObjects' => 3, 'noContract' => 1, 'contractsUpdated' => 2, 'objectsCleared' => 2, 'failed' => 0]);

		$tester = $this->runCommand([]);

		$this->assertSame(0, $tester->getStatusCode());
		$display = $tester->getDisplay();
		$this->assertStringContainsString('DRY RUN: nothing is saved.', $display);
		$this->assertMatchesRegularExpression('/scanned\s+5/', $display);
		$this->assertMatchesRegularExpression('/noContract\s+1/', $display);
		$this->assertMatchesRegularExpression('/objectsCleared\s+2/', $display);
	}//end testItIsADryRunUnlessApplyIsGiven()

	/**
	 * --apply and --site reach the migration, and the run says it is applying.
	 *
	 * @return void
	 */
	public function testApplyAndSiteAreHandedToTheMigration(): void {
		$this->migration->expects($this->once())->method('run')
			->with(true, 'https://example.atlassian.net')
			->willReturn(['scanned' => 1, 'jiraObjects' => 1, 'noContract' => 0, 'contractsUpdated' => 1, 'objectsCleared' => 1, 'failed' => 0]);

		$tester = $this->runCommand(['--apply' => true, '--site' => 'https://example.atlassian.net']);

		$this->assertSame(0, $tester->getStatusCode());
		$this->assertStringContainsString('Applying.', $tester->getDisplay());
		$this->assertStringNotContainsString('DRY RUN', $tester->getDisplay());
	}//end testApplyAndSiteAreHandedToTheMigration()

	/**
	 * An object that failed makes the exit code non-zero, so the run is not mistaken for a clean one.
	 *
	 * @return void
	 */
	public function testAFailedObjectExitsNonZero(): void {
		$this->migration->method('run')
			->willReturn(['scanned' => 2, 'jiraObjects' => 2, 'noContract' => 0, 'contractsUpdated' => 1, 'objectsCleared' => 1, 'failed' => 1]);

		$tester = $this->runCommand(['--apply' => true]);

		$this->assertSame(1, $tester->getStatusCode());
		$this->assertMatchesRegularExpression('/failed\s+1/', $tester->getDisplay());
	}//end testAFailedObjectExitsNonZero()
}//end class

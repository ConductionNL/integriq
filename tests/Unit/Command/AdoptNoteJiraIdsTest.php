<?php

/**
 * Unit tests for the integriq:contracts:adopt-note-jira-ids command.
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
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-synced-notes-hand-their-jira-comment-ids-to-contracts
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Command;

use OCA\Integriq\Command\AdoptNoteJiraIds;
use OCA\Integriq\Service\NoteJiraIdsMigration;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Dry run by default, apply on request, and a non-zero exit when a note failed.
 */
class AdoptNoteJiraIdsTest extends TestCase {

	/**
	 * The migration the command hands its option to.
	 *
	 * @var NoteJiraIdsMigration&MockObject
	 */
	private NoteJiraIdsMigration&MockObject $migration;

	/**
	 * A fresh migration mock for each test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->migration = $this->createMock(NoteJiraIdsMigration::class);
	}//end setUp()

	/**
	 * Counts as the migration reports them.
	 *
	 * @param integer $failed The failed count.
	 *
	 * @return array<string, int>
	 */
	private static function counts(int $failed): array {
		return ['cases' => 1, 'scanned' => 3, 'jiraNotes' => 2, 'contractsCreated' => 1, 'targetsFilled' => 0, 'failed' => $failed];
	}//end counts()

	/**
	 * Run the command with these options.
	 *
	 * @param array<string, mixed> $input The command input.
	 *
	 * @return CommandTester
	 */
	private function runCommand(array $input): CommandTester {
		$tester = new CommandTester(new AdoptNoteJiraIds($this->migration));
		$tester->execute($input);
		return $tester;
	}//end runCommand()

	/**
	 * Without --apply the migration is asked for a dry run, and the counts are printed.
	 *
	 * @return void
	 */
	public function testItIsADryRunUnlessApplyIsGiven(): void {
		$this->migration->expects($this->once())->method('run')->with(false)->willReturn(self::counts(failed: 0));

		$tester = $this->runCommand([]);

		$this->assertSame(0, $tester->getStatusCode());
		$display = $tester->getDisplay();
		$this->assertStringContainsString('DRY RUN: nothing is saved.', $display);
		$this->assertMatchesRegularExpression('/scanned\s+3/', $display);
		$this->assertMatchesRegularExpression('/jiraNotes\s+2/', $display);
		$this->assertMatchesRegularExpression('/contractsCreated\s+1/', $display);
	}//end testItIsADryRunUnlessApplyIsGiven()

	/**
	 * --apply reaches the migration, and the run says it is applying.
	 *
	 * @return void
	 */
	public function testApplyIsHandedToTheMigration(): void {
		$this->migration->expects($this->once())->method('run')->with(true)->willReturn(self::counts(failed: 0));

		$tester = $this->runCommand(['--apply' => true]);

		$this->assertSame(0, $tester->getStatusCode());
		$this->assertStringContainsString('Applying.', $tester->getDisplay());
	}//end testApplyIsHandedToTheMigration()

	/**
	 * A note that failed makes the exit code non-zero.
	 *
	 * @return void
	 */
	public function testAFailedNoteExitsNonZero(): void {
		$this->migration->method('run')->willReturn(self::counts(failed: 1));

		$tester = $this->runCommand(['--apply' => true]);

		$this->assertSame(1, $tester->getStatusCode());
		$this->assertMatchesRegularExpression('/failed\s+1/', $tester->getDisplay());
	}//end testAFailedNoteExitsNonZero()
}//end class

<?php

/**
 * Unit tests for AdoptNoteIds: the occ command that moves synced notes' comment ids onto contracts.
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
 * @spec openspec/changes/notes-by-contract/specs/integrations/spec.md#scenario-existing-notes-are-moved
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Command;

use OCA\Integriq\Command\AdoptNoteIds;
use OCA\Integriq\Command\ContractIds\NoteIdsMigration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Dry run by default, apply on request, and a non-zero exit when a note failed.
 */
final class AdoptNoteIdsTest extends TestCase {

	/**
	 * Counts as the migration returns them.
	 *
	 * @param integer $failed The failed notes.
	 *
	 * @return array<string, int>
	 */
	private static function counts(int $failed): array {
		return [
			'objects'          => 3,
			'notes'            => 9,
			'syncedNotes'      => 4,
			'contractsCreated' => 3,
			'contractsFound'   => 1,
			'contractsFilled'  => 0,
			'notesCleared'     => 4 - $failed,
			'otherIds'         => 2,
			'failed'           => $failed,
		];
	}//end counts()

	/**
	 * Without --apply the migration is asked for a dry run, and the counts are printed.
	 *
	 * @return void
	 */
	public function testItIsADryRunUnlessApplyIsGiven(): void {
		$migration = $this->createMock(NoteIdsMigration::class);
		$migration->expects($this->once())->method('run')->with(false)->willReturn(self::counts(failed: 0));
		$tester = new CommandTester(new AdoptNoteIds($migration));

		$tester->execute([]);

		$this->assertSame(0, $tester->getStatusCode());
		$this->assertStringContainsString('DRY RUN: nothing is saved.', $tester->getDisplay());
		$this->assertMatchesRegularExpression('/syncedNotes\s+4/', $tester->getDisplay());
		$this->assertMatchesRegularExpression('/otherIds\s+2/', $tester->getDisplay());
	}//end testItIsADryRunUnlessApplyIsGiven()

	/**
	 * --apply reaches the migration, and a failed note makes the exit code non-zero.
	 *
	 * @return void
	 */
	public function testApplyIsHandedOnAndAFailureExitsNonZero(): void {
		$migration = $this->createMock(NoteIdsMigration::class);
		$migration->expects($this->once())->method('run')->with(true)->willReturn(self::counts(failed: 1));
		$tester = new CommandTester(new AdoptNoteIds($migration));

		$tester->execute(['--apply' => true]);

		$this->assertSame(1, $tester->getStatusCode());
		$this->assertStringContainsString('Applying.', $tester->getDisplay());
	}//end testApplyIsHandedOnAndAFailureExitsNonZero()
}//end class

<?php

/**
 * Unit tests for `occ integriq:openformulieren:drain`.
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
 * @spec openspec/changes/open-formulieren-submits-into-its-case/tasks.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Command;

use OCA\Integriq\Command\OpenFormulierenDrain;
use OCA\Integriq\Service\OpenFormulieren\SubmissionDrain;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * GIVEN staged submissions WHEN the drain command runs THEN it validates the
 * limit, passes --apply through, prints every row and exits by the outcome.
 */
#[CoversClass(OpenFormulierenDrain::class)]
class OpenFormulierenDrainTest extends TestCase {

	/**
	 * The drain the command delegates to.
	 *
	 * @var SubmissionDrain&MockObject
	 */
	private SubmissionDrain&MockObject $drain;

	/**
	 * Fresh drain double per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->drain = $this->createMock(SubmissionDrain::class);
	}//end setUp()

	/**
	 * A tester around the command.
	 *
	 * @return CommandTester
	 */
	private function tester(): CommandTester {
		return new CommandTester(new OpenFormulierenDrain(drain: $this->drain));
	}//end tester()

	/**
	 * The command is registered under its occ name with both options.
	 *
	 * @return void
	 */
	public function testConfigureDeclaresNameAndOptions(): void {
		$command = new OpenFormulierenDrain(drain: $this->drain);

		$this->assertSame('integriq:openformulieren:drain', $command->getName());
		$this->assertTrue($command->getDefinition()->hasOption('apply'));
		$this->assertFalse($command->getDefinition()->getOption('apply')->acceptValue());
		$this->assertSame('1000', $command->getDefinition()->getOption('limit')->getDefault());
	}//end testConfigureDeclaresNameAndOptions()

	/**
	 * Limits that are not an integer in [1, 100000].
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function badLimits(): array {
		return [
			'zero'      => ['0'],
			'too large' => ['100001'],
			'negative'  => ['-5'],
			'not digit' => ['ten'],
			'decimal'   => ['1.5'],
		];
	}//end badLimits()

	/**
	 * A bad limit fails before the drain is touched.
	 *
	 * @param string $limit The --limit value.
	 *
	 * @return void
	 */
	#[DataProvider('badLimits')]
	public function testBadLimitFailsWithoutRunningTheDrain(string $limit): void {
		$this->drain->expects($this->never())->method('run');

		$tester = $this->tester();
		$code   = $tester->execute(['--limit' => $limit]);

		$this->assertSame(Command::FAILURE, $code);
		$this->assertStringContainsString('limit must be an integer in [1, 100000], got "' . $limit . '"', $this->flat($tester));
	}//end testBadLimitFailsWithoutRunningTheDrain()

	/**
	 * The boundary limits are accepted and passed through as an int.
	 *
	 * @return void
	 */
	public function testBoundaryLimitIsAccepted(): void {
		$this->drain->expects($this->once())
			->method('run')
			->with(false, 100000)
			->willReturn(['pending' => 0, 'drained' => 0, 'failed' => 0, 'rows' => []]);

		$this->assertSame(Command::SUCCESS, $this->tester()->execute(['--limit' => '100000']));
	}//end testBoundaryLimitIsAccepted()

	/**
	 * Without --apply it is a dry run with the default limit, rows listed and a note.
	 *
	 * @return void
	 */
	public function testDryRunListsRowsAndSucceeds(): void {
		$this->drain->expects($this->once())
			->method('run')
			->with(false, 1000)
			->willReturn(
				[
					'pending' => 2,
					'drained' => 0,
					'failed'  => 0,
					'rows'    => [
						['formSlug' => 'melding', 'uuid' => 'u-1', 'outcome' => 'pending'],
						['formSlug' => 'aanvraag', 'uuid' => 'u-2', 'outcome' => 'pending'],
					],
				]
			);

		$tester = $this->tester();
		$code   = $tester->execute([]);
		$out    = $this->flat($tester);

		$this->assertSame(Command::SUCCESS, $code);
		$this->assertStringContainsString('melding u-1: pending', $out);
		$this->assertStringContainsString('aanvraag u-2: pending', $out);
		$this->assertStringContainsString('Dry run: 2 submission(s) wait for a case.', $out);
		$this->assertStringNotContainsString('became a case', $out);
	}//end testDryRunListsRowsAndSucceeds()

	/**
	 * With --apply and nothing failed it reports success.
	 *
	 * @return void
	 */
	public function testApplyWithoutFailuresSucceeds(): void {
		$this->drain->expects($this->once())
			->method('run')
			->with(true, 25)
			->willReturn(
				[
					'pending' => 1,
					'drained' => 1,
					'failed'  => 0,
					'rows'    => [['formSlug' => 'melding', 'uuid' => 'u-1', 'outcome' => 'created case c-1']],
				]
			);

		$tester = $this->tester();
		$code   = $tester->execute(['--apply' => true, '--limit' => '25']);
		$out    = $this->flat($tester);

		$this->assertSame(Command::SUCCESS, $code);
		$this->assertStringContainsString('melding u-1: created case c-1', $out);
		$this->assertStringContainsString('1 submission(s) became a case, 0 failed; 1 were pending.', $out);
		$this->assertStringNotContainsString('Dry run', $out);
	}//end testApplyWithoutFailuresSucceeds()

	/**
	 * With --apply and a failure it still reports, but exits 1.
	 *
	 * @return void
	 */
	public function testApplyWithFailuresFails(): void {
		$this->drain->method('run')->willReturn(
			[
				'pending' => 2,
				'drained' => 1,
				'failed'  => 1,
				'rows'    => [],
			]
		);

		$tester = $this->tester();
		$code   = $tester->execute(['--apply' => true]);

		$this->assertSame(Command::FAILURE, $code);
		$this->assertStringContainsString('1 submission(s) became a case, 1 failed; 2 were pending.', $this->flat($tester));
	}//end testApplyWithFailuresFails()

	/**
	 * A drain that throws is reported and fails the command.
	 *
	 * @return void
	 */
	public function testDrainThatThrowsFails(): void {
		$this->drain->method('run')->willThrowException(new RuntimeException('no connection account'));

		$tester = $this->tester();
		$code   = $tester->execute(['--apply' => true]);

		$this->assertSame(Command::FAILURE, $code);
		$this->assertStringContainsString('The drain could not run: no connection account', $this->flat($tester));
	}//end testDrainThatThrowsFails()

	/**
	 * The display with SymfonyStyle's line wrapping collapsed to single spaces.
	 *
	 * @param CommandTester $tester The tester that ran.
	 *
	 * @return string
	 */
	private function flat(CommandTester $tester): string {
		return (string)preg_replace('/\s+/', ' ', $tester->getDisplay());
	}//end flat()
}//end class

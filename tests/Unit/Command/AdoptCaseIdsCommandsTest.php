<?php

/**
 * Tests for AdoptCaseJiraIds and AdoptCaseGitHubIds, the two case id adoption commands.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Command
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Command;

use OCA\Integriq\Command\AdoptCaseGitHubIds;
use OCA\Integriq\Command\AdoptCaseJiraIds;
use OCA\Integriq\Command\ContractIds\CaseGitHubIdsMigration;
use OCA\Integriq\Command\ContractIds\CaseJiraIdsMigration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Each command registers its own occ name with an --apply option and hands --apply to its own migration.
 *
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
 */
final class AdoptCaseIdsCommandsTest extends TestCase {
	/**
	 * The two commands: their class, their migration class and their occ name.
	 *
	 * @return array<string, array{0: class-string<Command>, 1: class-string, 2: string}>
	 */
	public static function commands(): array {
		return [
			'jira' => [AdoptCaseJiraIds::class, CaseJiraIdsMigration::class, 'integriq:contracts:adopt-case-jira-ids'],
			'github' => [AdoptCaseGitHubIds::class, CaseGitHubIdsMigration::class, 'integriq:contracts:adopt-case-github-ids'],
		];
	}//end commands()

	/**
	 * The command is named for occ, says it is a dry run by default and offers --apply.
	 *
	 * @param class-string<Command> $commandClass The command.
	 * @param class-string $migrationClass Its migration.
	 * @param string $name Its occ name.
	 *
	 * @return void
	 */
	#[DataProvider('commands')]
	public function testRegistersItsNameAndTheApplyOption(string $commandClass, string $migrationClass, string $name): void {
		$command = new $commandClass($this->createMock(type: $migrationClass));

		self::assertSame(expected: $name, actual: $command->getName());
		self::assertStringContainsString(needle: 'Dry run unless --apply is given.', haystack: $command->getDescription());
		self::assertTrue(condition: $command->getDefinition()->hasOption(name: 'apply'));
		self::assertFalse(condition: $command->getDefinition()->getOption(name: 'apply')->acceptValue());
	}//end testRegistersItsNameAndTheApplyOption()

	/**
	 * --apply reaches the command's own migration, and its counts are printed.
	 *
	 * @param class-string<Command> $commandClass The command.
	 * @param class-string $migrationClass Its migration.
	 * @param string $name Its occ name (asserted by the test above).
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) the data provider hands every test all three values.
	 */
	#[DataProvider('commands')]
	public function testHandsApplyToItsMigration(string $commandClass, string $migrationClass, string $name): void {
		$migration = $this->createMock(type: $migrationClass);
		$migration->expects($this->once())->method('run')->with(true)->willReturn(['scanned' => 4, 'failed' => 0]);

		$tester = new CommandTester(command: new $commandClass($migration));
		$tester->execute(input: ['--apply' => true]);

		self::assertSame(expected: 0, actual: $tester->getStatusCode());
		self::assertStringContainsString(needle: 'Applying.', haystack: $tester->getDisplay());
		self::assertMatchesRegularExpression(pattern: '/scanned\s+4/', string: $tester->getDisplay());
	}//end testHandsApplyToItsMigration()
}//end class

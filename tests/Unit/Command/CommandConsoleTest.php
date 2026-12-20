<?php

/**
 * CommandConsole: the --limit check, the --json mode and the JSON payload.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/source-credential-custody/spec.md#requirement-authentication-config-audit
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Command;

use OCA\Integriq\Command\CommandConsole;
use OCA\Integriq\Command\ConsoleRun;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The shared console steps of the credential-custody commands.
 */
#[CoversClass(CommandConsole::class)]
final class CommandConsoleTest extends TestCase {

	/**
	 * Build console input with the --limit and --json options.
	 *
	 * @param array<string, mixed> $options The options given.
	 *
	 * @return ArrayInput The input.
	 */
	private function input(array $options): ArrayInput {
		$definition = new InputDefinition([
			new InputOption('limit', null, InputOption::VALUE_REQUIRED, '', '1000'),
			new InputOption('json', null, InputOption::VALUE_NONE),
		]);

		return new ArrayInput($options, $definition);
	}//end input()

	/**
	 * A valid limit and --json start a run that carries both.
	 *
	 * @return void
	 */
	public function testAValidLimitAndJsonStartARun(): void {
		$output = new BufferedOutput();
		$run    = CommandConsole::startRun(input: $this->input(['--limit' => '25', '--json' => true]), output: $output);

		$this->assertInstanceOf(ConsoleRun::class, $run);
		$this->assertSame(25, $run->limit);
		$this->assertTrue($run->json);
		$this->assertSame($output, $run->output);
		$this->assertSame('', $output->fetch());
	}//end testAValidLimitAndJsonStartARun()

	/**
	 * Without --json the run is in human mode, with the default limit.
	 *
	 * @return void
	 */
	public function testWithoutJsonTheRunIsInHumanModeWithTheDefaultLimit(): void {
		$run = CommandConsole::startRun(input: $this->input([]), output: new BufferedOutput());

		$this->assertInstanceOf(ConsoleRun::class, $run);
		$this->assertSame(1000, $run->limit);
		$this->assertFalse($run->json);
	}//end testWithoutJsonTheRunIsInHumanModeWithTheDefaultLimit()

	/**
	 * Invalid limits start no run and say why.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function invalidLimits(): array {
		return [
			'not a number' => ['abc', 'limit must be an integer, got "abc"'],
			'negative'     => ['-5', 'limit must be an integer, got "-5"'],
			'decimal'      => ['2.5', 'limit must be an integer, got "2.5"'],
			'zero'         => ['0', 'limit must be in [1, 100000], got 0'],
			'too large'    => ['100001', 'limit must be in [1, 100000], got 100001'],
		];
	}//end invalidLimits()

	/**
	 * An invalid limit starts no run and reports the reason.
	 *
	 * @param string $limit    The --limit given.
	 * @param string $expected The error shown.
	 *
	 * @return void
	 */
	#[DataProvider('invalidLimits')]
	public function testAnInvalidLimitStartsNoRunAndSaysWhy(string $limit, string $expected): void {
		$output = new BufferedOutput();
		$run    = CommandConsole::startRun(input: $this->input(['--limit' => $limit]), output: $output);

		$this->assertNull($run);
		$this->assertStringContainsString($expected, preg_replace('/\s+/', ' ', $output->fetch()));
	}//end testAnInvalidLimitStartsNoRunAndSaysWhy()

	/**
	 * The bounds 1 and 100000 are both accepted.
	 *
	 * @return void
	 */
	public function testTheBoundsAreAccepted(): void {
		$io = new SymfonyStyle($this->input([]), new BufferedOutput());

		$this->assertSame(1, CommandConsole::readLimit(input: $this->input(['--limit' => '1']), io: $io));
		$this->assertSame(100000, CommandConsole::readLimit(input: $this->input(['--limit' => '100000']), io: $io));
	}//end testTheBoundsAreAccepted()

	/**
	 * The payload is written as pretty JSON with unescaped slashes.
	 *
	 * @return void
	 */
	public function testThePayloadIsWrittenAsPrettyJsonWithUnescapedSlashes(): void {
		$output = new BufferedOutput();
		$run    = new ConsoleRun(io: new SymfonyStyle($this->input([]), $output), output: $output);

		CommandConsole::writeJson(run: $run, payload: ['url' => 'https://example.com/a', 'count' => 2]);

		$this->assertSame("{\n    \"url\": \"https://example.com/a\",\n    \"count\": 2\n}\n", $output->fetch());
	}//end testThePayloadIsWrittenAsPrettyJsonWithUnescapedSlashes()
}//end class

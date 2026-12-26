<?php

/**
 * Tests for the console output the to-flow commands share.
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

use LogicException;
use OCA\Integriq\Command\GeneratedFlowOutput;
use OCA\Integriq\Exception\EntityNotMigratableException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;

/**
 * GeneratedFlowOutput prints a generated flow as text or bare JSON, prints a refusal with its reasons,
 * and lets any other error through. It runs in a small host command, as the three to-flow commands use it.
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
 */
final class GeneratedFlowOutputTest extends TestCase {
	/**
	 * A host command that generates the given flow or throws the given error.
	 *
	 * @param array<string, mixed> $flow  The flow generateFlow() returns.
	 * @param Throwable|null       $error What generateFlow() throws instead, if anything.
	 *
	 * @return CommandTester
	 */
	private function tester(array $flow, ?Throwable $error=null): CommandTester {
		$command = new class($flow, $error) extends Command {
			use GeneratedFlowOutput;

			private const REFUSAL = EntityNotMigratableException::class;

			/**
			 * Constructor.
			 *
			 * @param array<string, mixed> $flow  The flow to return.
			 * @param Throwable|null       $error The error to throw.
			 */
			public function __construct(private array $flow, private ?Throwable $error) {
				parent::__construct(name: 'integriq:test-to-flow');
			}

			/**
			 * Register --json.
			 *
			 * @return void
			 */
			protected function configure(): void {
				$this->addJsonOption();
			}

			/**
			 * Return the flow or throw.
			 *
			 * @param InputInterface $input The console input.
			 *
			 * @return array<string, mixed>
			 */
			public function generateFlow(InputInterface $input): array {
				if ($this->error !== null) {
					throw $this->error;
				}

				return $this->flow;
			}
		};

		return new CommandTester($command);
	}//end tester()

	/**
	 * Without --json, a success line names the disabled flow and the JSON follows.
	 *
	 * @return void
	 */
	public function testTextOutputNamesTheDisabledFlowAndPrintsTheJson(): void {
		$tester = $this->tester(flow: ['name' => 'Sync orders', 'url' => 'https://example.org/a/b']);

		$this->assertSame(expected: Command::SUCCESS, actual: $tester->execute([]));
		$display = $tester->getDisplay();
		$this->assertStringContainsString(needle: 'Generated a DISABLED flow "Sync orders"', haystack: $display);
		$this->assertStringContainsString(needle: 'nothing was created', haystack: $display);
		$this->assertStringContainsString(needle: '"url": "https://example.org/a/b"', haystack: $display);
	}//end testTextOutputNamesTheDisabledFlowAndPrintsTheJson()

	/**
	 * With --json, the output is the pretty JSON document and nothing else.
	 *
	 * @return void
	 */
	public function testJsonOutputIsTheDocumentAlone(): void {
		$flow   = ['name' => 'Sync orders', 'nodes' => [['id' => 'n1']]];
		$tester = $this->tester(flow: $flow);

		$this->assertSame(expected: Command::SUCCESS, actual: $tester->execute(['--json' => true]));
		$this->assertSame(expected: $flow, actual: json_decode($tester->getDisplay(), true));
		$this->assertStringNotContainsString(needle: 'DISABLED', haystack: $tester->getDisplay());
	}//end testJsonOutputIsTheDocumentAlone()

	/**
	 * The command's own refusal fails the command and lists its reasons.
	 *
	 * @return void
	 */
	public function testARefusalFailsAndListsItsReasons(): void {
		$refusal = new EntityNotMigratableException(
			subject: 'job 5',
			message: 'Job 5 cannot become a flow.',
			reasons: ['It has no target', 'Its schedule is empty']
		);
		$tester  = $this->tester(flow: [], error: $refusal);

		$this->assertSame(expected: Command::FAILURE, actual: $tester->execute([]));
		$display = $tester->getDisplay();
		$this->assertStringContainsString(needle: 'Job 5 cannot become a flow.', haystack: $display);
		$this->assertStringContainsString(needle: 'It has no target', haystack: $display);
		$this->assertStringContainsString(needle: 'Its schedule is empty', haystack: $display);
	}//end testARefusalFailsAndListsItsReasons()

	/**
	 * Any other error is not a refusal and is thrown on.
	 *
	 * @return void
	 */
	public function testAnotherErrorIsThrownOn(): void {
		$tester = $this->tester(flow: [], error: new LogicException('broken'));

		$this->expectException(exception: LogicException::class);
		$this->expectExceptionMessage(message: 'broken');
		$tester->execute([]);
	}//end testAnotherErrorIsThrownOn()
}//end class

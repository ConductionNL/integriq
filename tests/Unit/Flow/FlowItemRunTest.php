<?php

/**
 * Unit tests for FlowItemRun, the per-item loop of the call nodes.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\FlowItemRun;
use OCA\Integriq\Flow\FlowNodeException;
use OCA\Integriq\Flow\FlowNodeSupport;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Each item gets its result or, under `continue`, its error state; any other policy stops the step.
 */
class FlowItemRunTest extends TestCase {

	/**
	 * A run with the given policy and logger.
	 *
	 * @param string          $onError The policy.
	 * @param LoggerInterface $logger  The logger.
	 *
	 * @return FlowItemRun
	 */
	private function runWith(string $onError, LoggerInterface $logger): FlowItemRun {
		return new FlowItemRun(
			step: [
				'stepId' => 'step-1',
				'onError' => $onError,
				'output' => 'result',
				'logger' => $logger,
				'node' => 'TestNode',
				'failure' => fn (Throwable $error): FlowNodeException => new FlowNodeException(message: 'stopped: '.$error->getMessage(), previous: $error),
			]
		);
	}//end runWith()

	/**
	 * Results land under the output key, and pairedItem is kept or set to the index.
	 *
	 * @return void
	 */
	public function testResultsAndPairing(): void {
		$items = [
			['json' => ['n' => 1]],
			['json' => ['n' => 2], 'pairedItem' => ['item' => 7]],
		];
		$out = $this->runWith(onError: 'stop', logger: $this->createMock(LoggerInterface::class))
			->run(items: $items, perItem: fn (array $json): int => $json['n'] * 10);

		$this->assertSame(10, $out[0]['json']['result']);
		$this->assertSame(['item' => 0], $out[0]['pairedItem']);
		$this->assertSame(20, $out[1]['json']['result']);
		$this->assertSame(['item' => 7], $out[1]['pairedItem']);
	}//end testResultsAndPairing()

	/**
	 * Under `continue` a failed item carries error state, is logged, and the rest still run.
	 *
	 * @return void
	 */
	public function testContinueCarriesErrorState(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with($this->stringStartsWith('TestNode: item failed'), $this->arrayHasKey('stepId'));
		$out = $this->runWith(onError: 'continue', logger: $logger)->run(
			items: [['json' => ['n' => 0]], ['json' => ['n' => 3]]],
			perItem: function (array $json): int {
				if ($json['n'] === 0) {
					throw new RuntimeException('zero');
				}

				return $json['n'];
			}
		);

		$this->assertSame(['failed' => true, 'stepId' => 'step-1', 'message' => 'zero'], $out[0]['json'][FlowNodeSupport::ERROR_KEY]);
		$this->assertArrayNotHasKey('result', $out[0]['json']);
		$this->assertSame(3, $out[1]['json']['result']);
	}//end testContinueCarriesErrorState()

	/**
	 * Any other policy raises the node's own exception, wrapping the failure.
	 *
	 * @return void
	 */
	public function testStopRaisesTheNodeException(): void {
		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessage('stopped: boom');
		$this->runWith(onError: 'stop', logger: $this->createMock(LoggerInterface::class))->run(
			items: [['json' => []]],
			perItem: fn (array $json): never => throw new RuntimeException('boom')
		);
	}//end testStopRaisesTheNodeException()
	/**
	 * FlowNodeSupport::itemRun writes under the configured output key, else the node's default,
	 * and hands the step id to the node's failure builder.
	 *
	 * @return void
	 */
	public function testItemRunReadsTheOutputKeyAndStepId(): void {
		$node = [
			'name' => 'TestNode',
			'id' => 'test.node',
			'output' => 'fallback',
			'logger' => $this->createMock(LoggerInterface::class),
			'failure' => fn (string $stepId, Throwable $error): FlowNodeException => new FlowNodeException(message: $stepId.': '.$error->getMessage()),
		];
		$items = [['json' => ['n' => 4]]];
		$double = fn (array $json): int => $json['n'] * 2;

		$custom = FlowNodeSupport::itemRun(call: new FlowNodeCall(items: $items, config: ['output' => ' doubled ', 'stepId' => 's-9'], context: []), node: $node);
		$this->assertSame(8, $custom->run(items: $items, perItem: $double)[0]['json']['doubled']);

		$default = FlowNodeSupport::itemRun(call: new FlowNodeCall(items: $items, config: ['output' => '  ', 'stepId' => 's-9'], context: []), node: $node);
		$this->assertSame(8, $default->run(items: $items, perItem: $double)[0]['json']['fallback']);

		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessage('s-9: boom');
		$custom->run(items: $items, perItem: fn (array $json): never => throw new \RuntimeException('boom'));
	}//end testItemRunReadsTheOutputKeyAndStepId()
}//end class

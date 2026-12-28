<?php

/**
 * Unit tests for ContractPageWriter: one bulk upsert when it works, a per-contract fallback when it does not, and a FlowNodeException per contract that still fails.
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

use OCA\Integriq\Flow\ContractPageWriter;
use OCA\Integriq\Flow\FlowNodeException;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(\OCA\Integriq\Flow\ContractPageWriter::class)]
class ContractPageWriterTest extends TestCase {

	/**
	 * The batches persistBulk was called with.
	 *
	 * @var list<array>
	 */
	private array $batches = [];

	protected function setUp(): void {
		$this->batches = [];
	}//end setUp()

	public function testNoPayloadsWritesNothing(): void {
		$this->assertSame([], $this->writer(failing: [])->persist([], 'sync-1'));
		$this->assertSame([], $this->batches);
	}//end testNoPayloadsWritesNothing()

	public function testAWorkingBulkUpsertIsOneCall(): void {
		$payloads = [['uuid' => 'a', 'originId' => '1'], ['uuid' => 'b', 'originId' => '2']];

		$this->assertSame([], $this->writer(failing: [])->persist($payloads, 'sync-1'));
		$this->assertSame([$payloads], $this->batches);
	}//end testAWorkingBulkUpsertIsOneCall()

	public function testAFailedBulkFallsBackToOneByOneAndReportsOnlyTheFailures(): void {
		$payloads = [['uuid' => 'a', 'originId' => '1'], ['uuid' => 'b', 'originId' => '2'], ['uuid' => 'c']];
		$logger   = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			$this->stringContains('committing one by one'),
			$this->callback(static fn (array $context): bool => $context['synchronization'] === 'sync-1')
		);

		$failed = $this->writer(failing: ['b', 'c'], logger: $logger)->persist($payloads, 'sync-1');

		$this->assertSame([$payloads, [$payloads[0]], [$payloads[1]], [$payloads[2]]], $this->batches);
		$this->assertSame(['b', 'c'], array_keys($failed));
		$this->assertInstanceOf(FlowNodeException::class, $failed['b']);
		$this->assertSame(
			'The contract for source object "2" of synchronization "sync-1" could not be committed: no b',
			$failed['b']->getMessage()
		);
		$this->assertSame(['kind' => 'contract', 'synchronization' => 'sync-1', 'originId' => '2'], $failed['b']->getDetails());
		$this->assertInstanceOf(RuntimeException::class, $failed['b']->getPrevious());
		$this->assertNull($failed['c']->getDetails()['originId']);
		$this->assertStringContainsString('source object ""', $failed['c']->getMessage());
	}//end testAFailedBulkFallsBackToOneByOneAndReportsOnlyTheFailures()

	/**
	 * A writer whose service refuses any batch holding one of the failing uuids.
	 *
	 * @param list<string>         $failing Uuids the service refuses.
	 * @param LoggerInterface|null $logger  The logger.
	 *
	 * @return ContractPageWriter The writer.
	 */
	private function writer(array $failing, ?LoggerInterface $logger=null): ContractPageWriter {
		$contracts = $this->createMock(SynchronizationContractServiceInterface::class);
		$contracts->method('persistBulk')->willReturnCallback(
			function (array $contracts) use ($failing) {
				$this->batches[] = $contracts;
				foreach ($contracts as $contract) {
					if (in_array($contract['uuid'], $failing, true) === true) {
						throw new RuntimeException('no ' . $contract['uuid']);
					}
				}

				return [];
			}
		);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $params = []): string => vsprintf($text, $params));

		return new ContractPageWriter(contracts: $contracts, l10n: $l10n, logger: ($logger ?? $this->createMock(LoggerInterface::class)));
	}//end writer()
}//end class

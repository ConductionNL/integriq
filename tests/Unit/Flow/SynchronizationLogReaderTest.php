<?php

/**
 * Unit tests for SynchronizationLogReader: the per-object outcomes and the summary read from a synchronization log.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\SynchronizationLogReader;
use PHPUnit\Framework\TestCase;

/**
 * Objects from contracts with embedded payloads, and the counts summary.
 */
class SynchronizationLogReaderTest extends TestCase {

	public function testEachContractBecomesAnObjectWithItsEmbeddedPayload(): void {
		$log = [
			'result' => [
				'contracts' => ['c1', 'c2', 'c3'],
				'_embed' => [
					'contracts' => [
						['targetId' => 't1', 'originId' => 'o1', 'targetLastAction' => 'create'],
						['targetId' => '', 'originId' => 'o2'],
						'not-an-array',
					],
				],
			],
		];
		$objects = (new SynchronizationLogReader())->objectsFrom($log);
		$this->assertCount(3, $objects);
		$this->assertSame(
			['objectId' => 't1', 'originId' => 'o1', 'targetId' => 't1', 'outcome' => 'create', 'contract' => 'c1', 'object' => $log['result']['_embed']['contracts'][0]],
			$objects[0]
		);
		$this->assertSame('o2', $objects[1]['objectId']);
		$this->assertSame('unchanged', $objects[1]['outcome']);
		$this->assertSame('c3', $objects[2]['objectId']);
		$this->assertSame([], $objects[2]['object']);
		$this->assertNull($objects[2]['originId']);

	}//end testEachContractBecomesAnObjectWithItsEmbeddedPayload()

	public function testContractsWithoutEmbedFallBackToTheContractId(): void {
		$objects = (new SynchronizationLogReader())->objectsFrom(['result' => ['contracts' => ['x' => 'c9']]]);
		$this->assertSame('c9', $objects[0]['objectId']);
		$this->assertSame('c9', $objects[0]['contract']);

	}//end testContractsWithoutEmbedFallBackToTheContractId()

	public function testALogWithoutResultHasNoObjects(): void {
		$this->assertSame([], (new SynchronizationLogReader())->objectsFrom([]));

	}//end testALogWithoutResultHasNoObjects()

	public function testSummaryCountsDefaultToZero(): void {
		$summary = (new SynchronizationLogReader())->summaryFrom(
			['uuid' => 'run-1', 'id' => 7, 'message' => 'done', 'result' => ['objects' => ['found' => '4', 'created' => 2]]],
			'sync-a'
		);
		$this->assertSame(
			['synchronization' => 'sync-a', 'runId' => 'run-1', 'message' => 'done', 'found' => 4, 'created' => 2, 'updated' => 0, 'deleted' => 0, 'skipped' => 0, 'invalid' => 0],
			$summary
		);

	}//end testSummaryCountsDefaultToZero()

	public function testSummaryRunIdFallsBackToTheNumericId(): void {
		$reader = new SynchronizationLogReader();
		$this->assertSame(7, $reader->summaryFrom(['id' => 7], 's')['runId']);
		$this->assertNull($reader->summaryFrom([], 's')['runId']);

	}//end testSummaryRunIdFallsBackToTheNumericId()
}//end class

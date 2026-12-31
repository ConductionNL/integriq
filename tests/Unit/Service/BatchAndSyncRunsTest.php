<?php

/**
 * Unit tests for AgentToolBatch, ScimRead and ConnectionSyncRun defaults.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Directory\ScimRead;
use OCA\Integriq\Mcp\AgentToolBatch;
use OCA\Integriq\Service\ConnectionSyncRun;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * Starting state of three run objects.
 */
class BatchAndSyncRunsTest extends TestCase {

	public function testAnAgentToolBatchStartsWithoutIdsOrAgent(): void {
		$batch = new AgentToolBatch(tool: 'objects.create', store: 'approvals');
		$this->assertSame('objects.create', $batch->tool);
		$this->assertSame('approvals', $batch->store);
		$this->assertSame([], $batch->ids);
		$this->assertNull($batch->agentId);
		$this->assertSame([], $batch->record);

	}//end testAnAgentToolBatchStartsWithoutIdsOrAgent()

	public function testAScimReadStartsAtIndexOneInPagesOfTwoHundred(): void {
		$connection = new ObjectEntity();
		$read = new ScimRead(connection: $connection, endpoint: '/Users');
		$this->assertSame($connection, $read->connection);
		$this->assertSame('/Users', $read->endpoint);
		$this->assertSame(1, $read->startIndex);
		$this->assertSame(200, $read->pageSize);
		$this->assertSame([], $read->rows);

	}//end testAScimReadStartsAtIndexOneInPagesOfTwoHundred()

	public function testAConnectionSyncStartsWithZeroCounts(): void {
		$run = new ConnectionSyncRun(app: 'pipelinq', version: '1.2.0');
		$this->assertSame('pipelinq', $run->app);
		$this->assertSame('1.2.0', $run->version);
		$this->assertSame([], $run->existing);
		$this->assertSame(['created' => 0, 'updated' => 0, 'deleted' => 0, 'unchanged' => 0, 'skipped' => []], $run->summary);

	}//end testAConnectionSyncStartsWithZeroCounts()
}//end class

<?php

/**
 * Unit tests for SourceCallRun and ContractRun: the per-run state objects of the source-call and contract steps.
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

use OCA\Integriq\Flow\SourceCallRun;
use OCA\Integriq\Service\Synchronization\ContractRun;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * Construction and defaults.
 */
class RunStateObjectsTest extends TestCase {

	public function testASourceCallRunKeepsItsConfigAndSourceAndStartsEmpty(): void {
		$source = new ObjectEntity();
		$run = new SourceCallRun(config: ['method' => 'GET'], source: $source);
		$this->assertSame(['method' => 'GET'], $run->config);
		$this->assertSame($source, $run->source);
		$this->assertSame(0, $run->index);
		foreach (['items', 'accepted', 'endpoints', 'records', 'settled', 'references', 'sources', 'unresolved'] as $list) {
			$this->assertSame([], $run->{$list}, $list);
		}

		foreach (['reference', 'method', 'outputKey', 'onError', 'stepId', 'decode'] as $text) {
			$this->assertSame('', $run->{$text}, $text);
		}

	}//end testASourceCallRunKeepsItsConfigAndSourceAndStartsEmpty()

	public function testASourceCallRunMayHaveNoSource(): void {
		$this->assertNull((new SourceCallRun(config: [], source: null))->source);

	}//end testASourceCallRunMayHaveNoSource()

	public function testAContractRunIsNotATestOrForcedByDefault(): void {
		$run = new ContractRun();
		$this->assertFalse($run->isTest);
		$this->assertFalse($run->force);
		$this->assertNull($run->synchronization);
		$this->assertNull($run->mutationType);
		$this->assertNull($run->trace);
		$this->assertNull($run->contractLog);
		$this->assertSame([], $run->object);
		$this->assertSame([], $run->objectBeforeMapping);
		$this->assertSame('', $run->originHash);

	}//end testAContractRunIsNotATestOrForcedByDefault()
}//end class

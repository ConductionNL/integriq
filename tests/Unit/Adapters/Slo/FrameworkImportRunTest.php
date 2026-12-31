<?php

/**
 * Unit tests for FrameworkImportRun: the aggregate profile check and the loaded root uuid and info.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Adapters\Slo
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

namespace OCA\Integriq\Tests\Unit\Adapters\Slo;
use OCA\Integriq\Adapters\Slo\FrameworkImportRun;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Adapters\Slo\FrameworkImportRun::class)]
class FrameworkImportRunTest extends TestCase {

	public function testStartsEmptyForItsSetAndTenant(): void {
		$run = new FrameworkImportRun('kerndoelen', 'tenant-1');

		$this->assertSame('kerndoelen', $run->setKey);
		$this->assertSame('tenant-1', $run->tenantId);
		$this->assertSame('', $run->frameworkUuid);
		$this->assertSame([], $run->stats);
	}//end testStartsEmptyForItsSetAndTenant()

	public function testIsAggregateOnlyForTheAggregateProfile(): void {
		$run = new FrameworkImportRun('set', 't');
		$run->profile = ['framework' => 'aggregate'];
		$this->assertTrue($run->isAggregate());

		$run->profile = ['framework' => 'single'];
		$this->assertFalse($run->isAggregate());
	}//end testIsAggregateOnlyForTheAggregateProfile()

	public function testReadsTheLoadedRoot(): void {
		$run = new FrameworkImportRun('set', 't');
		$run->loaded = ['rootUuid' => 'u-1', 'rootInfo' => ['title' => 'Root']];

		$this->assertSame('u-1', $run->rootUuid());
		$this->assertSame(['title' => 'Root'], $run->rootInfo());

		$run->loaded = ['rootUuid' => null, 'rootInfo' => []];
		$this->assertNull($run->rootUuid());
	}//end testReadsTheLoadedRoot()
}//end class

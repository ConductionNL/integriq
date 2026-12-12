<?php

/**
 * Unit tests for ColumnMapping.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Migration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Migration;

use OCA\Integriq\Migration\ColumnMapping;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Column mappings: stored shape, getters and row mapping.
 */
#[CoversClass(ColumnMapping::class)]
final class ColumnMappingTest extends TestCase {

	/**
	 * A stored mapping reads back with its members, and maps only present columns.
	 *
	 * @return void
	 */
	public function testFromArrayAndApply(): void {
		$mapping = ColumnMapping::fromArray(
			stored: [
				'name'             => 'persons',
				'kind'             => 'csv',
				'columns'          => ['Naam' => 'name', 'BSN' => 'bsn', 'Roepnaam' => 'name'],
				'identifierColumn' => 'BSN',
				'version'          => 3,
			]
		);

		$this->assertSame('persons', $mapping->getName());
		$this->assertSame('csv', $mapping->getKind());
		$this->assertSame(3, $mapping->getVersion());
		$this->assertSame('BSN', $mapping->getIdentifierColumn());
		$this->assertSame(['name', 'bsn'], $mapping->targetFields());
		$this->assertSame(['name' => 'Jan'], $mapping->apply(row: ['Naam' => 'Jan', 'Other' => 'x']));
	}//end testFromArrayAndApply()

	/**
	 * A stored mapping without columns is refused.
	 *
	 * @return void
	 */
	public function testFromArrayWithoutColumnsThrows(): void {
		$this->expectException(\InvalidArgumentException::class);
		ColumnMapping::fromArray(stored: ['name' => 'x', 'columns' => []]);
	}//end testFromArrayWithoutColumnsThrows()
}//end class

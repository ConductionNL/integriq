<?php

/**
 * Tests for the page an Objecten list request asks for.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Objecten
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

namespace OCA\Integriq\Tests\Unit\Service\Objecten;

use OCA\Integriq\Service\Objecten\ObjectPage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The page size is clamped between 1 and the maximum, the page number is at least 1,
 * and the neighbours exist only within the total.
 */
#[CoversClass(ObjectPage::class)]
final class ObjectPageTest extends TestCase {
	/**
	 * Without paging parameters the first page of the default size is asked for.
	 *
	 * @return void
	 */
	public function testWithoutParametersItIsTheFirstPageOfTheDefaultSize(): void {
		$page = new ObjectPage(type: 'zaak', query: []);

		$this->assertSame(expected: 'zaak', actual: $page->type);
		$this->assertSame(expected: 100, actual: $page->size);
		$this->assertSame(expected: 1, actual: $page->number);
		$this->assertSame(expected: 0, actual: $page->offset());
		$this->assertNull(actual: $page->previous());
	}//end testWithoutParametersItIsTheFirstPageOfTheDefaultSize()

	/**
	 * The size is clamped to 1 to 500 and the number to at least 1.
	 *
	 * @return void
	 */
	public function testTheSizeAndNumberAreClamped(): void {
		$this->assertSame(expected: 500, actual: (new ObjectPage(type: 't', query: ['pageSize' => '501']))->size);
		$this->assertSame(expected: 500, actual: (new ObjectPage(type: 't', query: ['pageSize' => 500]))->size);
		$this->assertSame(expected: 1, actual: (new ObjectPage(type: 't', query: ['pageSize' => '0']))->size);
		$this->assertSame(expected: 1, actual: (new ObjectPage(type: 't', query: ['pageSize' => '-5']))->size);
		$this->assertSame(expected: 1, actual: (new ObjectPage(type: 't', query: ['page' => '0']))->number);
		$this->assertSame(expected: 1, actual: (new ObjectPage(type: 't', query: ['page' => 'x']))->number);
	}//end testTheSizeAndNumberAreClamped()

	/**
	 * The offset skips the earlier pages, and the neighbours stay within the total.
	 *
	 * @return void
	 */
	public function testTheOffsetAndTheNeighbours(): void {
		$page = new ObjectPage(type: 't', query: ['pageSize' => '10', 'page' => '3']);

		$this->assertSame(expected: 20, actual: $page->offset());
		$this->assertSame(expected: 2, actual: $page->previous());
		$this->assertSame(expected: 4, actual: $page->next(total: 31));
		$this->assertNull(actual: $page->next(total: 30));
		$this->assertNull(actual: $page->next(total: 0));
		$this->assertSame(expected: '', actual: $page->baseUrl);
	}//end testTheOffsetAndTheNeighbours()
}//end class

<?php

/**
 * The page a list request of the objects API asks for.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Objecten;

use OCA\Integriq\Service\Objecten\ObjectEndpointHandler;
use OCA\Integriq\Service\Objecten\ObjectPage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @spec openspec/specs/objecten-api-facade/spec.md
 */
final class ObjectPageTest extends TestCase {

	/**
	 * Without a query the page is the first one at the default size.
	 *
	 * @return void
	 */
	public function testWithoutAQueryThePageIsTheFirstAtTheDefaultSize(): void {
		$page = new ObjectPage(type: 'ot-1', query: []);

		$this->assertSame(expected: 'ot-1', actual: $page->type);
		$this->assertSame(expected: ObjectEndpointHandler::PAGE_SIZE, actual: $page->size);
		$this->assertSame(expected: 1, actual: $page->number);
		$this->assertSame(expected: 0, actual: $page->offset());
		$this->assertSame(expected: '', actual: $page->baseUrl);
	}//end testWithoutAQueryThePageIsTheFirstAtTheDefaultSize()

	/**
	 * The size is kept between 1 and the maximum, and the page number never drops below 1.
	 *
	 * @param array<string,mixed> $query    The query.
	 * @param int                 $size     The size the page takes.
	 * @param int                 $number   The page number it takes.
	 *
	 * @return void
	 */
	#[DataProvider('clampProvider')]
	public function testSizeAndNumberAreClamped(array $query, int $size, int $number): void {
		$page = new ObjectPage(type: 't', query: $query);

		$this->assertSame(expected: $size, actual: $page->size);
		$this->assertSame(expected: $number, actual: $page->number);
	}//end testSizeAndNumberAreClamped()

	/**
	 * Queries with values out of range.
	 *
	 * @return array<string, array{0: array<string,mixed>, 1: int, 2: int}>
	 */
	public static function clampProvider(): array {
		return [
			'size zero' => [['pageSize' => 0], 1, 1],
			'negative size' => [['pageSize' => -5, 'page' => -2], 1, 1],
			'size above the maximum' => [['pageSize' => (ObjectEndpointHandler::MAX_PAGE_SIZE + 50)], ObjectEndpointHandler::MAX_PAGE_SIZE, 1],
			'size and page as strings' => [['pageSize' => '7', 'page' => '3'], 7, 3],
			'page zero' => [['page' => 0], ObjectEndpointHandler::PAGE_SIZE, 1],
		];
	}//end clampProvider()

	/**
	 * The offset counts the objects before the page.
	 *
	 * @return void
	 */
	public function testTheOffsetCountsTheObjectsBeforeThePage(): void {
		$this->assertSame(expected: 20, actual: (new ObjectPage(type: 't', query: ['pageSize' => 10, 'page' => 3]))->offset());
	}//end testTheOffsetCountsTheObjectsBeforeThePage()

	/**
	 * The next page exists only while the pages so far do not reach the total.
	 *
	 * @return void
	 */
	public function testTheNextPageExistsUntilTheTotalIsReached(): void {
		$page = new ObjectPage(type: 't', query: ['pageSize' => 10, 'page' => 2]);

		$this->assertSame(expected: 3, actual: $page->next(total: 21));
		$this->assertNull(actual: $page->next(total: 20));
		$this->assertNull(actual: $page->next(total: 0));
	}//end testTheNextPageExistsUntilTheTotalIsReached()

	/**
	 * The previous page exists from the second page on.
	 *
	 * @return void
	 */
	public function testThePreviousPageExistsFromTheSecondPageOn(): void {
		$this->assertNull(actual: (new ObjectPage(type: 't', query: ['page' => 1]))->previous());
		$this->assertSame(expected: 2, actual: (new ObjectPage(type: 't', query: ['page' => 3]))->previous());
	}//end testThePreviousPageExistsFromTheSecondPageOn()
}//end class

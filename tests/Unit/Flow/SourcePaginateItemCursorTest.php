<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);


declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\SourcePaginateItemCursor;
use OCA\OpenRegister\Service\Flow\FlowPageCursor;
use PHPUnit\Framework\TestCase;

/**
 * One pass of a source paginate step reads one item of several, each over its own pages.
 *
 * @covers \OCA\Integriq\Flow\SourcePaginateItemCursor
 *
 * @spec openspec/specs/flow-sync-steps/spec.md
 */
class SourcePaginateItemCursorTest extends TestCase {

	/**
	 * With one item or none the loop's own cursor is the page cursor and answers pass straight through.
	 *
	 * @return void
	 */
	public function testASingleItemUsesTheLoopCursorAsItIs(): void {
		$loop   = new FlowPageCursor(current: 'page-2');
		$cursor = new SourcePaginateItemCursor(loop: $loop, itemCount: 1);

		self::assertSame(expected: $loop, actual: $cursor->page());
		self::assertSame(expected: ['a' => 1], actual: $cursor->itemOfThisPass(items: ['a' => 1]));

		$cursor->answer();
		self::assertFalse(condition: $loop->answered());
	}//end testASingleItemUsesTheLoopCursorAsItIs()

	/**
	 * The first pass of several items starts at the first item and its first page.
	 *
	 * @return void
	 */
	public function testTheFirstPassStartsAtTheFirstItem(): void {
		$cursor = new SourcePaginateItemCursor(loop: new FlowPageCursor(), itemCount: 3);

		self::assertNull(actual: $cursor->page()->current());
		self::assertSame(expected: ['x' => 'one'], actual: $cursor->itemOfThisPass(items: ['x' => 'one', 'y' => 'two', 'z' => 'three']));
	}//end testTheFirstPassStartsAtTheFirstItem()

	/**
	 * The loop's cursor names the item and the page of this pass; the item keeps its key.
	 *
	 * @return void
	 */
	public function testTheLoopCursorNamesTheItemAndItsPage(): void {
		$loop   = new FlowPageCursor(current: ['item' => 1, 'page' => 'p3']);
		$cursor = new SourcePaginateItemCursor(loop: $loop, itemCount: 3);

		self::assertSame(expected: 'p3', actual: $cursor->page()->current());
		self::assertSame(expected: ['y' => 'two'], actual: $cursor->itemOfThisPass(items: ['x' => 'one', 'y' => 'two', 'z' => 'three']));
	}//end testTheLoopCursorNamesTheItemAndItsPage()

	/**
	 * A negative item in the cursor is read as the first item.
	 *
	 * @return void
	 */
	public function testANegativeItemIsTheFirstItem(): void {
		$cursor = new SourcePaginateItemCursor(loop: new FlowPageCursor(current: ['item' => -4]), itemCount: 2);

		self::assertSame(expected: ['a' => 1], actual: $cursor->itemOfThisPass(items: ['a' => 1, 'b' => 2]));
	}//end testANegativeItemIsTheFirstItem()

	/**
	 * While the item has another page the loop is told to come back for that item with the next page.
	 *
	 * @return void
	 */
	public function testAnotherPageKeepsTheSameItem(): void {
		$loop   = new FlowPageCursor(current: ['item' => 1, 'page' => null]);
		$cursor = new SourcePaginateItemCursor(loop: $loop, itemCount: 3);
		$cursor->page()->next(cursor: 'p2');

		$cursor->answer();

		self::assertSame(expected: ['item' => 1, 'page' => 'p2'], actual: $loop->nextCursor());
	}//end testAnotherPageKeepsTheSameItem()

	/**
	 * When an item has no further page the loop moves to the next item's first page.
	 *
	 * @return void
	 */
	public function testAFinishedItemMovesToTheNextItem(): void {
		$loop   = new FlowPageCursor(current: ['item' => 0, 'page' => null]);
		$cursor = new SourcePaginateItemCursor(loop: $loop, itemCount: 2);

		$cursor->answer();

		self::assertSame(expected: ['item' => 1, 'page' => null], actual: $loop->nextCursor());
	}//end testAFinishedItemMovesToTheNextItem()

	/**
	 * When the last item has no further page the loop ends.
	 *
	 * @return void
	 */
	public function testTheLastItemEndsTheLoop(): void {
		$loop   = new FlowPageCursor(current: ['item' => 1, 'page' => null]);
		$cursor = new SourcePaginateItemCursor(loop: $loop, itemCount: 2);

		$cursor->answer();

		self::assertTrue(condition: $loop->answered());
		self::assertFalse(condition: $loop->hasNext());
	}//end testTheLastItemEndsTheLoop()
}//end class

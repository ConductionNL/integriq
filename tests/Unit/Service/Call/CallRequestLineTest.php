<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Call;

use OCA\Integriq\Service\Call\CallRequestLine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * CallRequestLine is the method and path of a call, without its query string.
 */
#[CoversClass(\OCA\Integriq\Service\Call\CallRequestLine::class)]
final class CallRequestLineTest extends TestCase {

	/**
	 * The method is trimmed and upper-cased.
	 *
	 * @return void
	 */
	public function testTheMethodIsNormalised(): void {
		$line = new CallRequestLine(' get ', '/items');

		$this->assertSame('GET', $line->method);
		$this->assertSame('/items', $line->path);
	}//end testTheMethodIsNormalised()

	/**
	 * A query string or fragment is cut from the path.
	 *
	 * @return void
	 */
	public function testQueryAndFragmentAreDropped(): void {
		$this->assertSame('/items', (new CallRequestLine('GET', '/items?page=2'))->path);
		$this->assertSame('/items', (new CallRequestLine('GET', '/items#top'))->path);
		$this->assertSame('/items', (new CallRequestLine('GET', "/items?a=1\n&b=2"))->path);
	}//end testQueryAndFragmentAreDropped()

	/**
	 * A line is complete only with both a method and a path.
	 *
	 * @return void
	 */
	public function testCompleteNeedsMethodAndPath(): void {
		$this->assertTrue((new CallRequestLine('GET', '/a'))->isComplete());
		$this->assertFalse((new CallRequestLine('', '/a'))->isComplete());
		$this->assertFalse((new CallRequestLine('  ', '/a'))->isComplete());
		$this->assertFalse((new CallRequestLine('GET', ''))->isComplete());
		$this->assertFalse((new CallRequestLine('GET', '?only=query'))->isComplete());
	}//end testCompleteNeedsMethodAndPath()

	/**
	 * Two lines are equal when method and path match, whatever the query.
	 *
	 * @return void
	 */
	public function testEqualsIgnoresTheQuery(): void {
		$line = new CallRequestLine('get', '/a?x=1');

		$this->assertTrue($line->equals(new CallRequestLine('GET', '/a?y=2')));
		$this->assertFalse($line->equals(new CallRequestLine('POST', '/a')));
		$this->assertFalse($line->equals(new CallRequestLine('GET', '/b')));
	}//end testEqualsIgnoresTheQuery()

	/**
	 * The description is the method, a space and the path.
	 *
	 * @return void
	 */
	public function testDescribeJoinsMethodAndPath(): void {
		$this->assertSame('DELETE /a/1', (new CallRequestLine('delete', '/a/1?force=1'))->describe());
	}//end testDescribeJoinsMethodAndPath()
}//end class

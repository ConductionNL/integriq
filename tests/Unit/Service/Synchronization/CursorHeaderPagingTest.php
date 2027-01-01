<?php

/**
 * CursorHeaderPaging: the next cursor from a response header, and the request that sends it.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Synchronization
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/sync-cursor-header-pagination/specs/synchronization-engine/spec.md#requirement-a-synchronization-follows-a-next-page-cursor-from-a-response-header
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Synchronization;

use OCA\Integriq\Service\Synchronization\CursorHeaderPaging;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Service\Synchronization\CursorHeaderPaging::class)]
#[UsesClass(\OCA\Integriq\Service\Call\PaceHeaders::class)]
class CursorHeaderPagingTest extends TestCase {

	/**
	 * The cursor is read in any header case; has-more false or absent ends the read.
	 *
	 * @return void
	 */
	public function testTheNextCursorAndTheHasMoreSignal(): void {
		$paging = new CursorHeaderPaging(sourceConfig: ['cursorHeader' => 'X-Next-Cursor', 'hasMoreHeader' => 'X-Has-More']);

		$this->assertSame('c-2', $paging->next(headers: ['x-next-cursor' => ['c-2'], 'X-Has-More' => 'true']));
		$this->assertSame('c-2', $paging->next(headers: ['X-Next-Cursor' => 'c-2', 'x-has-more' => ['1']]));
		$this->assertNull($paging->next(headers: ['X-Next-Cursor' => 'c-2', 'X-Has-More' => 'false']));
		$this->assertNull($paging->next(headers: ['X-Next-Cursor' => 'c-2']), 'an absent has-more header ends the read');
		$this->assertNull($paging->next(headers: ['X-Has-More' => 'true']), 'has-more without a cursor ends the read');
	}//end testTheNextCursorAndTheHasMoreSignal()

	/**
	 * Without a has-more header, a missing or empty cursor ends the read.
	 *
	 * @return void
	 */
	public function testWithoutAHasMoreHeaderTheCursorDecides(): void {
		$paging = new CursorHeaderPaging(sourceConfig: ['cursorHeader' => 'X-Next-Cursor']);

		$this->assertSame('c-3', $paging->next(headers: ['X-Next-Cursor' => ' c-3 ']));
		$this->assertNull($paging->next(headers: ['X-Next-Cursor' => '']));
		$this->assertNull($paging->next(headers: []));
		$this->assertNull((new CursorHeaderPaging(sourceConfig: []))->next(headers: ['X-Next-Cursor' => 'c-3']));
	}//end testWithoutAHasMoreHeaderTheCursorDecides()

	/**
	 * The cursor goes into the configured query parameter, the rest of the query is kept, and a repeated cursor ends the read.
	 *
	 * @return void
	 */
	public function testTheCursorIsSentAsTheQueryParameter(): void {
		$paging = new CursorHeaderPaging(sourceConfig: ['cursorHeader' => 'X-Next-Cursor', 'cursorParameter' => 'cursor']);

		$config = $paging->apply(config: ['query' => ['council' => 'a']], cursor: 'c-2');
		$this->assertSame(['council' => 'a', 'cursor' => 'c-2'], $config['query']);
		$this->assertNull($paging->apply(config: $config, cursor: 'c-2'), 'a repeated cursor ends the read');
		$this->assertSame(['after' => 'c-9'], (new CursorHeaderPaging(sourceConfig: ['cursorParameter' => 'after']))->apply(config: [], cursor: 'c-9')['query']);
		$this->assertSame(['cursor' => 'c-9'], (new CursorHeaderPaging(sourceConfig: []))->apply(config: [], cursor: 'c-9')['query']);
	}//end testTheCursorIsSentAsTheQueryParameter()
}//end class

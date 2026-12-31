<?php

/**
 * Integriq — ReadPage tests.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Exchange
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

namespace OCA\Integriq\Tests\Unit\Service\Exchange;

use Error;
use OCA\Integriq\Service\Exchange\ReadPage;
use OCA\Integriq\Service\Exchange\ExchangeReadModel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A read page names the limit and offset of one read, and its cap starts at the read model maximum.
 *
 * @spec openspec/specs/exchange-jobs/spec.md#requirement-req-008-apps-read-their-own-jobs-through-the-read-model
 */
#[CoversClass(ReadPage::class)]
final class ReadPageTest extends TestCase {

	/**
	 * A page names its limit and offset, and its cap starts at the read model maximum.
	 *
	 * @return void
	 */
	public function testItNamesTheLimitOffsetAndStartsAtTheReadModelCap(): void {
		$page = new ReadPage(limit: 50, offset: 100);

		$this->assertSame(expected: 50, actual: $page->limit);
		$this->assertSame(expected: 100, actual: $page->offset);
		$this->assertSame(expected: ExchangeReadModel::MAX_LIMIT, actual: $page->cap);
	}//end testItNamesTheLimitOffsetAndStartsAtTheReadModelCap()

	/**
	 * The cap can be lowered for one page without touching another page.
	 *
	 * @return void
	 */
	public function testTheCapOfOnePageDoesNotChangeAnother(): void {
		$first  = new ReadPage(limit: 10, offset: 0);
		$second = new ReadPage(limit: 10, offset: 0);

		$first->cap = 25;

		$this->assertSame(expected: 25, actual: $first->cap);
		$this->assertSame(expected: ExchangeReadModel::MAX_LIMIT, actual: $second->cap);
	}//end testTheCapOfOnePageDoesNotChangeAnother()

	/**
	 * The limit cannot be changed after the page is made.
	 *
	 * @return void
	 */
	public function testTheLimitCannotBeChanged(): void {
		$page = new ReadPage(limit: 10, offset: 0);

		$this->expectException(exception: Error::class);
		$page->limit = 500;
	}//end testTheLimitCannotBeChanged()
}//end class

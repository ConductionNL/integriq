<?php
/**
 * The accounting-source pull command: its optional page limit and what a page reads.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Event
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Event;

use OCA\Integriq\Event\AccountingSourcePullRequestedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The pull command's optional bounds.
 */
#[CoversClass(\OCA\Integriq\Event\AccountingSourcePullRequestedEvent::class)]
class AccountingSourcePullRequestedEventTest extends TestCase {

	/**
	 * A command without bounds reads everything in the source's own page size.
	 *
	 * @return void
	 */
	public function testWithoutBoundsTheSourcesPageAndEverythingIsRead(): void {
		$event = new AccountingSourcePullRequestedEvent(sourceApp: 'shillinq', connectionKey: 'books');

		$this->assertSame(expected: 0, actual: $event->getPageLimit());
		$this->assertTrue(condition: $event->readsMasterData());
	}//end testWithoutBoundsTheSourcesPageAndEverythingIsRead()

	/**
	 * A later bounded page carries its limit and reads the mutations only; a negative limit reads as none.
	 *
	 * @return void
	 */
	public function testALaterBoundedPageReadsOnlyMutations(): void {
		$event = new AccountingSourcePullRequestedEvent(
			sourceApp: 'shillinq',
			connectionKey: 'books',
			cursor: 500,
			pageLimit: 25,
			reads: AccountingSourcePullRequestedEvent::READS_MUTATIONS
		);
		$negative = new AccountingSourcePullRequestedEvent(sourceApp: 'shillinq', connectionKey: 'books', pageLimit: -3);

		$this->assertSame(expected: 25, actual: $event->getPageLimit());
		$this->assertFalse(condition: $event->readsMasterData());
		$this->assertSame(expected: 0, actual: $negative->getPageLimit());
	}//end testALaterBoundedPageReadsOnlyMutations()

	/**
	 * The page carries everything the pull service reads, bounds included.
	 *
	 * @return void
	 */
	public function testThePageCarriesTheWholeAsk(): void {
		$event = new AccountingSourcePullRequestedEvent(
			sourceApp: 'shillinq',
			connectionKey: 'books',
			cursor: 500,
			periodFrom: '2026-11-01',
			periodTo: '2026-11-30',
			pageLimit: 25,
			reads: AccountingSourcePullRequestedEvent::READS_MUTATIONS
		);

		$expected = ['connection' => 'books', 'cursor' => 500, 'periodFrom' => '2026-11-01', 'periodTo' => '2026-11-30'];

		$this->assertSame(expected: $expected + ['pageLimit' => 25, 'masterData' => false, 'known' => []], actual: $event->page());
	}//end testThePageCarriesTheWholeAsk()

	/**
	 * The records the caller holds ride along by source reference and hash; malformed entries are left out.
	 *
	 * @return void
	 */
	public function testTheKnownRecordsRideAlong(): void {
		$event = new AccountingSourcePullRequestedEvent(
			sourceApp: 'shillinq',
			connectionKey: 'books',
			known: ['e-boekhouden:adm:relation:201' => 'abc', 'e-boekhouden:adm:relation:202' => '', 7 => 'def', 'x' => ['h']]
		);

		$this->assertSame(expected: ['e-boekhouden:adm:relation:201' => 'abc'], actual: $event->getKnown());
		$this->assertSame(expected: ['e-boekhouden:adm:relation:201' => 'abc'], actual: $event->page()['known']);
	}//end testTheKnownRecordsRideAlong()
}//end class

<?php

/**
 * Unit tests for PagedFetch: the state of one paginated source fetch and its result.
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
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Synchronization;

use OCA\Integriq\Service\Synchronization\PagedFetch;
use PHPUnit\Framework\TestCase;

/**
 * Defaults, the incomplete mark and the result array.
 */
class PagedFetchTest extends TestCase {

	public function testAFreshFetchIsCompleteAndEmpty(): void {
		$fetch = new PagedFetch(source: ['id' => 's'], synchronization: ['id' => 'y']);
		$this->assertSame(['id' => 's'], $fetch->source);
		$this->assertSame(['id' => 'y'], $fetch->synchronization);
		$this->assertSame(1, $fetch->currentPage);
		$this->assertNull($fetch->usesNextEndpoint);
		$this->assertSame(
			['objects' => [], 'complete' => true, 'failureReason' => null, 'failureStatus' => null, 'pagesFetched' => 0, 'pageLog' => [], 'resumeCursor' => null],
			$fetch->result()
		);

	}//end testAFreshFetchIsCompleteAndEmpty()

	public function testMarkIncompleteRecordsReasonAndStatus(): void {
		$fetch = new PagedFetch(source: [], synchronization: []);
		$fetch->objects = [['a' => 1], ['a' => 2]];
		$fetch->pageCount = 2;
		$fetch->markIncomplete(reason: 'page 3 answered 503', status: 503);
		$this->assertSame(
			['objects' => [['a' => 1], ['a' => 2]], 'complete' => false, 'failureReason' => 'page 3 answered 503', 'failureStatus' => 503, 'pagesFetched' => 2, 'pageLog' => [], 'resumeCursor' => null],
			$fetch->result()
		);

	}//end testMarkIncompleteRecordsReasonAndStatus()

	/**
	 * Each page read is recorded with its number, endpoint and object count; a failed page with its status.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-sync-generics/specs/source-management/spec.md#requirement-synchronizations-page-by-body-token-and-by-link-header-req-src-page
	 */
	public function testRecordPageLogsEachPage(): void {
		$fetch = new PagedFetch(source: [], synchronization: []);
		$fetch->endpoint = '/search';
		$fetch->recordPage(pageData: ['objects' => [1, 2]]);
		$fetch->currentPage = 2;
		$fetch->recordPage(pageData: ['objects' => [], 'failed' => true, 'statusCode' => 503]);
		$this->assertSame(
			[
				['page' => 1, 'endpoint' => '/search', 'objects' => 2],
				['page' => 2, 'endpoint' => '/search', 'objects' => 0, 'failed' => true, 'status' => 503],
			],
			$fetch->result()['pageLog']
		);
	}//end testRecordPageLogsEachPage()

	public function testMarkIncompleteWithoutStatus(): void {
		$fetch = new PagedFetch(source: [], synchronization: []);
		$fetch->markIncomplete(reason: 'timeout');
		$this->assertFalse($fetch->complete);
		$this->assertNull($fetch->result()['failureStatus']);
		$this->assertSame('timeout', $fetch->result()['failureReason']);

	}//end testMarkIncompleteWithoutStatus()
	/**
	 * A cursor read that stopped early answers the cursor it stopped at; a complete one answers none.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/sync-cursor-header-pagination/specs/synchronization-engine/spec.md#requirement-a-synchronization-follows-a-next-page-cursor-from-a-response-header
	 */
	public function testResumeCursorOnlyForAnIncompleteRead(): void {
		$fetch = new PagedFetch(source: [], synchronization: []);
		$fetch->cursor = 'c-7';
		$this->assertNull($fetch->result()['resumeCursor'], 'a complete read starts over next run');

		$fetch->markIncomplete(reason: 'max_pages_reached');
		$this->assertSame('c-7', $fetch->result()['resumeCursor']);
	}//end testResumeCursorOnlyForAnIncompleteRead()

}//end class

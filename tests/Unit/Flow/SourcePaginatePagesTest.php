<?php

/**
 * Tests for SourcePaginatePages.
 *
 * @category Tests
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

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\SourcePaginatePages;
use PHPUnit\Framework\TestCase;

/**
 * The pages a source-paginate step emits, its report buckets, and where a page lands on its item.
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
 */
final class SourcePaginatePagesTest extends TestCase {

	/**
	 * Each source page is cut into chunks of the page size, each chunk naming its source page.
	 *
	 * @return void
	 */
	public function testSourcePagesAreCutIntoChunksOfThePageSize(): void {
		$pages = [
			['objects' => ['a', 'b', 'c'], 'page' => 1],
			['objects' => ['d'], 'page' => 2],
		];

		$this->assertSame(
			expected: [
				['results' => ['a', 'b'], 'sourcePage' => 1],
				['results' => ['c'], 'sourcePage' => 1],
				['results' => ['d'], 'sourcePage' => 2],
			],
			actual: SourcePaginatePages::chunks(pages: $pages, pageSize: 2)
		);
	}//end testSourcePagesAreCutIntoChunksOfThePageSize()

	/**
	 * A page size below one still chunks one object at a time.
	 *
	 * @return void
	 */
	public function testAPageSizeBelowOneChunksOneAtATime(): void {
		$chunks = SourcePaginatePages::chunks(pages: [['objects' => ['a', 'b'], 'page' => 4]], pageSize: 0);

		$this->assertSame(expected: [['results' => ['a'], 'sourcePage' => 4], ['results' => ['b'], 'sourcePage' => 4]], actual: $chunks);
	}//end testAPageSizeBelowOneChunksOneAtATime()

	/**
	 * A read that returned nothing still yields one empty chunk, on the last page read or page 1.
	 *
	 * @return void
	 */
	public function testAnEmptyReadYieldsOneEmptyChunk(): void {
		$this->assertSame(expected: [['results' => [], 'sourcePage' => 1]], actual: SourcePaginatePages::chunks(pages: [], pageSize: 10));
		$this->assertSame(
			expected: [['results' => [], 'sourcePage' => 3]],
			actual: SourcePaginatePages::chunks(pages: [['objects' => [], 'page' => 3]], pageSize: 10)
		);
	}//end testAnEmptyReadYieldsOneEmptyChunk()

	/**
	 * The report keeps each total in its own bucket.
	 *
	 * @return void
	 */
	public function testTheReportKeepsEachTotalInItsOwnBucket(): void {
		$this->assertSame(
			expected: [
				'objects'     => ['count' => 25],
				'pages'       => ['count' => 3],
				'sourcePages' => ['count' => 2],
				'errors'      => ['count' => 1],
			],
			actual: SourcePaginatePages::reportBuckets(objects: 25, pages: 3, sourcePages: 2, errors: 1)
		);
	}//end testTheReportKeepsEachTotalInItsOwnBucket()

	/**
	 * Without an output key the page replaces the record; with one it lands at that path beside the record.
	 *
	 * @return void
	 */
	public function testAPageReplacesTheRecordOrLandsAtItsOutputKey(): void {
		$json    = ['trigger' => 'cron'];
		$payload = ['page' => 1, 'results' => ['a']];

		$this->assertSame(expected: $payload, actual: SourcePaginatePages::place(json: $json, payload: $payload, outputKey: ''));
		$this->assertSame(
			expected: ['trigger' => 'cron', 'read' => ['page' => $payload]],
			actual: SourcePaginatePages::place(json: $json, payload: $payload, outputKey: 'read.page')
		);
	}//end testAPageReplacesTheRecordOrLandsAtItsOutputKey()
}//end class

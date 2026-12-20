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
			['objects' => [], 'complete' => true, 'failureReason' => null, 'failureStatus' => null, 'pagesFetched' => 0],
			$fetch->result()
		);

	}//end testAFreshFetchIsCompleteAndEmpty()

	public function testMarkIncompleteRecordsReasonAndStatus(): void {
		$fetch = new PagedFetch(source: [], synchronization: []);
		$fetch->objects = [['a' => 1], ['a' => 2]];
		$fetch->pageCount = 2;
		$fetch->markIncomplete(reason: 'page 3 answered 503', status: 503);
		$this->assertSame(
			['objects' => [['a' => 1], ['a' => 2]], 'complete' => false, 'failureReason' => 'page 3 answered 503', 'failureStatus' => 503, 'pagesFetched' => 2],
			$fetch->result()
		);

	}//end testMarkIncompleteRecordsReasonAndStatus()

	public function testMarkIncompleteWithoutStatus(): void {
		$fetch = new PagedFetch(source: [], synchronization: []);
		$fetch->markIncomplete(reason: 'timeout');
		$this->assertFalse($fetch->complete);
		$this->assertNull($fetch->result()['failureStatus']);
		$this->assertSame('timeout', $fetch->result()['failureReason']);

	}//end testMarkIncompleteWithoutStatus()
}//end class

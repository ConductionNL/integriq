<?php

/**
 * Unit tests for the cursor a synchronization reads one source page from.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Synchronization
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-a-synchronization-reads-one-page-from-a-cursor-req-spp-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Synchronization;

use OCA\Integriq\Service\Synchronization\SourcePageCursor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reading, normalising and writing back a stored page cursor.
 *
 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-a-synchronization-reads-one-page-from-a-cursor-req-spp-001
 */
#[CoversClass(SourcePageCursor::class)]
final class SourcePageCursorTest extends TestCase {

	/**
	 * No stored cursor, or an empty one, means the read starts fresh.
	 *
	 * @return void
	 */
	public function testNoStoredCursorStartsFresh(): void {
		self::assertNull(actual: SourcePageCursor::fromArray(cursor: null));
		self::assertNull(actual: SourcePageCursor::fromArray(cursor: []));

	}//end testNoStoredCursorStartsFresh()

	/**
	 * A complete stored cursor reads back field by field and writes back the same array.
	 *
	 * @return void
	 */
	public function testCompleteCursorRoundTrips(): void {
		$stored = [
			'page'             => 4,
			'endpoint'         => 'https://api.example.test/items?page=4',
			'usesNextEndpoint' => true,
			'token'            => 'abc',
			'lastPage'         => 9,
			'watermark'        => ['updated' => '2026-12-01'],
			'resumeFrom'       => '2026-11-30T00:00:00Z',
		];

		$cursor = SourcePageCursor::fromArray(cursor: $stored);

		self::assertNotNull(actual: $cursor);
		self::assertSame(expected: 4, actual: $cursor->page);
		self::assertSame(expected: 'https://api.example.test/items?page=4', actual: $cursor->endpoint);
		self::assertTrue(condition: $cursor->usesNextEndpoint);
		self::assertSame(expected: 'abc', actual: $cursor->token);
		self::assertSame(expected: 9, actual: $cursor->lastPage);
		self::assertSame(expected: ['updated' => '2026-12-01'], actual: $cursor->watermark);
		self::assertSame(expected: '2026-11-30T00:00:00Z', actual: $cursor->resumeFrom());
		self::assertSame(expected: $stored, actual: $cursor->toArray());

	}//end testCompleteCursorRoundTrips()

	/**
	 * Page numbers below one, or missing, read as page one.
	 *
	 * @param array<string, mixed> $stored The stored cursor.
	 *
	 * @return void
	 */
	#[DataProvider('pageOneCursors')]
	public function testPageBelowOneReadsAsPageOne(array $stored): void {
		self::assertSame(expected: 1, actual: SourcePageCursor::fromArray(cursor: $stored)?->page);

	}//end testPageBelowOneReadsAsPageOne()

	/**
	 * Stored cursors whose page must read as one.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function pageOneCursors(): array {
		return [
			'zero'     => [['page' => 0]],
			'negative' => [['page' => -3]],
			'missing'  => [['token' => 'abc']],
		];

	}//end pageOneCursors()

	/**
	 * Malformed values are dropped rather than carried into the next read.
	 *
	 * @return void
	 */
	public function testMalformedValuesAreDropped(): void {
		$cursor = SourcePageCursor::fromArray(
			cursor: [
				'page'             => '3',
				'endpoint'         => '',
				'usesNextEndpoint' => 'yes',
				'token'            => ['not', 'scalar'],
				'lastPage'         => 0,
				'resumeFrom'       => '',
			]
		);

		self::assertNotNull(actual: $cursor);
		self::assertSame(expected: 3, actual: $cursor->page);
		self::assertNull(actual: $cursor->endpoint);
		self::assertNull(actual: $cursor->usesNextEndpoint);
		self::assertNull(actual: $cursor->token);
		self::assertNull(actual: $cursor->lastPage);
		self::assertNull(actual: $cursor->resumeFrom());
		self::assertSame(expected: ['page' => 3], actual: $cursor->toArray());

	}//end testMalformedValuesAreDropped()

	/**
	 * Numeric text is accepted for the last page and a scalar token is read as text.
	 *
	 * @return void
	 */
	public function testNumericTextAndScalarTokenAreRead(): void {
		$cursor = SourcePageCursor::fromArray(cursor: ['lastPage' => '12', 'token' => 42, 'usesNextEndpoint' => false]);

		self::assertNotNull(actual: $cursor);
		self::assertSame(expected: 12, actual: $cursor->lastPage);
		self::assertSame(expected: '42', actual: $cursor->token);
		self::assertFalse(condition: $cursor->usesNextEndpoint);
		self::assertSame(
			expected: ['page' => 1, 'usesNextEndpoint' => false, 'token' => '42', 'lastPage' => 12],
			actual: $cursor->toArray()
		);

	}//end testNumericTextAndScalarTokenAreRead()

	/**
	 * Setting a resume date returns a copy and leaves the original untouched.
	 *
	 * @return void
	 */
	public function testWithResumeFromReturnsACopy(): void {
		$original = new SourcePageCursor(page: 2, token: 't', watermark: 5);
		$resumed  = $original->withResumeFrom(resumeFrom: '2026-12-30');

		self::assertNotSame(expected: $original, actual: $resumed);
		self::assertNull(actual: $original->resumeFrom());
		self::assertSame(expected: '2026-12-30', actual: $resumed->resumeFrom());
		self::assertSame(
			expected: ['page' => 2, 'token' => 't', 'watermark' => 5, 'resumeFrom' => '2026-12-30'],
			actual: $resumed->toArray()
		);
		self::assertSame(expected: ['page' => 2, 'token' => 't', 'watermark' => 5], actual: $original->toArray());

	}//end testWithResumeFromReturnsACopy()
}//end class

<?php

/**
 * Tests for RegexHits, the shared regex helpers of the outbound content guard.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\OutboundContentGuard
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

namespace OCA\Integriq\Tests\Unit\Service\OutboundContentGuard;

use OCA\Integriq\Service\OutboundContentGuard\ContentHit;
use OCA\Integriq\Service\OutboundContentGuard\RegexHits;
use PHPUnit\Framework\TestCase;

/**
 * Offsets, capture groups, the accept callback, the token around a hit and the needle check.
 *
 * @spec openspec/changes/case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
 */
final class RegexHitsTest extends TestCase {
	/**
	 * Every match becomes a hit with its type and byte offsets.
	 *
	 * @return void
	 */
	public function testMatchesReportsEveryMatchWithItsOffsets(): void {
		$hits = (new RegexHits())->matches(pattern: '/\d{3}/', text: 'a 123 b 456', type: 'number');

		self::assertCount(2, $hits);
		self::assertContainsOnlyInstancesOf(ContentHit::class, $hits);
		self::assertSame(['number', 2, 5], [$hits[0]->type, $hits[0]->start, $hits[0]->end]);
		self::assertSame([8, 11], [$hits[1]->start, $hits[1]->end]);
	}//end testMatchesReportsEveryMatchWithItsOffsets()

	/**
	 * A group narrows the hit to that group; a group that did not take part is skipped.
	 *
	 * @return void
	 */
	public function testMatchesUsesTheGroupAndSkipsAnAbsentOne(): void {
		$regex = new RegexHits();

		$hits = $regex->matches(pattern: '/key=(\w+)/', text: 'x key=abc', type: 'k', group: 1);
		self::assertSame([6, 9], [$hits[0]->start, $hits[0]->end]);

		self::assertSame([], $regex->matches(pattern: '/a(b)?/', text: 'a', type: 'k', group: 1));
		self::assertSame([], $regex->matches(pattern: '/a/', text: 'a', type: 'k', group: 3));
	}//end testMatchesUsesTheGroupAndSkipsAnAbsentOne()

	/**
	 * The accept callback sees value, offset and text, and only true keeps the hit.
	 *
	 * @return void
	 */
	public function testMatchesKeepsOnlyWhatTheCallbackAccepts(): void {
		$seen   = [];
		$accept = static function (string $value, int $offset, string $text) use (&$seen) {
			$seen[] = [$value, $offset, $text];
			return $value === '22' ? true : 1;
		};

		$hits = (new RegexHits())->matches(pattern: '/\d\d/', text: '11 22', type: 't', accept: $accept);

		self::assertCount(1, $hits);
		self::assertSame(3, $hits[0]->start);
		self::assertSame([['11', 0, '11 22'], ['22', 3, '11 22']], $seen);
	}//end testMatchesKeepsOnlyWhatTheCallbackAccepts()

	/**
	 * The token around a hit runs from the last space or line break before it to the next one after it.
	 *
	 * @return void
	 */
	public function testTokenAroundWidensToTheWholeWord(): void {
		$regex = new RegexHits();

		self::assertSame('prefix-123-suffix', $regex->tokenAround(text: 'a prefix-123-suffix b', start: 9, end: 12));
		self::assertSame('line2word', $regex->tokenAround(text: "one\nline2word\nthree", start: 9, end: 13));
		self::assertSame('start', $regex->tokenAround(text: 'start of text', start: 0, end: 3));
		self::assertSame('end', $regex->tokenAround(text: 'at the end', start: 7, end: 8));
	}//end testTokenAroundWidensToTheWholeWord()

	/**
	 * Whether any needle occurs in the haystack.
	 *
	 * @return void
	 */
	public function testContainsAny(): void {
		$regex = new RegexHits();

		self::assertTrue($regex->containsAny(haystack: 'iban NL00', needles: ['bsn', 'iban']));
		self::assertFalse($regex->containsAny(haystack: 'nothing here', needles: ['bsn', 'iban']));
		self::assertFalse($regex->containsAny(haystack: 'anything', needles: []));
	}//end testContainsAny()
}//end class

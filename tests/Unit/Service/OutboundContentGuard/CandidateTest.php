<?php

/**
 * Tests for Candidate, one regex match and the text around it.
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

use OCA\Integriq\Service\OutboundContentGuard\Candidate;
use PHPUnit\Framework\TestCase;

/**
 * The end offset, the lower-cased text before, the text after and the whole token.
 *
 * @spec openspec/changes/case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
 */
final class CandidateTest extends TestCase {
	/**
	 * The end is the offset plus the byte length of the value.
	 *
	 * @return void
	 */
	public function testEndAddsTheValueLength(): void {
		self::assertSame(12, (new Candidate(value: '123', at: 9, text: 'a prefix-123-suffix b'))->end());
	}//end testEndAddsTheValueLength()

	/**
	 * Before is lower-cased and stops at the start of the text; after stops at its end.
	 *
	 * @return void
	 */
	public function testBeforeAndAfter(): void {
		$candidate = new Candidate(value: '123', at: 6, text: 'My BSN123 Here');

		self::assertSame('my bsn', $candidate->before(length: 10));
		self::assertSame('bsn', $candidate->before(length: 3));
		self::assertSame(' He', $candidate->after(length: 3));
		self::assertSame(' Here', $candidate->after(length: 50));
		self::assertSame('', (new Candidate(value: 'x', at: 0, text: 'x'))->before(length: 4));
	}//end testBeforeAndAfter()

	/**
	 * The token runs from the last space or line break before the match to the next one after it.
	 *
	 * @return void
	 */
	public function testTokenWidensToTheWholeWord(): void {
		self::assertSame('prefix-123-suffix', (new Candidate(value: '123', at: 9, text: 'a prefix-123-suffix b'))->token());
		self::assertSame('line2word', (new Candidate(value: 'word', at: 9, text: "one\nline2word\nthree"))->token());
		self::assertSame('start', (new Candidate(value: 'sta', at: 0, text: 'start of text'))->token());
		self::assertSame('end', (new Candidate(value: 'e', at: 7, text: 'at the end'))->token());
	}//end testTokenWidensToTheWholeWord()
}//end class

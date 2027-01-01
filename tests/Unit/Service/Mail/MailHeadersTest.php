<?php

/**
 * Unit tests for MailHeaders.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Mail
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Mail;

use OCA\Integriq\Service\Mail\MailHeaders;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests that a raw header block becomes a map of lower-case names to values.
 */
#[CoversClass(MailHeaders::class)]
class MailHeadersTest extends TestCase {

	/**
	 * Names are lower-cased and values are trimmed.
	 *
	 * @return void
	 */
	public function testParseLowerCasesNamesAndTrimsValues(): void {
		$headers = (new MailHeaders())->parse(headerBlock: "Subject:   Hello world  \nFrom: Ann <ann@example.org>\nX-Mailer:none");

		$this->assertSame(
			expected: ['subject' => 'Hello world', 'from' => 'Ann <ann@example.org>', 'x-mailer' => 'none'],
			actual: $headers
		);

	}//end testParseLowerCasesNamesAndTrimsValues()

	/**
	 * A line that starts with a space or a tab continues the header above it.
	 *
	 * @return void
	 */
	public function testParseJoinsFoldedLinesOntoTheHeaderAbove(): void {
		$headers = (new MailHeaders())->parse(headerBlock: "Subject: first\n second\n\tthird\nTo: bob@example.org");

		$this->assertSame(expected: 'first second third', actual: $headers['subject']);
		$this->assertSame(expected: 'bob@example.org', actual: $headers['to']);

	}//end testParseJoinsFoldedLinesOntoTheHeaderAbove()

	/**
	 * When a header name repeats, the first value is kept.
	 *
	 * @return void
	 */
	public function testParseKeepsTheFirstOfARepeatedHeader(): void {
		$headers = (new MailHeaders())->parse(headerBlock: "Received: from a\nReceived: from b");

		$this->assertSame(expected: ['received' => 'from a'], actual: $headers);

	}//end testParseKeepsTheFirstOfARepeatedHeader()

	/**
	 * Empty lines and lines without a colon add no header.
	 *
	 * @return void
	 */
	public function testParseSkipsEmptyLinesAndLinesWithoutAColon(): void {
		$headers = (new MailHeaders())->parse(headerBlock: "\nnot a header\nSubject: kept\n\n");

		$this->assertSame(expected: ['subject' => 'kept'], actual: $headers);
		$this->assertSame(expected: [], actual: (new MailHeaders())->parse(headerBlock: ''));

	}//end testParseSkipsEmptyLinesAndLinesWithoutAColon()

	/**
	 * A line that starts with a space but has no header above it is read as a header of its own.
	 *
	 * @return void
	 */
	public function testParseReadsAnIndentedFirstLineAsAHeader(): void {
		$this->assertSame(expected: ['orphan' => 'line'], actual: (new MailHeaders())->parse(headerBlock: ' orphan: line'));

	}//end testParseReadsAnIndentedFirstLineAsAHeader()

	/**
	 * A value that holds a colon keeps everything after the first colon.
	 *
	 * @return void
	 */
	public function testParseSplitsOnTheFirstColonOnly(): void {
		$headers = (new MailHeaders())->parse(headerBlock: 'Date: Tue, 29 Dec 2026 10:15:00 +0100');

		$this->assertSame(expected: 'Tue, 29 Dec 2026 10:15:00 +0100', actual: $headers['date']);

	}//end testParseSplitsOnTheFirstColonOnly()

	/**
	 * A valid date header becomes an ISO 8601 timestamp.
	 *
	 * @return void
	 */
	public function testDateFormatsAValidHeaderAsIso8601(): void {
		$this->assertSame(
			expected: '2026-12-29T10:15:00+01:00',
			actual: (new MailHeaders())->date(header: 'Tue, 29 Dec 2026 10:15:00 +0100')
		);

	}//end testDateFormatsAValidHeaderAsIso8601()

	/**
	 * A blank or unreadable date gives null.
	 *
	 * @return void
	 */
	public function testDateGivesNullForABlankOrUnreadableHeader(): void {
		$this->assertNull(actual: (new MailHeaders())->date(header: ''));
		$this->assertNull(actual: (new MailHeaders())->date(header: "   \t"));
		$this->assertNull(actual: (new MailHeaders())->date(header: 'not a date at all'));

	}//end testDateGivesNullForABlankOrUnreadableHeader()
}//end class

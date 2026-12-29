<?php

/**
 * Tail unit tests for EmlParser.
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
 * @spec openspec/specs/mail-intake/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Mail;

use OCA\Integriq\Service\Mail\EmlParser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Header-only messages and encoded words in a non-UTF-8 charset.
 *
 * @spec openspec/specs/mail-intake/spec.md#requirement-eml-and-msg-files-import-into-the-same-message-shape-req-mail-002
 */
#[CoversClass(EmlParser::class)]
class EmlParserTail2Test extends TestCase {

	/**
	 * A message with no blank line is all headers and an empty body.
	 *
	 * @return void
	 */
	public function testMessageWithoutBlankLineHasHeadersOnly(): void {
		$message = (new EmlParser())->parse("From: a@example.org\r\nSubject: Alleen kop");

		$this->assertSame('a@example.org', $message->getFrom());
		$this->assertSame('Alleen kop', $message->getSubject());
		$this->assertSame('', $message->getBodyText());
		$this->assertSame([], $message->getAttachments());

	}//end testMessageWithoutBlankLineHasHeadersOnly()

	/**
	 * A Latin-1 encoded word is converted to UTF-8.
	 *
	 * @return void
	 */
	public function testLatin1EncodedWordIsConvertedToUtf8(): void {
		$message = (new EmlParser())->parse(
			"From: a@example.org\nSubject: =?ISO-8859-1?Q?caf=E9_bezoek?=\n\nbody"
		);

		$this->assertSame("caf\u{e9} bezoek", $message->getSubject());

	}//end testLatin1EncodedWordIsConvertedToUtf8()

	/**
	 * An encoded word in a charset PHP does not know keeps its decoded bytes instead of failing the parse.
	 *
	 * @return void
	 */
	public function testUnknownCharsetKeepsTheDecodedBytes(): void {
		$message = (new EmlParser())->parse(
			"From: a@example.org\nSubject: =?X-NO-SUCH-CHARSET?Q?caf=E9_bezoek?=\n\nbody"
		);

		$this->assertSame("caf\xe9 bezoek", $message->getSubject());

	}//end testUnknownCharsetKeepsTheDecodedBytes()
}//end class

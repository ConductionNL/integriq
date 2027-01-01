<?php

/**
 * Unit tests for MimePart.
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
 *
 * @spec openspec/specs/mail-intake/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Mail;

use Error;
use OCA\Integriq\Service\Mail\MimePart;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests that a MIME part keeps the headers and body it was built from, unchanged and read-only.
 *
 * @spec openspec/specs/mail-intake/spec.md
 */
#[CoversClass(MimePart::class)]
class MimePartTest extends TestCase {

	/**
	 * The headers and the body are kept exactly as given.
	 *
	 * @return void
	 */
	public function testKeepsTheHeadersAndBodyAsGiven(): void {
		$headers = ['content-type' => 'text/plain; charset=utf-8', 'content-transfer-encoding' => 'quoted-printable'];
		$part    = new MimePart(headers: $headers, body: "Hallo=20wereld\r\n");

		$this->assertSame(expected: $headers, actual: $part->headers);
		$this->assertSame(expected: "Hallo=20wereld\r\n", actual: $part->body);
	}//end testKeepsTheHeadersAndBodyAsGiven()

	/**
	 * The part does not normalise: header names keep their case and the body is not decoded or trimmed.
	 *
	 * @return void
	 */
	public function testDoesNotNormaliseWhatItIsGiven(): void {
		$part = new MimePart(headers: ['Content-Type' => ' text/html '], body: '  <p>raw</p>  ');

		$this->assertSame(expected: ['Content-Type' => ' text/html '], actual: $part->headers);
		$this->assertSame(expected: '  <p>raw</p>  ', actual: $part->body);
	}//end testDoesNotNormaliseWhatItIsGiven()

	/**
	 * An empty part is allowed: no headers and no body.
	 *
	 * @return void
	 */
	public function testAnEmptyPartHasNoHeadersAndNoBody(): void {
		$part = new MimePart(headers: [], body: '');

		$this->assertSame(expected: [], actual: $part->headers);
		$this->assertSame(expected: '', actual: $part->body);
	}//end testAnEmptyPartHasNoHeadersAndNoBody()

	/**
	 * A part cannot be changed after it is built, so a walker cannot alter the part another step reads.
	 *
	 * @return void
	 */
	public function testThePartIsReadOnly(): void {
		$part = new MimePart(headers: ['subject' => 'A'], body: 'B');

		$this->expectException(exception: Error::class);
		$part->body = 'changed';
	}//end testThePartIsReadOnly()
}//end class

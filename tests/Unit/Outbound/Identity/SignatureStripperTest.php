<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Outbound\Identity;

use OCA\Integriq\Outbound\Identity\SignatureStripper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * SignatureStripper cuts a signature or disclaimer off a message and keeps the original.
 */
#[CoversClass(\OCA\Integriq\Outbound\Identity\SignatureStripper::class)]
final class SignatureStripperTest extends TestCase {

	/**
	 * A message with neither signature nor disclaimer is returned as it came.
	 *
	 * @return void
	 */
	public function testAPlainMessageIsLeftAlone(): void {
		$result = (new SignatureStripper())->strip("Hello\nSee you tomorrow");

		$this->assertSame(['text' => "Hello\nSee you tomorrow", 'stripped' => false, 'original' => "Hello\nSee you tomorrow"], $result);
	}//end testAPlainMessageIsLeftAlone()

	/**
	 * Everything from the signature delimiter on is cut, with or without the trailing space.
	 *
	 * @return void
	 */
	public function testTheSignatureDelimiterCutsTheRest(): void {
		$stripper = new SignatureStripper();

		$bare = $stripper->strip("Hello\n\n--\nAda\nCEO");
		$this->assertSame('Hello', $bare['text']);
		$this->assertTrue($bare['stripped']);
		$this->assertSame("Hello\n\n--\nAda\nCEO", $bare['original']);

		$spaced = $stripper->strip("Hello\n-- \nAda");
		$this->assertSame('Hello', $spaced['text']);
		$this->assertTrue($spaced['stripped']);
	}//end testTheSignatureDelimiterCutsTheRest()

	/**
	 * A line that only starts with dashes is not a signature delimiter.
	 *
	 * @return void
	 */
	public function testALineOfMoreDashesIsNotADelimiter(): void {
		$result = (new SignatureStripper())->strip("Hello\n---\nWorld");

		$this->assertFalse($result['stripped']);
		$this->assertSame("Hello\n---\nWorld", $result['text']);
	}//end testALineOfMoreDashesIsNotADelimiter()

	/**
	 * A disclaimer line, in Dutch or English and in any case, cuts the message there.
	 *
	 * @return void
	 */
	public function testADisclaimerCutsTheMessage(): void {
		$stripper = new SignatureStripper();

		$dutch = $stripper->strip("Dank u wel\n\nDit bericht is uitsluitend bestemd voor de geadresseerde.");
		$this->assertSame('Dank u wel', $dutch['text']);
		$this->assertTrue($dutch['stripped']);

		$english = $stripper->strip("Thanks\n  THIS MESSAGE IS INTENDED for you only");
		$this->assertSame('Thanks', $english['text']);
		$this->assertTrue($english['stripped']);
	}//end testADisclaimerCutsTheMessage()

	/**
	 * When both are present the earlier cut wins, whichever kind it is.
	 *
	 * @return void
	 */
	public function testTheEarlierCutWins(): void {
		$stripper = new SignatureStripper();

		$disclaimerFirst = $stripper->strip("Body\nDisclaimer: private\n--\nAda");
		$this->assertSame('Body', $disclaimerFirst['text']);

		$signatureFirst = $stripper->strip("Body\n--\nAda\nDisclaimer: private");
		$this->assertSame('Body', $signatureFirst['text']);
	}//end testTheEarlierCutWins()

	/**
	 * Windows and old Mac line endings are read as lines, and the original is kept untouched.
	 *
	 * @return void
	 */
	public function testOtherLineEndingsAreRead(): void {
		$message = "Hello\r\n--\r\nAda";
		$result  = (new SignatureStripper())->strip($message);

		$this->assertSame('Hello', $result['text']);
		$this->assertSame($message, $result['original']);
	}//end testOtherLineEndingsAreRead()

	/**
	 * A marker in the middle of a sentence does not cut it.
	 *
	 * @return void
	 */
	public function testAMarkerInsideALineDoesNotCut(): void {
		$result = (new SignatureStripper())->strip('Please read the disclaimer on our site.');

		$this->assertFalse($result['stripped']);
	}//end testAMarkerInsideALineDoesNotCut()
}//end class

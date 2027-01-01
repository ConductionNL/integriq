<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\LanguagePair;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * LanguagePair holds a translation's source and target language as lower-case codes.
 */
#[CoversClass(LanguagePair::class)]
final class LanguagePairTest extends TestCase {

	/**
	 * The codes are kept as given when they are already lower case and bare.
	 *
	 * @return void
	 */
	public function testBareLowerCaseCodesAreKeptAsGiven(): void {
		$pair = new LanguagePair(sourceLocale: 'nl', targetLocale: 'en');

		$this->assertSame('nl', $pair->from);
		$this->assertSame('en', $pair->to);
	}//end testBareLowerCaseCodesAreKeptAsGiven()

	/**
	 * Codes are trimmed and lower-cased, each on its own side.
	 *
	 * @return void
	 */
	public function testCodesAreTrimmedAndLowerCased(): void {
		$pair = new LanguagePair(sourceLocale: "  NL\t", targetLocale: "De \n");

		$this->assertSame('nl', $pair->from);
		$this->assertSame('de', $pair->to);
	}//end testCodesAreTrimmedAndLowerCased()

	/**
	 * An empty or blank code stays empty: the pair does not invent a language.
	 *
	 * @return void
	 */
	public function testABlankCodeStaysEmpty(): void {
		$pair = new LanguagePair(sourceLocale: '   ', targetLocale: '');

		$this->assertSame('', $pair->from);
		$this->assertSame('', $pair->to);
	}//end testABlankCodeStaysEmpty()

	/**
	 * Both languages are read-only once the pair is made.
	 *
	 * @return void
	 */
	public function testBothLanguagesAreReadOnly(): void {
		$this->assertTrue((new ReflectionProperty(LanguagePair::class, 'from'))->isReadOnly());
		$this->assertTrue((new ReflectionProperty(LanguagePair::class, 'to'))->isReadOnly());
	}//end testBothLanguagesAreReadOnly()
}//end class

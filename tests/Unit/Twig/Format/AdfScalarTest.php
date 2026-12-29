<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Twig\Format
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

namespace OCA\Integriq\Tests\Unit\Twig\Format;

use OCA\Integriq\Twig\Format\AdfScalar;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A scalar node of an Atlassian document is its text; anything else is empty.
 */
#[CoversClass(AdfScalar::class)]
class AdfScalarTest extends TestCase {

	/**
	 * Strings, numbers and booleans become their text.
	 *
	 * @return void
	 */
	public function testAScalarBecomesItsText(): void {
		$scalar = new AdfScalar();

		$this->assertSame('hello', $scalar->text(node: 'hello'));
		$this->assertSame('42', $scalar->text(node: 42));
		$this->assertSame('1.5', $scalar->text(node: 1.5));
		$this->assertSame('1', $scalar->text(node: true));
		$this->assertSame('', $scalar->text(node: false));
	}//end testAScalarBecomesItsText()

	/**
	 * An array, an object or a null gives an empty string.
	 *
	 * @return void
	 */
	public function testANonScalarGivesAnEmptyString(): void {
		$scalar = new AdfScalar();

		$this->assertSame('', $scalar->text(node: ['type' => 'text']));
		$this->assertSame('', $scalar->text(node: new \stdClass()));
		$this->assertSame('', $scalar->text(node: null));
	}//end testANonScalarGivesAnEmptyString()
}//end class

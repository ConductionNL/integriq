<?php

/**
 * Unit tests for IbanCheck.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Payment
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Payment;

use OCA\Integriq\Service\Payment\IbanCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An IBAN passes when its shape and its ISO 13616 mod-97 check are right.
 *
 * @spec openspec/specs/live-payment-providers/spec.md#requirement-a-sibling-app-submits-a-payment-batch-through-a-typed-command-req-lpp-011
 */
final class IbanCheckTest extends TestCase {

	/**
	 * Valid IBANs pass, with spaces, lower case and surrounding whitespace.
	 *
	 * @param string $iban The IBAN under test.
	 *
	 * @return void
	 */
	#[DataProvider('validIbans')]
	public function testValidIbanPasses(string $iban): void {
		$this->assertTrue(condition: (new IbanCheck())->passes(iban: $iban));
	}//end testValidIbanPasses()

	/**
	 * Malformed IBANs and IBANs with a wrong check digit fail.
	 *
	 * @param string $iban The IBAN under test.
	 *
	 * @return void
	 */
	#[DataProvider('invalidIbans')]
	public function testInvalidIbanFails(string $iban): void {
		$this->assertFalse(condition: (new IbanCheck())->passes(iban: $iban));
	}//end testInvalidIbanFails()

	/**
	 * Valid IBAN spellings.
	 *
	 * @return array<string, array{string}>
	 */
	public static function validIbans(): array {
		return [
			'dutch compact'     => ['NL91ABNA0417164300'],
			'dutch with spaces' => ['NL91 ABNA 0417 1643 00'],
			'lower case'        => ['nl91abna0417164300'],
			'padded'            => ['  NL91ABNA0417164300  '],
			'german'            => ['DE89370400440532013000'],
			'british'           => ['GB82WEST12345698765432'],
		];
	}//end validIbans()

	/**
	 * Invalid IBANs.
	 *
	 * @return array<string, array{string}>
	 */
	public static function invalidIbans(): array {
		return [
			'wrong check digit' => ['NL92ABNA0417164300'],
			'one digit changed' => ['NL91ABNA0417164301'],
			'empty'             => [''],
			'too short'         => ['NL91'],
			'no country'        => ['9191ABNA0417164300'],
			'symbols'           => ['NL91-ABNA-0417-1643-00'],
		];
	}//end invalidIbans()
}//end class

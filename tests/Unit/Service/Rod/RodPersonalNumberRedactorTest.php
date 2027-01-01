<?php

/**
 * Unit tests for RodPersonalNumberRedactor.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Rod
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

namespace OCA\Integriq\Tests\Unit\Service\Rod;

use OCA\Integriq\Service\Rod\RodPersonalNumberRedactor;
use PHPUnit\Framework\TestCase;

/**
 * A persoonsgebonden nummer never survives in free text.
 *
 * @spec openspec/specs/rod-adapter/spec.md#requirement-req-009-the-persoonsgebonden-nummer-never-reaches-a-log-or-a-stored-error
 */
final class RodPersonalNumberRedactorTest extends TestCase {

	/**
	 * The known number is masked wherever it appears, whatever its length.
	 *
	 * @return void
	 */
	public function testKnownNumberIsMaskedEverywhere(): void {
		$text = (new RodPersonalNumberRedactor())->redact(text: 'id AB-12 failed, then AB-12 again', number: 'AB-12');

		$this->assertSame(expected: 'id [persoonsgebonden nummer] failed, then [persoonsgebonden nummer] again', actual: $text);
	}//end testKnownNumberIsMaskedEverywhere()

	/**
	 * A standalone run of nine digits is masked even when the caller did not know it.
	 *
	 * @return void
	 */
	public function testUnknownNineDigitNumberIsSweptOut(): void {
		$text = (new RodPersonalNumberRedactor())->redact(text: 'DUO fault for 123456789.');

		$this->assertSame(expected: 'DUO fault for [persoonsgebonden nummer].', actual: $text);
	}//end testUnknownNineDigitNumberIsSweptOut()

	/**
	 * Digit runs of another length are left alone.
	 *
	 * @return void
	 */
	public function testOtherDigitRunsAreKept(): void {
		$text = 'codes 12345678 and 1234567890';

		$this->assertSame(expected: $text, actual: (new RodPersonalNumberRedactor())->redact(text: $text));
	}//end testOtherDigitRunsAreKept()

	/**
	 * An empty or absent known number does not mask anything by itself.
	 *
	 * @return void
	 */
	public function testEmptyKnownNumberChangesNothing(): void {
		$redactor = new RodPersonalNumberRedactor();

		$this->assertSame(expected: 'plain text', actual: $redactor->redact(text: 'plain text', number: ''));
		$this->assertSame(expected: 'plain text', actual: $redactor->redact(text: 'plain text', number: null));
	}//end testEmptyKnownNumberChangesNothing()
}//end class

<?php

/**
 * Unit tests for ZgwInitiator (form-submission-registration-targets D4).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Registration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/form-submission-registration-targets/specs/submission-registration/spec.md#requirement-an-app-registers-a-submission-through-one-typed-command-req-sreg-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Registration;

use OCA\Integriq\Service\Registration\ZgwInitiator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The applicant as a Zaken API initiator role.
 */
#[CoversClass(ZgwInitiator::class)]
class ZgwInitiatorTest extends TestCase {

	/**
	 * A BSN applicant is a natuurlijk persoon.
	 *
	 * @return void
	 */
	public function testABsnApplicantIsANatuurlijkPersoon(): void {
		self::assertSame(
			expected: [
				'betrokkeneType' => 'natuurlijk_persoon',
				'omschrijvingGeneriek' => 'initiator',
				'roltoelichting' => 'Indiener',
				'betrokkeneIdentificatie' => ['inpBsn' => '999990627'],
			],
			actual: ZgwInitiator::role(applicant: ['kind' => 'bsn', 'value' => ' 999990627 '])
		);
	}//end testABsnApplicantIsANatuurlijkPersoon()

	/**
	 * A KvK applicant is a niet-natuurlijk persoon with the KvK number.
	 *
	 * @return void
	 */
	public function testAKvkApplicantIsANietNatuurlijkPersoon(): void {
		$role = ZgwInitiator::role(applicant: ['kind' => 'kvk', 'value' => '69599084']);

		self::assertSame(expected: 'niet_natuurlijk_persoon', actual: $role['betrokkeneType']);
		self::assertSame(expected: ['kvkNummer' => '69599084'], actual: $role['betrokkeneIdentificatie']);
	}//end testAKvkApplicantIsANietNatuurlijkPersoon()

	/**
	 * No applicant, an empty value or an unknown kind gives no role.
	 *
	 * @return void
	 */
	public function testWithoutAUsableApplicantThereIsNoRole(): void {
		self::assertNull(actual: ZgwInitiator::role(applicant: []));
		self::assertNull(actual: ZgwInitiator::role(applicant: ['kind' => 'bsn', 'value' => '  ']));
		self::assertNull(actual: ZgwInitiator::role(applicant: ['kind' => 'email', 'value' => 'a@example.org']));
	}//end testWithoutAUsableApplicantThereIsNoRole()
}//end class

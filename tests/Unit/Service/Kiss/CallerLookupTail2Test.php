<?php

/**
 * CallerLookup tail coverage: unusable numbers and malformed address lists.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Kiss;

use OCA\Integriq\Service\Kiss\CallerLookup;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A number that is not E.164 never matches; non-list address data is skipped.
 */
#[CoversClass(CallerLookup::class)]
final class CallerLookupTail2Test extends TestCase {

	/**
	 * A number that is not E.164 matches nobody, even a party that stores it verbatim.
	 *
	 * @return void
	 */
	public function testUnusableNumberMatchesNobody(): void {
		$party = ['digitaleAdressen' => [['soortDigitaalAdres' => 'telefoonnummer', 'adres' => '0612345678']]];

		$this->assertNull((new CallerLookup())->match('0612345678', [$party]));
	}//end testUnusableNumberMatchesNobody()

	/**
	 * A party whose addresses are not a list, or contain non-map entries, is passed over.
	 *
	 * @return void
	 */
	public function testNonListAddressesAndNonMapEntriesAreSkipped(): void {
		$scalarAddresses = ['naam' => 'A', 'digitaleAdressen' => 'telefoonnummer +31612345678'];
		$match = ['naam' => 'B', 'digitaleAdressen' => ['+31612345678', ['soortDigitaalAdres' => 'Telefoon', 'adres' => '+31 6 1234 5678']]];

		$this->assertSame($match, (new CallerLookup())->match('+31612345678', [$scalarAddresses, $match]));
		$this->assertNull((new CallerLookup())->match('+31612345678', [$scalarAddresses]));
	}//end testNonListAddressesAndNonMapEntriesAreSkipped()
}//end class

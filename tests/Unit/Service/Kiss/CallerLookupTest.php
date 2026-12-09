<?php

/**
 * CallerLookup on malformed party data.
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
 * Parties and addresses that are not maps are passed over, never matched.
 */
#[CoversClass(CallerLookup::class)]
final class CallerLookupTest extends TestCase {

	/**
	 * A malformed party or address is skipped; the one real match still wins.
	 *
	 * @return void
	 */
	public function testMalformedPartiesAndAddressesAreSkipped(): void {
		$party = [
			'naam' => 'Jansen',
			'digitaleAdressen' => [
				'not-an-address',
				['soortDigitaalAdres' => 'Telefoonnummer', 'adres' => '+31 6 1234 5678'],
			],
		];

		$this->assertSame($party, (new CallerLookup())->match('+31612345678', ['not-a-party', $party]));
	}//end testMalformedPartiesAndAddressesAreSkipped()

	/**
	 * Two parties sharing the number are not a match.
	 *
	 * @return void
	 */
	public function testASharedNumberIsNoMatch(): void {
		$party = ['digitaleAdressen' => [['soortDigitaalAdres' => 'telefoon', 'adres' => '+31612345678']]];

		$this->assertNull((new CallerLookup())->match('+31612345678', [$party, $party]));
	}//end testASharedNumberIsNoMatch()
}//end class

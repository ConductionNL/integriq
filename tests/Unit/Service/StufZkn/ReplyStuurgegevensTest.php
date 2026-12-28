<?php

/**
 * Integriq — a Bv03 or Fo03 reply names the organisatie of each role.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\StufZkn
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/specs/stuf-zkn-bridge/spec.md#scenario-a-successfully-processed-zaklk01-replies-with-a-bv03
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\StufZkn;

use OCA\Integriq\Service\StufZkn\ReplyStuurgegevens;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The reply's zender is this bridge and its ontvanger is the original sender.
 */
#[CoversClass(ReplyStuurgegevens::class)]
final class ReplyStuurgegevensTest extends TestCase {

	/**
	 * Each organisatie code lands under its own role, not swapped.
	 *
	 * @return void
	 */
	public function testEachOrganisationLandsUnderItsOwnRole(): void {
		$header = new ReplyStuurgegevens(
			berichtcode: 'Bv03',
			crossRefnummer: 'REF-1',
			zenderOrganisation: 'BRIDGE-ORG',
			ontvangerOrganisation: 'SENDER-ORG'
		);

		$this->assertSame(
			expected: ['zender' => 'BRIDGE-ORG', 'ontvanger' => 'SENDER-ORG'],
			actual: $header->organisations()
		);
	}//end testEachOrganisationLandsUnderItsOwnRole()

	/**
	 * An unknown original sender leaves the ontvanger empty and the zender intact; the other fields are kept.
	 *
	 * @return void
	 */
	public function testAnUnknownSenderLeavesTheOntvangerEmpty(): void {
		$header = new ReplyStuurgegevens(
			berichtcode: 'Fo03',
			crossRefnummer: '',
			zenderOrganisation: 'BRIDGE-ORG',
			ontvangerOrganisation: ''
		);

		$this->assertSame(expected: ['zender' => 'BRIDGE-ORG', 'ontvanger' => ''], actual: $header->organisations());
		$this->assertSame(expected: 'Fo03', actual: $header->berichtcode);
		$this->assertSame(expected: '', actual: $header->crossRefnummer);
	}//end testAnUnknownSenderLeavesTheOntvangerEmpty()
}//end class

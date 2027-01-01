<?php

/**
 * Unit tests for CaseKennisgeving: what one outbound zaak kennisgeving is built from.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\StufZkn
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/stuf-zkn-bridge/spec.md#requirement-outbound-zaklk01-kennisgeving-translation-with-a-literal-leak-guard-req-003
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\StufZkn;

use OCA\Integriq\Service\StufZkn\CaseKennisgeving;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CaseKennisgeving::class)]
class CaseKennisgevingTest extends TestCase {

	/**
	 * The zaak fields and the verwerkingssoort are kept as given.
	 *
	 * @return void
	 */
	public function testItKeepsTheCaseAndTheProcessingKind(): void {
		$case        = ['identificatie' => 'ZAAK-1', 'omschrijving' => 'Bouwvergunning'];
		$kennisgeving = new CaseKennisgeving(case: $case, processingKind: 'W');

		$this->assertSame(expected: $case, actual: $kennisgeving->case);
		$this->assertSame(expected: 'W', actual: $kennisgeving->processingKind);
	}//end testItKeepsTheCaseAndTheProcessingKind()

	/**
	 * The zender and ontvanger codes are empty until the translator sets them.
	 *
	 * @return void
	 */
	public function testTheOrganisationCodesStartEmpty(): void {
		$kennisgeving = new CaseKennisgeving(case: [], processingKind: 'T');

		$this->assertSame(expected: '', actual: $kennisgeving->zender);
		$this->assertSame(expected: '', actual: $kennisgeving->ontvanger);
	}//end testTheOrganisationCodesStartEmpty()

	/**
	 * The translator fills in the zender and ontvanger for one call.
	 *
	 * @return void
	 */
	public function testTheOrganisationCodesCanBeSet(): void {
		$kennisgeving           = new CaseKennisgeving(case: [], processingKind: 'V');
		$kennisgeving->zender    = '0000000000';
		$kennisgeving->ontvanger = '1111111111';

		$this->assertSame(expected: '0000000000', actual: $kennisgeving->zender);
		$this->assertSame(expected: '1111111111', actual: $kennisgeving->ontvanger);
	}//end testTheOrganisationCodesCanBeSet()
}//end class

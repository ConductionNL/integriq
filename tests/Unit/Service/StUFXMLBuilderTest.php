<?php

/**
 * Unit tests for StUFXMLBuilder.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/changes/archive/2026-06-14-stuf-adapter/tasks.md#task-9
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\StUFXMLBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the StUF XML builder service.
 *
 * Verifies that npsLa01, adrLa01, zakLa01, Bv03 and Fo01/Fo03 XML messages
 * are correctly formed with the required StUF namespaces and stuurgegevens.
 */
class StUFXMLBuilderTest extends TestCase {

	/**
	 * The builder under test.
	 *
	 * @var StUFXMLBuilder
	 */
	private StUFXMLBuilder $builder;

	/**
	 * Default stuurgegevens for tests.
	 *
	 * @var array<string,string>
	 */
	private array $stuurgegevens;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->builder = new StUFXMLBuilder();

		$this->stuurgegevens = [
			'zenderOrganisatie' => '001122334',
			'zenderApplicatie' => 'OpenConnector',
			'ontvangerOrganisatie' => '998877665',
			'ontvangerApplicatie' => 'LegacyApp',
		];

	}//end setUp()

	/**
	 * Test that buildNpsLa01 produces valid StUF-BG XML with correct namespaces.
	 *
	 * @return void
	 */
	public function testBuildNpsLa01ContainsCorrectNamespaces(): void {
		$persons = [
			[
				'inp.bsn' => '999993653',
				'geslachtsnaam' => 'Moulin',
				'voornamen' => 'Suzanne',
				'geboortedatum' => '19900515',
			],
		];

		$xml = $this->builder->buildNpsLa01(
			persons: $persons,
			stuurgegevens: $this->stuurgegevens
		);

		$this->assertStringContainsString(
			needle: 'http://www.egem.nl/StUF/StUF0301',
			haystack: $xml,
			message: 'npsLa01 must declare the StUF namespace.'
		);
		$this->assertStringContainsString(
			needle: 'http://www.egem.nl/StUF/sector/bg/0310',
			haystack: $xml,
			message: 'npsLa01 must declare the BG namespace.'
		);
		$this->assertStringContainsString(
			needle: 'npsLa01',
			haystack: $xml,
			message: 'npsLa01 element must be present.'
		);

	}//end testBuildNpsLa01ContainsCorrectNamespaces()

	/**
	 * Test that buildNpsLa01 includes the person data fields.
	 *
	 * @return void
	 */
	public function testBuildNpsLa01ContainsPersonData(): void {
		$persons = [
			[
				'inp.bsn' => '999993653',
				'geslachtsnaam' => 'Moulin',
				'voornamen' => 'Suzanne',
			],
		];

		$xml = $this->builder->buildNpsLa01(
			persons: $persons,
			stuurgegevens: $this->stuurgegevens
		);

		$this->assertStringContainsString(needle: '999993653', haystack: $xml);
		$this->assertStringContainsString(needle: 'Moulin', haystack: $xml);
		$this->assertStringContainsString(needle: 'Suzanne', haystack: $xml);

	}//end testBuildNpsLa01ContainsPersonData()

	/**
	 * Test that buildNpsLa01 returns an empty antwoord for zero persons.
	 *
	 * @return void
	 */
	public function testBuildNpsLa01WithNoPersons(): void {
		$xml = $this->builder->buildNpsLa01(
			persons: [],
			stuurgegevens: $this->stuurgegevens
		);

		$this->assertStringContainsString(needle: '<StUF:aantalVoorkomens>0</StUF:aantalVoorkomens>', haystack: $xml);

	}//end testBuildNpsLa01WithNoPersons()

	/**
	 * Test that buildFo01 produces a valid SOAP fault with Fo01 error body.
	 *
	 * @return void
	 */
	public function testBuildFo01ProducesValidFault(): void {
		$xml = $this->builder->buildFo01(
			code: 'StUF046',
			omschrijving: 'Test error message.',
			stuurgegevens: $this->stuurgegevens
		);

		$this->assertStringContainsString(needle: 'SOAP-ENV:Fault', haystack: $xml);
		$this->assertStringContainsString(needle: 'Fo01Bericht', haystack: $xml);
		$this->assertStringContainsString(needle: 'StUF046', haystack: $xml);
		$this->assertStringContainsString(needle: 'Test error message.', haystack: $xml);

	}//end testBuildFo01ProducesValidFault()

	/**
	 * Test that buildAdrLa01 includes address data.
	 *
	 * @return void
	 */
	public function testBuildAdrLa01ContainsAddressData(): void {
		$addresses = [
			[
				'gor.straatnaam' => 'Hoofdstraat',
				'aoa.huisnummer' => '10',
				'aoa.postcode' => '1234AB',
				'wpl.woonplaatsNaam' => 'Utrecht',
			],
		];

		$xml = $this->builder->buildAdrLa01(
			addresses: $addresses,
			stuurgegevens: $this->stuurgegevens
		);

		$this->assertStringContainsString(needle: 'adrLa01', haystack: $xml);
		$this->assertStringContainsString(needle: 'Hoofdstraat', haystack: $xml);
		$this->assertStringContainsString(needle: '1234AB', haystack: $xml);

	}//end testBuildAdrLa01ContainsAddressData()

	/**
	 * Test that buildZakLa01 includes zaak data.
	 *
	 * @return void
	 */
	public function testBuildZakLa01ContainsZaakData(): void {
		$cases = [
			[
				'zaakidentificatie' => 'ZAAK-2024-001',
				'omschrijving' => 'Test zaak.',
				'zaaktype' => 'omgevingsvergunning',
			],
		];

		$xml = $this->builder->buildZakLa01(
			cases: $cases,
			stuurgegevens: $this->stuurgegevens
		);

		$this->assertStringContainsString(needle: 'zakLa01', haystack: $xml);
		$this->assertStringContainsString(needle: 'ZAAK-2024-001', haystack: $xml);
		$this->assertStringContainsString(needle: 'Test zaak.', haystack: $xml);

	}//end testBuildZakLa01ContainsZaakData()

	/**
	 * Test that buildBv03 includes the zaakidentificatie.
	 *
	 * @return void
	 */
	public function testBuildBv03ContainsZaakIdentificatie(): void {
		$xml = $this->builder->buildBv03(
			caseIdentification: 'ZAAK-2024-001',
			stuurgegevens: $this->stuurgegevens
		);

		$this->assertStringContainsString(needle: 'Bv03Bericht', haystack: $xml);
		$this->assertStringContainsString(needle: 'ZAAK-2024-001', haystack: $xml);

	}//end testBuildBv03ContainsZaakIdentificatie()

	/**
	 * Test that buildFo03 produces a valid SOAP fault with Fo03 error body.
	 *
	 * @return void
	 */
	public function testBuildFo03ProducesValidFault(): void {
		$xml = $this->builder->buildFo03(
			code: 'StUF050',
			omschrijving: 'Zaaktype is required.',
			stuurgegevens: $this->stuurgegevens
		);

		$this->assertStringContainsString(needle: 'SOAP-ENV:Fault', haystack: $xml);
		$this->assertStringContainsString(needle: 'Fo03Bericht', haystack: $xml);
		$this->assertStringContainsString(needle: 'StUF050', haystack: $xml);

	}//end testBuildFo03ProducesValidFault()

	/**
	 * Test that stuurgegevens are populated in npsLa01 responses.
	 *
	 * @return void
	 */
	public function testStuurgegevensArePopulated(): void {
		$xml = $this->builder->buildNpsLa01(
			persons: [],
			stuurgegevens: $this->stuurgegevens
		);

		$this->assertStringContainsString(needle: '001122334', haystack: $xml);
		$this->assertStringContainsString(needle: '998877665', haystack: $xml);
		$this->assertStringContainsString(needle: 'stuurgegevens', haystack: $xml);

	}//end testStuurgegevensArePopulated()

	/**
	 * Test that buildNpsLv01 produces a valid outbound query.
	 *
	 * @return void
	 */
	public function testBuildNpsLv01ProducesOutboundQuery(): void {
		$xml = $this->builder->buildNpsLv01(
			criteria: ['inp.bsn' => '999993653'],
			stuurgegevens: $this->stuurgegevens,
			maximumCount: 50
		);

		$this->assertStringContainsString(needle: 'npsLv01', haystack: $xml);
		$this->assertStringContainsString(needle: '999993653', haystack: $xml);
		$this->assertStringContainsString(needle: '50', haystack: $xml);

	}//end testBuildNpsLv01ProducesOutboundQuery()

	/**
	 * Test that scope filtering excludes unrequested fields.
	 *
	 * @return void
	 */
	public function testNpsLa01WithScopeFiltersFields(): void {
		$persons = [
			[
				'inp.bsn' => '999993653',
				'geslachtsnaam' => 'Moulin',
				'geboortedatum' => '19900515',
			],
		];

		$xml = $this->builder->buildNpsLa01(
			persons: $persons,
			stuurgegevens: $this->stuurgegevens,
			scope: ['inp.bsn', 'geslachtsnaam']
		);

		$this->assertStringContainsString(needle: '999993653', haystack: $xml);
		$this->assertStringContainsString(needle: 'Moulin', haystack: $xml);
		$this->assertStringNotContainsString(needle: '19900515', haystack: $xml);

	}//end testNpsLa01WithScopeFiltersFields()
	/**
	 * A person's verblijfsadres is rendered as a BG:verblijfsadres carrying
	 * only the address fields that are present, and is left out when the
	 * scope does not ask for it.
	 *
	 * @return void
	 */
	public function testNpsLa01RendersTheVerblijfsadresUnlessScopedOut(): void {
		$persons = [
			[
				'inp.bsn' => '999993653',
				'verblijfsadres' => [
					'gor.straatnaam' => 'Dorpsstraat',
					'aoa.postcode' => '1234AB',
					'wpl.woonplaatsNaam' => 'Ons Dorp',
				],
			],
		];

		// Asserted on the text: the envelope declares xmlns:StUF twice, so a
		// strict XML parser refuses the whole message (reported separately).
		$xml = $this->builder->buildNpsLa01(persons: $persons, stuurgegevens: $this->stuurgegevens);
		$this->assertSame(1, preg_match('#<BG:verblijfsadres>(.*?)</BG:verblijfsadres>#s', $xml, $match));
		$this->assertSame(1, substr_count($xml, '<BG:verblijfsadres>'));
		preg_match_all('#<BG:([\w.]+)>([^<]*)</BG:\1>#', $match[1], $fields, PREG_SET_ORDER);
		$children = [];
		foreach ($fields as $field) {
			$children[$field[1]] = $field[2];
		}

		$this->assertSame(
			['gor.straatnaam' => 'Dorpsstraat', 'aoa.postcode' => '1234AB', 'wpl.woonplaatsNaam' => 'Ons Dorp'],
			$children
		);

		$scoped = $this->builder->buildNpsLa01(persons: $persons, stuurgegevens: $this->stuurgegevens, scope: ['inp.bsn']);
		$this->assertStringNotContainsString('verblijfsadres', $scoped);
		$this->assertStringNotContainsString('Dorpsstraat', $scoped);

		$included = $this->builder->buildNpsLa01(persons: $persons, stuurgegevens: $this->stuurgegevens, scope: ['inp.bsn', 'verblijfsadres']);
		$this->assertStringContainsString('<BG:gor.straatnaam>Dorpsstraat</BG:gor.straatnaam>', $included);

	}//end testNpsLa01RendersTheVerblijfsadresUnlessScopedOut()

	/**
	 * Every message the builder writes is well-formed XML: the envelope
	 * declares each prefix once (it used to write xmlns:StUF twice).
	 *
	 * @return void
	 */
	public function testEveryMessageIsWellFormedXml(): void {
		$messages = [
			'npsLa01' => $this->builder->buildNpsLa01(persons: [['inp.bsn' => '999993653']], stuurgegevens: $this->stuurgegevens),
			'adrLa01' => $this->builder->buildAdrLa01(addresses: [], stuurgegevens: $this->stuurgegevens),
			'fo01' => $this->builder->buildFo01(code: 'StUF001', omschrijving: 'x', stuurgegevens: $this->stuurgegevens),
			'fo02' => $this->builder->buildFo02(code: 'StUF001', omschrijving: 'x', stuurgegevens: $this->stuurgegevens),
			'fo03' => $this->builder->buildFo03(code: 'StUF001', omschrijving: 'x', stuurgegevens: $this->stuurgegevens),
			'zakLa01' => $this->builder->buildZakLa01(cases: [], stuurgegevens: $this->stuurgegevens),
			'bv03' => $this->builder->buildBv03(caseIdentification: 'ZAAK-1', stuurgegevens: $this->stuurgegevens),
			'npsLv01' => $this->builder->buildNpsLv01(criteria: ['bsn' => '999993653'], stuurgegevens: $this->stuurgegevens),
		];

		foreach ($messages as $name => $xml) {
			$doc = new \DOMDocument();
			$this->assertTrue(@$doc->loadXML($xml), $name . ' must be well-formed XML.');
		}

	}//end testEveryMessageIsWellFormedXml()
}//end class

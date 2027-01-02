<?php

/**
 * Unit tests for DSOParserService.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\DSOParserService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for the DSO payload parser service.
 */
class DSOParserServiceTest extends TestCase {

	/**
	 * The base of a toepasbare-regels concept URI, as STAM's activiteitId carries it.
	 */
	private const TOEPASBARE_REGELS = 'http://toepasbare-regels.omgevingswet.overheid.nl/';

	/**
	 * @var DSOParserService
	 */
	private DSOParserService $parser;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$logger = $this->createMock(LoggerInterface::class);
		$this->parser = new DSOParserService($logger);

	}//end setUp()

	/**
	 * Test that a valid BSN passes the 11-proef.
	 *
	 * @return void
	 */
	public function testValidBSNPassesElfProef(): void {
		// 999993653 is a well-known test BSN.
		$this->assertTrue($this->parser->validateBSN('999993653'));

	}//end testValidBSNPassesElfProef()

	/**
	 * Test that an invalid BSN fails the 11-proef.
	 *
	 * @return void
	 */
	public function testInvalidBSNFailsElfProef(): void {
		$this->assertFalse($this->parser->validateBSN('123456789'));

	}//end testInvalidBSNFailsElfProef()

	/**
	 * Test that a non-numeric BSN fails validation.
	 *
	 * @return void
	 */
	public function testNonNumericBSNFails(): void {
		$this->assertFalse($this->parser->validateBSN('abcdefghi'));

	}//end testNonNumericBSNFails()

	/**
	 * Test that a valid ISO date passes validation.
	 *
	 * @return void
	 */
	public function testValidISODatePasses(): void {
		$this->assertTrue($this->parser->validateISODate('2024-01-15'));
		$this->assertTrue($this->parser->validateISODate('2024-01-15T10:30:00'));

	}//end testValidISODatePasses()

	/**
	 * Test that an invalid date format fails validation.
	 *
	 * @return void
	 */
	public function testInvalidDateFormatFails(): void {
		$this->assertFalse($this->parser->validateISODate('15-01-2024'));
		$this->assertFalse($this->parser->validateISODate('not-a-date'));

	}//end testInvalidDateFormatFails()

	/**
	 * Test that a valid payload passes validation.
	 *
	 * @return void
	 */
	public function testValidPayloadPassesValidation(): void {
		$payload = [
			'verzoekId' => 'dso-12345',
			'type' => 'aanvraag',
			'indieningsdatum' => '2024-06-15',
			'aanvrager' => ['bsn' => '999993653', 'naam' => 'Test'],
			'locatie' => ['bagAdres' => ['postcode' => '1234AB']],
			'activiteiten' => [['code' => 'Demo-0000-Bouwen', 'omschrijving' => 'Bouwen']],
		];

		$errors = $this->parser->validatePayload($payload);
		$this->assertEmpty($errors);

	}//end testValidPayloadPassesValidation()

	/**
	 * Test that missing required fields produce errors.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/dso-omgevingsloket/spec.md#scenario-missing-required-activiteiten-array-rejected
	 */
	public function testMissingRequiredFieldsProduceErrors(): void {
		$payload = [];

		$errors = $this->parser->validatePayload($payload);

		$this->assertNotEmpty($errors);

		$fieldNames = array_column($errors, 'field');
		$this->assertContains('verzoekId', $fieldNames);
		$this->assertContains('type', $fieldNames);
		$this->assertContains('indieningsdatum', $fieldNames);
		$this->assertContains('aanvrager', $fieldNames);
		$this->assertContains('locatie', $fieldNames);
		$this->assertContains('activiteiten', $fieldNames);

	}//end testMissingRequiredFieldsProduceErrors()

	/**
	 * Test that an invalid type produces an error.
	 *
	 * @return void
	 */
	public function testInvalidTypeProducesError(): void {
		$payload = [
			'verzoekId' => 'dso-12345',
			'type' => 'ongeldig',
			'indieningsdatum' => '2024-06-15',
			'aanvrager' => ['naam' => 'Test'],
			'locatie' => ['bagAdres' => []],
			'activiteiten' => [['code' => 'Demo-0000-Bouwen']],
		];

		$errors = $this->parser->validatePayload($payload);
		$fieldNames = array_column($errors, 'field');
		$this->assertContains('type', $fieldNames);

	}//end testInvalidTypeProducesError()

	/**
	 * Test that an invalid BSN produces an error.
	 *
	 * @return void
	 */
	public function testInvalidBSNInPayloadProducesError(): void {
		$payload = [
			'verzoekId' => 'dso-12345',
			'type' => 'aanvraag',
			'indieningsdatum' => '2024-06-15',
			'aanvrager' => ['bsn' => '123456789', 'naam' => 'Test'],
			'locatie' => ['bagAdres' => []],
			'activiteiten' => [['code' => 'Demo-0000-Bouwen']],
		];

		$errors = $this->parser->validatePayload($payload);
		$fieldNames = array_column($errors, 'field');
		$this->assertContains('aanvrager.bsn', $fieldNames);

	}//end testInvalidBSNInPayloadProducesError()

	/**
	 * A verzoek whose indieningsdatum is not ISO 8601 is answered with a format
	 * error on that field that names the expected format.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/dso-omgevingsloket/spec.md#scenario-invalid-indieningsdatum-format-rejected
	 */
	public function testAnInvalidIndieningsdatumIsAFormatErrorNamingIso8601(): void {
		$payload = [
			'verzoekId' => 'dso-12345',
			'type' => 'aanvraag',
			'indieningsdatum' => '15-06-2024',
			'aanvrager' => ['bsn' => '999993653', 'naam' => 'Test'],
			'locatie' => ['bagAdres' => ['postcode' => '1234AB']],
			'activiteiten' => [['code' => 'Demo-0000-Bouwen', 'omschrijving' => 'Bouwen']],
		];

		$errors = $this->parser->validatePayload($payload);

		$this->assertCount(1, $errors);
		$this->assertSame('indieningsdatum', $errors[0]['field']);
		$this->assertSame('invalid_date_format', $errors[0]['error']);
		$this->assertStringContainsString('ISO 8601', $errors[0]['message']);

	}//end testAnInvalidIndieningsdatumIsAFormatErrorNamingIso8601()

	/**
	 * Test that parseVerzoek extracts all fields.
	 *
	 * @return void
	 */
	public function testParseVerzoekExtractsAllFields(): void {
		$payload = [
			'verzoekId' => 'dso-12345',
			'bronorganisatie' => '00000001234567890000',
			'type' => 'aanvraag',
			'indieningsdatum' => '2024-06-15',
			'aanvrager' => ['bsn' => '999993653', 'naam' => 'Jansen'],
			'locatie' => ['bagAdres' => ['postcode' => '1234AB', 'huisnummer' => '10']],
			'activiteiten' => [['code' => 'Demo-0000-Bouwen', 'omschrijving' => 'Bouwen']],
			'bouwkosten' => '250000',
		];

		$request = $this->parser->parseRequest($payload);

		$this->assertSame('dso-12345', $request['verzoekId']);
		$this->assertSame('aanvraag', $request['type']);
		$this->assertSame('ontvangen', $request['status']);
		$this->assertSame(250000.0, $request['bouwkosten']);
		$this->assertSame('999993653', $request['aanvrager']['bsn']);
		$this->assertCount(1, $request['activiteiten']);
		$this->assertSame('Demo-0000-Bouwen', $request['activiteiten'][0]['activityId']);

	}//end testParseVerzoekExtractsAllFields()

	/**
	 * Test that GML point conversion works.
	 *
	 * @return void
	 */
	public function testParseLocatieConvertsGMLPoint(): void {
		$payload = [
			'verzoekId' => 'dso-12345',
			'type' => 'aanvraag',
			'indieningsdatum' => '2024-06-15',
			'aanvrager' => [],
			'locatie' => [
				'gmlGeometrie' => '<gml:Point><gml:pos>52.370216 4.895168</gml:pos></gml:Point>',
			],
			'activiteiten' => [],
		];

		$request = $this->parser->parseRequest($payload);

		$this->assertNotNull($request['locatie']['geometrie']);
		$this->assertSame('Point', $request['locatie']['geometrie']['type']);
		$this->assertEqualsWithDelta(4.895168, $request['locatie']['geometrie']['coordinates'][0], 0.0001);
		$this->assertEqualsWithDelta(52.370216, $request['locatie']['geometrie']['coordinates'][1], 0.0001);

	}//end testParseLocatieConvertsGMLPoint()

	/**
	 * The bijlagen references come out as a fixed `{name, url}` shape: `naam`
	 * is the name, the URL path is the fallback, and an entry without a URL
	 * is kept so the download job can record it as failed.
	 *
	 * @spec openspec/changes/archive/2026-11-26-dso-attachments-on-the-request/tasks.md#task-1.2
	 *
	 * @return void
	 */
	public function testParseRequestReturnsAttachmentsAsNameAndUrl(): void {
		$payload = [
			'verzoekId' => 'dso-12345',
			'type' => 'aanvraag',
			'bijlagen' => [
				['naam' => 'bouwtekening.pdf', 'type' => 'tekening', 'url' => 'https://dso-lv.nl/docs/abc123'],
				['type' => 'rapport', 'url' => 'https://dso-lv.nl/docs/constructie.pdf?v=2'],
				['naam' => 'zonder-url.pdf'],
				'not-an-entry',
			],
		];

		$request = $this->parser->parseRequest($payload);

		$this->assertSame(
			[
				['name' => 'bouwtekening.pdf', 'url' => 'https://dso-lv.nl/docs/abc123'],
				['name' => 'constructie.pdf', 'url' => 'https://dso-lv.nl/docs/constructie.pdf?v=2'],
				['name' => 'zonder-url.pdf', 'url' => ''],
			],
			$request['bijlagen']
		);

	}//end testParseRequestReturnsAttachmentsAsNameAndUrl()

	/**
	 * Per activiteit the parser keeps the STAM identifiers and the
	 * onderliggende activiteit, in integriq's JSON field names. The STAM XML
	 * element names behind them are not verified yet (task 1.1).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-07-dso-activity-mapping-table/specs/dso-omgevingsloket/spec.md#scenario-activiteiten-array-tagged-with-zaaktypen
	 */
	public function testParseRequestKeepsTheStamActivityIdentifiers(): void {
		$request = $this->parser->parseRequest(
			[
				'verzoekId' => 'dso-stam-1',
				'activiteiten' => [
					[
						'imowId' => 'nl.imow-gm0000.activiteit.DemoMilieu',
						'activityId' => 'Demo-0000-Milieu',
						'activityName' => 'Milieubelastende activiteit',
						'volgnr' => 2,
						'underlying' => ['imowId' => 'nl.imow-gm0000.activiteit.DemoTankstation', 'activityName' => 'Tankstation'],
					],
				],
			]
		);

		$this->assertSame(
			[
				'imowId' => 'nl.imow-gm0000.activiteit.DemoMilieu',
				'activityId' => 'Demo-0000-Milieu',
				'activityName' => 'Milieubelastende activiteit',
				'volgnr' => '2',
				'underlying' => ['imowId' => 'nl.imow-gm0000.activiteit.DemoTankstation', 'activityId' => null, 'activityName' => 'Tankstation'],
			],
			$request['activiteiten'][0]
		);

	}//end testParseRequestKeepsTheStamActivityIdentifiers()

	/**
	 * A projectactiviteit under STAM 6.3.1's own element names (verzoek-6.3.1.xsd,
	 * values from the published example "2025073100001_STAM6 Aanvraag vergunning")
	 * parses to the same fields; the onderliggende activiteit follows the XSD's
	 * OnderliggendeActiviteit type, which no published example carries.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-07-dso-activity-mapping-table/tasks.md#task-1.2
	 */
	public function testTheStamElementNamesParse(): void {
		$request = $this->parser->parseRequest(
			payload: [
				'activiteiten' => [
					[
						'activiteitId' => self::TOEPASBARE_REGELS . '00000001003214345000/id/concept/'
							. 'IndieningsvereistenVergunningnl.imow-mnre1034.activiteit.Tankstation',
						'imowId' => 'nl.imow-mnre1034.activiteit.Tankstation',
						'activiteitnaam' => 'Tankstation',
						'volgnummer' => '1',
					],
					[
						'activiteitId' => self::TOEPASBARE_REGELS . '00000001001876387000/id/concept/'
							. 'IndieningsvereistenVergunningnl.imow-gm0599.activiteit.Zonnecollector',
						'imowId' => 'nl.imow-gm0599.activiteit.Zonnecollector',
						'activiteitnaam' => 'Zonnepaneel of zonnecollector bouwen, in stand houden of gebruiken',
						'volgnummer' => '2',
						'onderliggendeActiviteit' => [
							'activiteitId' => self::TOEPASBARE_REGELS . '00000001001876387000/id/concept/'
								. 'IndieningsvereistenVergunningnl.imow-gm0599.activiteit.Bouwen',
							'imowId' => 'nl.imow-gm0599.activiteit.Bouwen',
							'activiteitnaam' => 'Bouwen',
						],
					],
				],
			]
		);

		$this->assertSame(expected: 'nl.imow-mnre1034.activiteit.Tankstation', actual: $request['activiteiten'][0]['imowId']);
		$this->assertStringEndsWith(suffix: 'activiteit.Tankstation', string: $request['activiteiten'][0]['activityId']);
		$this->assertSame(expected: 'Tankstation', actual: $request['activiteiten'][0]['activityName']);
		$this->assertSame(expected: '1', actual: $request['activiteiten'][0]['volgnr']);
		$this->assertNull(actual: $request['activiteiten'][0]['underlying']);
		$this->assertSame(expected: '2', actual: $request['activiteiten'][1]['volgnr']);
		$this->assertSame(expected: 'nl.imow-gm0599.activiteit.Bouwen', actual: $request['activiteiten'][1]['underlying']['imowId']);
		$this->assertSame(expected: 'Bouwen', actual: $request['activiteiten'][1]['underlying']['activityName']);

	}//end testTheStamElementNamesParse()

	/**
	 * Every imow-id a published STAM 6 example carries fits the
	 * `dso_activity_mapping.imowId` pattern, so a row can be made for it.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-07-dso-activity-mapping-table/tasks.md#task-1.1
	 */
	public function testRealImowIdsFitTheMappingPattern(): void {
		$fragment = json_decode(
			json: (string)file_get_contents(filename: __DIR__ . '/../../../lib/Settings/register.d/dso-activity-mapping.json'),
			associative: true
		);
		$pattern = null;
		foreach ($fragment['components']['schemas'] as $schema) {
			$pattern ??= ($schema['properties']['imowId']['pattern'] ?? null);
		}

		$this->assertIsString(actual: $pattern);
		$imowIds = ['nl.imow-mnre1034.activiteit.Tankstation', 'nl.imow-gm0599.activiteit.Zonnecollector', 'nl.imow-mnre1034.activiteit.Zendmasten'];
		foreach ($imowIds as $imowId) {
			$this->assertMatchesRegularExpression(pattern: '/' . $pattern . '/', string: $imowId);
		}

	}//end testRealImowIdsFitTheMappingPattern()

	/**
	 * An activiteit with only the old `code` field returns that value as
	 * `activityId`, and `omschrijving` as `activityName`.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-07-dso-activity-mapping-table/specs/dso-omgevingsloket/spec.md#scenario-the-old-integriq-code-field-still-parses
	 * @spec openspec/specs/dso-omgevingsloket/spec.md#scenario-the-old-integriq-code-field-still-parses
	 */
	public function testTheOldCodeFieldStillParses(): void {
		$request = $this->parser->parseRequest(
			['activiteiten' => [['code' => 'Demo-0000-Kappen', 'omschrijving' => 'Kappen'], ['activiteitCode' => 'Demo-0000-Uitrit']]]
		);

		$this->assertSame('Demo-0000-Kappen', $request['activiteiten'][0]['activityId']);
		$this->assertSame('Kappen', $request['activiteiten'][0]['activityName']);
		$this->assertNull($request['activiteiten'][0]['imowId']);
		$this->assertSame('Demo-0000-Uitrit', $request['activiteiten'][1]['activityId']);

	}//end testTheOldCodeFieldStillParses()

	/**
	 * A natural person's aanvrager block keeps the BSN, name, address and contact details.
	 *
	 * @spec openspec/specs/dso-omgevingsloket/spec.md
	 *
	 * @return void
	 */
	public function testThePersonAanvragerBlockKeepsEveryDeclaredField(): void {
		$address = ['straat' => 'Dorpsstraat', 'huisnummer' => '10', 'postcode' => '1234AB'];
		$contact = ['email' => 'a.jansen@example.nl', 'telefoon' => '0612345678'];

		$request = $this->parser->parseRequest(
			[
				'aanvrager' => ['bsn' => '999993653', 'naam' => 'A. Jansen', 'adres' => $address, 'contactgegevens' => $contact],
			]
		);

		$this->assertSame(expected: '999993653', actual: $request['aanvrager']['bsn']);
		$this->assertSame(expected: 'A. Jansen', actual: $request['aanvrager']['naam']);
		$this->assertSame(expected: $address, actual: $request['aanvrager']['adres']);
		$this->assertSame(expected: $contact, actual: $request['aanvrager']['contactgegevens']);
		$this->assertNull(actual: $request['aanvrager']['kvkNummer']);

	}//end testThePersonAanvragerBlockKeepsEveryDeclaredField()

	/**
	 * A KVK-registered bedrijf comes out with its company fields and no BSN.
	 *
	 * @spec openspec/specs/dso-omgevingsloket/spec.md
	 *
	 * @return void
	 */
	public function testABedrijfAanvragerKeepsTheKvkFieldsAndNoBsn(): void {
		$request = $this->parser->parseRequest(
			[
				'aanvrager' => ['bedrijfsnaam' => 'Bouw BV', 'kvkNummer' => '12345678', 'vestigingsnummer' => '000012345678'],
			]
		);

		$this->assertSame(expected: 'Bouw BV', actual: $request['aanvrager']['bedrijfsnaam']);
		$this->assertSame(expected: '12345678', actual: $request['aanvrager']['kvkNummer']);
		$this->assertSame(expected: '000012345678', actual: $request['aanvrager']['vestigingsnummer']);
		$this->assertNull(actual: $request['aanvrager']['bsn']);

	}//end testABedrijfAanvragerKeepsTheKvkFieldsAndNoBsn()

	/**
	 * The bouwkosten become a number, and stay empty when the verzoek has none.
	 *
	 * @spec openspec/specs/dso-omgevingsloket/spec.md
	 *
	 * @return void
	 */
	public function testBouwkostenBecomeANumberAndStayEmptyWhenAbsent(): void {
		$with = $this->parser->parseRequest(['bouwkosten' => '125000.50']);
		$without = $this->parser->parseRequest([]);

		$this->assertSame(expected: 125000.5, actual: $with['bouwkosten']);
		$this->assertNull(actual: $without['bouwkosten']);

	}//end testBouwkostenBecomeANumberAndStayEmptyWhenAbsent()

	/**
	 * The projectbeschrijving is kept verbatim, and left out when the verzoek has none.
	 *
	 * @spec openspec/specs/dso-omgevingsloket/spec.md
	 *
	 * @return void
	 */
	public function testTheProjectbeschrijvingIsKeptVerbatim(): void {
		$text = "Verbouwing van de schuur (zie bijlage 2).\nBouwtekening BT-77 en <b>kavel</b> 12.";

		$with = $this->parser->parseRequest(['projectbeschrijving' => $text]);
		$without = $this->parser->parseRequest([]);

		$this->assertSame(expected: $text, actual: $with['projectbeschrijving']);
		$this->assertArrayNotHasKey(key: 'projectbeschrijving', array: $without);

	}//end testTheProjectbeschrijvingIsKeptVerbatim()

}//end class

<?php

/**
 * Unit tests for StufZdsMessageBuilder.
 *
 * Ported from dossiq's StufMessageBuilderTest and StufMessageBuilderOutboundTest.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\StufZkn
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\StufZkn;

use DOMDocument;
use DOMXPath;
use OCA\Integriq\Exception\StufZknTranslationException;
use OCA\Integriq\Service\StufZkn\StufProviderOperationMapper;
use OCA\Integriq\Service\StufZkn\StufZdsMessageBuilder;
use OCA\Integriq\Service\StufZkn\StufZknNamespaces;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Service\StufZkn\StufZdsMessageBuilder::class)]
class StufZdsMessageBuilderTest extends TestCase {

	/**
	 * The builder.
	 *
	 * @var StufZdsMessageBuilder
	 */
	private StufZdsMessageBuilder $builder;

	/**
	 * A routing with every field set.
	 *
	 * @var array
	 */
	private array $routing;

	/**
	 * Set up.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->builder = new StufZdsMessageBuilder();
		$this->routing = $this->builder->routing(
			source: [
				'configuration' => [
					'organisatie' => '0363',
					'applicatie' => 'dossiq',
					'ontvangerOrganisatie' => '0363',
					'ontvangerApplicatie' => 'ZSH',
					'ontvangerGebruiker' => 'zds',
				],
			],
			wsse: ['username' => 'stuf-user', 'password' => 's3cr<t'],
		);
	}//end setUp()

	/**
	 * Parse an envelope, failing the test when it is not well-formed.
	 *
	 * @param string $xml The envelope.
	 *
	 * @return DOMXPath An xpath over it with soapenv/stuf/zkn/bg/wsse bound.
	 */
	private function xpath(string $xml): DOMXPath {
		$document = new DOMDocument();
		$this->assertTrue($document->loadXML($xml), 'The envelope is well-formed XML');
		$xpath = new DOMXPath($document);
		$xpath->registerNamespace('soapenv', StufZknNamespaces::SOAP);
		$xpath->registerNamespace('stuf', StufZknNamespaces::STUF);
		$xpath->registerNamespace('zkn', StufZknNamespaces::ZKN);
		$xpath->registerNamespace('bg', StufZdsMessageBuilder::NS_BG);
		$xpath->registerNamespace('wsse', StufZdsMessageBuilder::NS_WSSE);
		return $xpath;
	}//end xpath()

	/**
	 * A creeerZaak carries the zaaktype the caller mapped, the zaak entity and the routing quartet.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#scenario-a-creeerzaak-carries-the-zaaktype-the-caller-mapped
	 */
	public function testCaseCreationCarriesTheMappedZaaktypeAndRouting(): void {
		$message = $this->builder->caseCreation(
			case: ['omschrijving' => 'Bezwaar & beroep', 'startdatum' => '20261011', 'betrokkenen' => [['bsn' => '999993653', 'role' => 'heeftAlsInitiator']]],
			zaaktypeOmschrijving: 'Bezwaarschrift behandelen',
			routing: $this->routing,
		);

		$xpath = $this->xpath($message['xml']);
		$this->assertSame('Bezwaarschrift behandelen', $xpath->evaluate('string(//zkn:zakLk01/zkn:object/zkn:isVan/zkn:gerelateerde/zkn:omschrijving)'));
		$this->assertSame('T', $xpath->evaluate('string(//zkn:zakLk01/zkn:parameters/stuf:mutatiesoort)'));
		$this->assertSame('Bezwaar & beroep', $xpath->evaluate('string(//zkn:zakLk01/zkn:object/zkn:omschrijving)'));
		$this->assertSame('T', $xpath->evaluate('string(//zkn:object/@stuf:verwerkingssoort)'));
		$this->assertSame('999993653', $xpath->evaluate('string(//zkn:heeftAlsInitiator/zkn:gerelateerde/zkn:natuurlijkPersoon/bg:inp.bsn)'));
		$this->assertSame('Lk01', $xpath->evaluate('string(//stuf:berichtcode)'));
		$this->assertSame('creeerZaak', $xpath->evaluate('string(//stuf:functie)'));
		$this->assertSame('dossiq', $xpath->evaluate('string(//stuf:zender/stuf:applicatie)'));
		$this->assertSame('ZSH', $xpath->evaluate('string(//stuf:ontvanger/stuf:applicatie)'));
		$this->assertSame('zds', $xpath->evaluate('string(//stuf:ontvanger/stuf:gebruiker)'));
		$this->assertSame($message['referentienummer'], $xpath->evaluate('string(//stuf:referentienummer)'));
		$this->assertSame(0.0, $xpath->evaluate('count(//zkn:object/zkn:identificatie)'));
	}//end testCaseCreationCarriesTheMappedZaaktypeAndRouting()

	/**
	 * A creeerZaak integriq sends is read back by integriq's own provider side as the case it was built from.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-case-message-construction
	 */
	public function testCaseCreationIsReadBackByTheProviderMapper(): void {
		$message = $this->builder->caseCreation(
			case: ['omschrijving' => 'Bezwaar', 'startdatum' => '20261011', 'betrokkenen' => [['bsn' => '999993653', 'role' => 'heeftAlsInitiator']]],
			zaaktypeOmschrijving: 'Bezwaarschrift behandelen',
			routing: $this->routing,
		);

		$document = new DOMDocument();
		$document->loadXML($message['xml']);
		$zakLk01 = simplexml_import_dom($document->getElementsByTagNameNS(StufZknNamespaces::ZKN, 'zakLk01')->item(0));
		$mutatiesoort = (string)($zakLk01->xpath('./*[local-name()="parameters"]/*[local-name()="mutatiesoort"]')[0] ?? '');

		$operation = (new StufProviderOperationMapper())->caseOperation(message: $zakLk01, mutatiesoort: $mutatiesoort);

		$this->assertSame('create', $operation['action']);
		$this->assertSame('Bezwaar', $operation['title']);
		$this->assertSame('2026-10-11', $operation['startDate']);
		$this->assertSame('Bezwaarschrift behandelen', $operation['caseTypeName']);
		$this->assertSame(['type' => 'person', 'sourceId' => '999993653'], $operation['initiator']);
	}//end testCaseCreationIsReadBackByTheProviderMapper()

	/**
	 * A pre-allocated identificatie goes into the object.
	 *
	 * @return void
	 */
	public function testCaseCreationCarriesAPreAllocatedIdentificatie(): void {
		$message = $this->builder->caseCreation(case: [], zaaktypeOmschrijving: 'Melding', routing: $this->routing, caseIdentification: 'ZAAK-2026-1');
		$this->assertSame('ZAAK-2026-1', $this->xpath($message['xml'])->evaluate('string(//zkn:object/zkn:identificatie)'));
	}//end testCaseCreationCarriesAPreAllocatedIdentificatie()

	/**
	 * A case without a zaaktype is refused before anything is built.
	 *
	 * @return void
	 */
	public function testCaseWithoutZaaktypeIsRefused(): void {
		$this->expectException(StufZknTranslationException::class);
		$this->builder->caseCreation(case: ['omschrijving' => 'x'], zaaktypeOmschrijving: ' ', routing: $this->routing);
	}//end testCaseWithoutZaaktypeIsRefused()

	/**
	 * Documents are left out unless asked for, and base64-encoded when they are.
	 *
	 * @return void
	 */
	public function testDocumentsAreOmittedUnlessRequestedAndEncodedWhenRequested(): void {
		$case = ['documenten' => [['name' => 'brief.pdf', 'mime' => 'application/pdf', 'bytes' => 'PDF-BYTES']]];

		$without = $this->builder->caseCreation(case: $case, zaaktypeOmschrijving: 'Melding', routing: $this->routing);
		$this->assertSame(0.0, $this->xpath($without['xml'])->evaluate('count(//zkn:heeftRelevant)'));

		$with  = $this->builder->caseCreation(case: $case, zaaktypeOmschrijving: 'Melding', routing: $this->routing, opts: ['includeDocuments' => true]);
		$xpath = $this->xpath($with['xml']);
		$this->assertSame(base64_encode('PDF-BYTES'), $xpath->evaluate('string(//zkn:heeftRelevant//stuf:bestandsinhoud)'));
		$this->assertSame('brief.pdf', $xpath->evaluate('string(//zkn:heeftRelevant//stuf:bestandsnaam)'));
	}//end testDocumentsAreOmittedUnlessRequestedAndEncodedWhenRequested()

	/**
	 * Documents over the ceiling are refused before anything is sent.
	 *
	 * @return void
	 */
	public function testOversizedDocumentsAreRefused(): void {
		$this->expectException(StufZknTranslationException::class);
		$this->builder->caseCreation(
			case: ['documenten' => [['bytes' => str_repeat('a', 11)]]],
			zaaktypeOmschrijving: 'Melding',
			routing: $this->routing,
			opts: ['includeDocuments' => true, 'payloadLimitBytes' => 10],
		);
	}//end testOversizedDocumentsAreRefused()

	/**
	 * An updateZaak is a ZDS 1.2 zakLk01 W with the old and the new object, of only the updatable fields given.
	 *
	 * @return void
	 */
	public function testCaseUpdateIsAnOldNewLk01(): void {
		$message = $this->builder->caseUpdate(
			caseIdentification: 'ZAAK-1',
			changes: ['einddatum' => '20261231', 'omschrijving' => null, 'status' => 'x', 'resultaattoelichting' => 'Verleend'],
			previous: ['einddatum' => '', 'omschrijving' => 'Oud', 'resultaattoelichting' => 'Open'],
			routing: $this->routing
		);
		$xpath = $this->xpath($message['xml']);
		$this->assertSame(0.0, $xpath->evaluate('count(//zkn:zakLk02)'));
		$this->assertSame('Lk01', $xpath->evaluate('string(//zkn:zakLk01/zkn:stuurgegevens/stuf:berichtcode)'));
		$this->assertSame('updateZaak', $xpath->evaluate('string(//zkn:zakLk01/zkn:stuurgegevens/stuf:functie)'));
		$this->assertSame('W', $xpath->evaluate('string(//zkn:zakLk01/zkn:parameters/stuf:mutatiesoort)'));
		$this->assertSame(2.0, $xpath->evaluate('count(//zkn:zakLk01/zkn:object)'));
		$this->assertSame(2.0, $xpath->evaluate('count(//zkn:zakLk01/zkn:object[zkn:identificatie="ZAAK-1"][@stuf:verwerkingssoort="W"])'));
		$this->assertSame('true', $xpath->evaluate('string(//zkn:zakLk01/zkn:object[1]/zkn:einddatum/@*[local-name()="nil"])'));
		$this->assertSame('geenWaarde', $xpath->evaluate('string(//zkn:zakLk01/zkn:object[1]/zkn:einddatum/@stuf:noValue)'));
		$this->assertSame('Open', $xpath->evaluate('string(//zkn:zakLk01/zkn:object[1]/zkn:resultaat/zkn:toelichting)'));
		$this->assertSame('20261231', $xpath->evaluate('string(//zkn:zakLk01/zkn:object[2]/zkn:einddatum)'));
		$this->assertSame('Verleend', $xpath->evaluate('string(//zkn:zakLk01/zkn:object[2]/zkn:resultaat/zkn:toelichting)'));
		$this->assertSame(0.0, $xpath->evaluate('count(//zkn:object/zkn:omschrijving)'));
		$this->assertSame(0.0, $xpath->evaluate('count(//zkn:object/zkn:status)'));
		$this->assertSame(0.0, $xpath->evaluate('count(//zkn:object/zkn:resultaattoelichting)'));
		$this->assertSame(['resultaat', 'einddatum'], $this->childNames(xpath: $xpath, object: 2));
	}//end testCaseUpdateIsAnOldNewLk01()

	/**
	 * integriq's own provider side reads the updateZaak it builds as an update of the new values, with no clears.
	 *
	 * @return void
	 */
	public function testCaseUpdateRoundTripsThroughTheProviderMapper(): void {
		$message = $this->builder->caseUpdate(
			caseIdentification: 'ZAAK-1',
			changes: ['omschrijving' => 'Nieuw', 'einddatum' => '20261231'],
			previous: ['omschrijving' => 'Oud'],
			routing: $this->routing
		);
		$operation = (new StufProviderOperationMapper())->caseOperation(message: $this->zakLk01(xml: $message['xml']), mutatiesoort: 'W');
		$this->assertSame(StufProviderOperationMapper::ACTION_UPDATE, $operation['action']);
		$this->assertSame('ZAAK-1', $operation['identifier']);
		$this->assertSame('Nieuw', $operation['title']);
		$this->assertArrayNotHasKey('clears', $operation);
	}//end testCaseUpdateRoundTripsThroughTheProviderMapper()

	/**
	 * An actualiseerZaakstatus adds the status as a heeft relation in the new object of a W pair.
	 *
	 * @return void
	 */
	public function testCaseStatusUpdateIsAnOldNewLk01(): void {
		$message = $this->builder->caseStatusUpdate(
			caseIdentification: 'ZAAK-1',
			status: ['volgnummer' => 3, 'omschrijving' => 'Afgehandeld', 'datumStatusGezet' => '20261231120000'],
			routing: $this->routing
		);
		$xpath = $this->xpath($message['xml']);
		$this->assertSame('actualiseerZaakstatus', $xpath->evaluate('string(//zkn:zakLk01/zkn:stuurgegevens/stuf:functie)'));
		$this->assertSame('W', $xpath->evaluate('string(//zkn:zakLk01/zkn:parameters/stuf:mutatiesoort)'));
		$this->assertSame(2.0, $xpath->evaluate('count(//zkn:zakLk01/zkn:object)'));
		$this->assertSame(0.0, $xpath->evaluate('count(//zkn:zakLk01/zkn:object[1]/zkn:heeft)'));
		$heeft = '//zkn:zakLk01/zkn:object[2]/zkn:heeft[@stuf:entiteittype="ZAKSTT"][@stuf:verwerkingssoort="T"]';
		$this->assertSame('3', $xpath->evaluate('string(' . $heeft . '/zkn:gerelateerde[@stuf:entiteittype="STT"]/zkn:volgnummer)'));
		$this->assertSame('Afgehandeld', $xpath->evaluate('string(' . $heeft . '/zkn:gerelateerde/zkn:omschrijving)'));
		$this->assertSame('20261231120000', $xpath->evaluate('string(' . $heeft . '/zkn:datumStatusGezet)'));
	}//end testCaseStatusUpdateIsAnOldNewLk01()

	/**
	 * A status without a statustype is refused before anything is built.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#scenario-a-status-without-a-statustype-is-refused
	 */
	public function testCaseStatusUpdateWithoutAStatustypeIsRefused(): void {
		$this->expectException(StufZknTranslationException::class);
		$this->builder->caseStatusUpdate(caseIdentification: 'ZAAK-1', status: ['datumStatusGezet' => '20261231'], routing: $this->routing);
	}//end testCaseStatusUpdateWithoutAStatustypeIsRefused()

	/**
	 * The zakLk01 element of a built envelope.
	 *
	 * @param string $xml The envelope.
	 *
	 * @return \SimpleXMLElement The zakLk01.
	 */
	private function zakLk01(string $xml): \SimpleXMLElement {
		$document = new DOMDocument();
		$document->loadXML($xml);

		return simplexml_import_dom($document->getElementsByTagNameNS(StufZknNamespaces::ZKN, 'zakLk01')->item(0));
	}//end zakLk01()

	/**
	 * The local names of the children of one object of the zakLk01, after its identificatie.
	 *
	 * @param DOMXPath $xpath  The xpath over the message.
	 * @param int      $object The object's position (1-based).
	 *
	 * @return string[] The names.
	 */
	private function childNames(DOMXPath $xpath, int $object): array {
		$names = [];
		foreach ($xpath->query('//zkn:zakLk01/zkn:object[' . $object . ']/*[local-name()!="identificatie"]') as $node) {
			$names[] = $node->localName;
		}

		return $names;
	}//end childNames()

	/**
	 * A geefZaakdetails asks for the zaak and the scope elements.
	 *
	 * @return void
	 */
	public function testCaseDetailsQueryCarriesIdentificatieAndScope(): void {
		$message = $this->builder->caseDetailsQuery(caseIdentification: 'ZAAK-9', routing: $this->routing, wantedElements: ['omschrijving', 'heeftStatus']);
		$xpath   = $this->xpath($message['xml']);
		$this->assertSame('ZAAK-9', $xpath->evaluate('string(//zkn:zakLv01/zkn:gelijk/zkn:identificatie)'));
		$this->assertSame(1.0, $xpath->evaluate('count(//zkn:scope/zkn:object/zkn:heeftStatus)'));
		$this->assertSame('Lv01', $xpath->evaluate('string(//stuf:berichtcode)'));
	}//end testCaseDetailsQueryCarriesIdentificatieAndScope()

	/**
	 * A genereerZaakIdentificatie is the ZDS 1.2 Di02.
	 *
	 * @return void
	 */
	public function testCaseIdentificationRequestIsADi02(): void {
		$xpath = $this->xpath($this->builder->caseIdentificationRequest(routing: $this->routing)['xml']);
		$this->assertSame(1.0, $xpath->evaluate('count(//soapenv:Body/zkn:genereerZaakIdentificatie_Di02)'));
		$this->assertSame('Di02', $xpath->evaluate('string(//stuf:berichtcode)'));
		$this->assertSame('genereerZaakIdentificatie', $xpath->evaluate('string(//stuf:functie)'));
	}//end testCaseIdentificationRequestIsADi02()

	/**
	 * A vrij bericht is named by its template and carries the payload.
	 *
	 * @return void
	 */
	public function testFreeMessageIsNamedByItsTemplate(): void {
		$message = $this->builder->freeMessage(template: ['name' => 'meldBesluit', 'verplichteVelden' => ['besluit']], payload: ['besluit' => 'toegekend'], routing: $this->routing);
		$xpath   = $this->xpath($message['xml']);
		$this->assertSame('toegekend', $xpath->evaluate('string(//zkn:meldBesluit_Du01/zkn:parameters/zkn:besluit)'));
		$this->assertSame('meldBesluit', $xpath->evaluate('string(//stuf:functie)'));
	}//end testFreeMessageIsNamedByItsTemplate()

	/**
	 * A vrij bericht without a required field is refused.
	 *
	 * @return void
	 */
	public function testFreeMessageRequiresTheTemplatesFields(): void {
		$this->expectException(StufZknTranslationException::class);
		$this->builder->freeMessage(template: ['name' => 'meldBesluit', 'verplichteVelden' => ['besluit']], payload: [], routing: $this->routing);
	}//end testFreeMessageRequiresTheTemplatesFields()

	/**
	 * The UsernameToken is in the header, escaped; without a user there is no header.
	 *
	 * @return void
	 */
	public function testUsernameTokenHeaderOnlyWhenTheSourceNamesAUser(): void {
		$xpath = $this->xpath($this->builder->caseIdentificationRequest(routing: $this->routing)['xml']);
		$this->assertSame('stuf-user', $xpath->evaluate('string(//soapenv:Header/wsse:Security/wsse:UsernameToken/wsse:Username)'));
		$this->assertSame('s3cr<t', $xpath->evaluate('string(//wsse:Password)'));

		$bare = $this->routing;
		$bare['wsse'] = null;
		$this->assertSame(0.0, $this->xpath($this->builder->caseIdentificationRequest(routing: $bare)['xml'])->evaluate('count(//soapenv:Header)'));
	}//end testUsernameTokenHeaderOnlyWhenTheSourceNamesAUser()

	/**
	 * A token can be added at send time to an envelope built without one, and an envelope never gets two.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-credentials-stay-encrypted
	 */
	public function testUsernameTokenCanBeAddedAtSendTime(): void {
		$bare = $this->routing;
		$bare['wsse'] = null;
		$builder = $this->builder;
		$xml = $builder->caseIdentificationRequest(routing: $bare)['xml'];
		$this->assertStringNotContainsString('UsernameToken', $xml);

		$withToken = $builder->withUsernameToken(envelopeXml: $xml, wsse: ['username' => 'stuf-user', 'password' => 's3cr<t']);
		$xpath = $this->xpath($withToken);
		$this->assertSame('stuf-user', $xpath->evaluate('string(//soapenv:Header/wsse:Security/wsse:UsernameToken/wsse:Username)'));
		$this->assertSame('s3cr<t', $xpath->evaluate('string(//wsse:Password)'));
		$this->assertSame(1, (int)$xpath->evaluate('count(//soapenv:Body)'));

		$this->assertSame($xml, $builder->withUsernameToken(envelopeXml: $xml, wsse: null), 'No token, no change');
		$this->assertSame($withToken, $builder->withUsernameToken(envelopeXml: $withToken, wsse: ['username' => 'other', 'password' => 'x']), 'An envelope with a header is left alone');
	}//end testUsernameTokenCanBeAddedAtSendTime()

	/**
	 * A referentienummer is 26 Crockford-base32 characters and two are never the same.
	 *
	 * @return void
	 */
	public function testReferentienummerShapeAndUniqueness(): void {
		$seen = [];
		for ($i = 0; $i < 50; $i++) {
			$ref = $this->builder->generateReferentienummer();
			$this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/', $ref);
			$seen[$ref] = true;
		}

		$this->assertCount(50, $seen);
	}//end testReferentienummerShapeAndUniqueness()

	/**
	 * tijdstipBericht is seventeen digits.
	 *
	 * @return void
	 */
	public function testTimestampIsSeventeenDigits(): void {
		$this->assertMatchesRegularExpression('/^\d{17}$/', $this->builder->currentTimestamp());
	}//end testTimestampIsSeventeenDigits()
}//end class

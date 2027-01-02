<?php

/**
 * StUF-ZKN Service.
 *
 * Handles inbound StUF-ZKN 3.10 SOAP requests for zaak management:
 * zakLk01 (create/update) and zakLv01/zakLa01 (query).
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-06-14-stuf-adapter/tasks.md#task-8
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Util\SafeXmlParser;
use OCA\Integriq\Service\Stuf\StufNamespaces;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use Psr\Log\LoggerInterface;
use SimpleXMLElement;

/**
 * StUF-ZKN 3.10 zaak management service.
 *
 * Parses incoming zakLk01 (aanmaken/bijwerken) and zakLv01 (opvragen) SOAP
 * requests, interacts with OpenRegister for zaak persistence, and builds
 * zakLa01/Bv03/Fo03 responses via StUFXMLBuilder.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 *
 * @spec openspec/changes/archive/2026-06-14-stuf-adapter/tasks.md#task-8
 */
class StUFZKNService {

	/**
	 * ZKN register slug.
	 *
	 * @var string
	 */
	private const REGISTER_ZKN = 'zaken';

	/**
	 * ZKN zaak schema slug.
	 *
	 * @var string
	 */
	private const SCHEMA_ZAAK = 'zaak';

	/**
	 * ZKN field mapping from StUF to OpenRegister properties.
	 *
	 * @var array<string,string>
	 */
	private const ZAAK_FIELD_MAP = [
		'identificatie' => 'zaakidentificatie',
		'omschrijving' => 'omschrijving',
		'startdatum' => 'startdatum',
		'einddatum' => 'einddatum',
		'zaaktype' => 'zaaktype',
		'status' => 'status',
	];

	/**
	 * StUFZKNService constructor.
	 *
	 * @param LoggerInterface $logger PSR-3 logger.
	 * @param ORObjectService $orObjectService OpenRegister object service.
	 * @param StUFXMLBuilder $xmlBuilder StUF XML response builder.
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
		private readonly ORObjectService $orObjectService,
		private readonly StUFXMLBuilder $xmlBuilder,
	) {

	}//end __construct()

	/**
	 * Handle an inbound zakLk01 (zaak aanmaken/bijwerken) SOAP request.
	 *
	 * Parses the message, creates or updates the zaak in OpenRegister, and
	 * returns a Bv03 bevestiging or Fo03 foutmelding.
	 *
	 * @param string $soapXml The raw incoming SOAP XML string.
	 * @param array $stuurgegevens Stuurgegevens for the response.
	 *
	 * @return string The complete Bv03 or Fo03 SOAP XML response.
	 *
	 * @spec openspec/specs/stuf-adapter/spec.md
	 */
	public function handleZakLk01(string $soapXml, array $stuurgegevens): string {
		$xml = SafeXmlParser::parse(data: $soapXml);
		if ($xml === false) {
			$this->logger->warning(message: 'StUF-ZKN: malformed XML in zakLk01 request.');
			return $this->xmlBuilder->buildFo03(
				code: 'StUF046',
				omschrijving: 'Malformed XML: unable to parse SOAP request.',
				stuurgegevens: $stuurgegevens
			);
		}

		$namespaces = $xml->getNamespaces(recursive: true);
		$zknNs = $this->resolveNamespace(namespaces: $namespaces, hint: 'zkn');
		$body = $this->extractSoapBody(xml: $xml, namespaces: $namespaces);

		if ($body === null) {
			return $this->xmlBuilder->buildFo03(
				code: 'StUF046',
				omschrijving: 'Malformed XML: missing SOAP body.',
				stuurgegevens: $stuurgegevens
			);
		}

		$caseData = $this->extractCaseData(body: $body, zknNs: $zknNs);
		if (empty($caseData) === true) {
			return $this->xmlBuilder->buildFo03(
				code: 'StUF046',
				omschrijving: 'Missing required zaak data in zakLk01.',
				stuurgegevens: $stuurgegevens
			);
		}

		if (isset($caseData['zaaktype']) === false) {
			return $this->xmlBuilder->buildFo03(
				code: 'StUF050',
				omschrijving: 'Required field zaaktype is missing.',
				stuurgegevens: $stuurgegevens
			);
		}

		$caseIdentification = $this->persistCase(caseData: $caseData);

		$crossRef = $this->extractCrossRefnummer(body: $body, stufNs: $this->resolveNamespace(namespaces: $namespaces, hint: 'stuf'));
		if ($crossRef !== null) {
			$stuurgegevens['crossRefnummer'] = $crossRef;
		}

		return $this->xmlBuilder->buildBv03(caseIdentification: $caseIdentification, stuurgegevens: $stuurgegevens);
	}//end handleZakLk01()

	/**
	 * Handle an inbound zakLv01 (zaak opvragen) SOAP request.
	 *
	 * Parses the query, searches OpenRegister, and returns a zakLa01 response
	 * or Fo03 foutmelding.
	 *
	 * @param string $soapXml The raw incoming SOAP XML string.
	 * @param array $stuurgegevens Stuurgegevens for the response.
	 *
	 * @return string The complete zakLa01 or Fo03 SOAP XML response.
	 *
	 * @spec openspec/specs/stuf-adapter/spec.md
	 */
	public function handleZakLv01(string $soapXml, array $stuurgegevens): string {
		$xml = SafeXmlParser::parse(data: $soapXml);
		if ($xml === false) {
			$this->logger->warning(message: 'StUF-ZKN: malformed XML in zakLv01 request.');
			return $this->xmlBuilder->buildFo03(
				code: 'StUF046',
				omschrijving: 'Malformed XML: unable to parse SOAP request.',
				stuurgegevens: $stuurgegevens
			);
		}

		$namespaces = $xml->getNamespaces(recursive: true);
		$zknNs = $this->resolveNamespace(namespaces: $namespaces, hint: 'zkn');
		$stufNs = $this->resolveNamespace(namespaces: $namespaces, hint: 'stuf');
		$body = $this->extractSoapBody(xml: $xml, namespaces: $namespaces);

		if ($body === null) {
			return $this->xmlBuilder->buildFo03(
				code: 'StUF046',
				omschrijving: 'Malformed XML: missing SOAP body.',
				stuurgegevens: $stuurgegevens
			);
		}

		$criteria = $this->extractZakLv01Criteria(body: $body, zknNs: $zknNs, stufNs: $stufNs);
		$crossRef = $this->extractCrossRefnummer(body: $body, stufNs: $stufNs);
		if ($crossRef !== null) {
			$stuurgegevens['crossRefnummer'] = $crossRef;
		}

		$cases = $this->searchCases(criteria: $criteria);
		$mapped = array_map(callback: fn (array $case) => $this->mapCaseToStuf(case: $case), array: $cases);

		return $this->xmlBuilder->buildZakLa01(cases: $mapped, stuurgegevens: $stuurgegevens);
	}//end handleZakLv01()

	/**
	 * Extract zaak data fields from a zakLk01 body element.
	 *
	 * @param SimpleXMLElement $body The SOAP body element.
	 * @param string $zknNs The ZKN namespace URI.
	 *
	 * @return array Zaak property array for OpenRegister storage.
	 *
	 * @spec openspec/specs/stuf-adapter/spec.md
	 */
	private function extractCaseData(SimpleXMLElement $body, string $zknNs): array {
		$caseData = [];
		if ($zknNs === '') {
			return $caseData;
		}

		$zknBodyKids = $body->children($zknNs);
		if (isset($zknBodyKids->zakLk01) === false) {
			return $caseData;
		}

		$zakLk01 = $zknBodyKids->zakLk01;
		$zakLk01Kids = $zakLk01->children($zknNs);
		if (isset($zakLk01Kids->object) === false) {
			return $caseData;
		}

		$obj = $zakLk01Kids->object;
		foreach ($obj->children($zknNs) as $elName => $el) {
			if (isset(self::ZAAK_FIELD_MAP[$elName]) === true && (string)$el !== '') {
				$caseData[self::ZAAK_FIELD_MAP[$elName]] = (string)$el;
			}
		}

		return $caseData;
	}//end extractZaakData()

	/**
	 * Extract query criteria from a zakLv01 body element.
	 *
	 * @param SimpleXMLElement $body The SOAP body element.
	 * @param string $zknNs The ZKN namespace URI.
	 * @param string $stufNs The StUF namespace URI (reserved for future multi-namespace criteria).
	 *
	 * @return array Associative array of OpenRegister filter criteria.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @spec openspec/specs/stuf-adapter/spec.md
	 */
	private function extractZakLv01Criteria(SimpleXMLElement $body, string $zknNs, string $stufNs): array {
		$criteria = [];
		if ($zknNs === '') {
			return $criteria;
		}

		$zknBodyKids = $body->children($zknNs);
		if (isset($zknBodyKids->zakLv01) === false) {
			return $criteria;
		}

		$zakLv01 = $zknBodyKids->zakLv01;
		$zakLv01Kids = $zakLv01->children($zknNs);
		if (isset($zakLv01Kids->gelijk) === false) {
			return $criteria;
		}

		$gelijk = $zakLv01Kids->gelijk;
		foreach ($gelijk->children($zknNs) as $elName => $el) {
			if (isset(self::ZAAK_FIELD_MAP[$elName]) === true && (string)$el !== '') {
				$criteria[self::ZAAK_FIELD_MAP[$elName]] = (string)$el;
			}
		}

		return $criteria;
	}//end extractZakLv01Criteria()

	/**
	 * Map an OpenRegister zaak array to StUF-ZKN field names for XML building.
	 *
	 * @param array $case The OpenRegister zaak property array.
	 *
	 * @return array StUF field name to value pairs.
	 *
	 * @spec openspec/specs/stuf-adapter/spec.md
	 */
	private function mapCaseToStuf(array $case): array {
		$stufData = [];
		foreach (array_values(self::ZAAK_FIELD_MAP) as $registerField) {
			if (isset($case[$registerField]) === true) {
				$stufData[$registerField] = $case[$registerField];
			}
		}

		return $stufData;
	}//end mapZaakToStuf()

	/**
	 * Persist a zaak in OpenRegister (create or update).
	 *
	 * Checks for an existing zaak by zaakidentificatie and updates it, or creates a new one.
	 *
	 * @param array $caseData The zaak data to persist.
	 *
	 * @return string The zaakidentificatie of the persisted zaak.
	 *
	 * @spec openspec/specs/stuf-adapter/spec.md
	 */
	private function persistCase(array $caseData): string {
		$identification = $caseData['zaakidentificatie'] ?? '';

		if ($identification !== '') {
			$existing = $this->orObjectService->findAll(
				config: [
					'filters' => [
						'register' => self::REGISTER_ZKN,
						'schema' => self::SCHEMA_ZAAK,
						'zaakidentificatie' => $identification,
					],
				]
			);

			$results = $existing['results'] ?? [];
			if (empty($results) === false) {
				$merged = array_merge($this->objectData(stored: $results[0]), $caseData);
				$this->orObjectService->saveObject(
					object: $merged,
					options: RegisterSave::options(register: self::REGISTER_ZKN, schema: self::SCHEMA_ZAAK)
				);
				return $identification;
			}
		}//end if

		$saved = $this->orObjectService->saveObject(
			object: $caseData,
			options: RegisterSave::options(register: self::REGISTER_ZKN, schema: self::SCHEMA_ZAAK)
		);
		$savedData = $this->objectData(stored: $saved);

		return (string)($savedData['zaakidentificatie'] ?? $identification);
	}//end persistZaak()

	/**
	 * The data of an object the register returned, whether it came back as an array or as an entity.
	 *
	 * @param array|object $stored The stored object.
	 *
	 * @return array The object's data.
	 *
	 * @spec openspec/specs/stuf-adapter/spec.md
	 */
	private function objectData(array|object $stored): array {
		if (is_array($stored) === true) {
			return $stored;
		}

		return $stored->getObject();
	}//end objectData()

	/**
	 * Search OpenRegister ZKN for zaken matching the given criteria.
	 *
	 * @param array $criteria Filter criteria (field => value pairs).
	 *
	 * @return array Array of zaak property arrays.
	 *
	 * @spec openspec/specs/stuf-adapter/spec.md
	 */
	private function searchCases(array $criteria): array {
		$filters = array_merge(
			[
				'register' => self::REGISTER_ZKN,
				'schema' => self::SCHEMA_ZAAK,
			],
			$criteria
		);

		$result = $this->orObjectService->findAll(config: ['filters' => $filters]);
		return $result['results'] ?? [];
	}//end searchZaken()

	/**
	 * Extract the referentienummer from stuurgegevens for use as crossRefnummer.
	 *
	 * Searches every body child in any namespace (a standard ZKN:zakLk01
	 * carries ZKN:stuurgegevens), and reads StUF:referentienummer by the
	 * StUF 03.01 namespace URI itself: the hint lookup for 'stuf' also matches
	 * the sector URIs (http://www.egem.nl/StUF/sector/...), so it can return
	 * the ZKN namespace when that one is declared first.
	 *
	 * @param SimpleXMLElement $body   The SOAP body element.
	 * @param string           $stufNs The StUF namespace URI resolved from the message ('' when none).
	 *
	 * @return string|null The referentienummer, or null if not present.
	 *
	 * @spec openspec/specs/stuf-adapter/spec.md
	 */
	private function extractCrossRefnummer(SimpleXMLElement $body, string $stufNs): ?string {
		if ($stufNs === '') {
			return null;
		}

		$path = '*/*[local-name()="stuurgegevens"]/*[local-name()="referentienummer" and namespace-uri()="' . StUFXMLBuilder::NS_STUF . '"]';
		$found = $body->xpath($path);
		if (is_array($found) === false) {
			return null;
		}

		foreach ($found as $referentienummer) {
			if ((string)$referentienummer !== '') {
				return (string)$referentienummer;
			}
		}

		return null;
	}//end extractCrossRefnummer()

	/**
	 * Extract the SOAP Body element from a parsed SOAP Envelope.
	 *
	 * @param SimpleXMLElement $xml The parsed SOAP envelope.
	 * @param array $namespaces The namespace map.
	 *
	 * @return SimpleXMLElement|null The SOAP body element, or null if not found.
	 *
	 * @spec openspec/changes/archive/2026-06-14-stuf-adapter/tasks.md#task-8
	 */
	private function extractSoapBody(SimpleXMLElement $xml, array $namespaces): ?SimpleXMLElement {
		$soapNs = $this->resolveNamespace(namespaces: $namespaces, hint: 'soap');
		if ($soapNs !== '') {
			$soapKids = $xml->children($soapNs);
			// phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps -- SOAP XML element.
			if (isset($soapKids->{'Body'}) === true) {
				// phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps -- SOAP XML element.
				return $soapKids->{'Body'};
			}
		}

		$candidates = [
			'http://schemas.xmlsoap.org/soap/envelope/',
			'http://www.w3.org/2003/05/soap-envelope',
		];
		foreach ($candidates as $ns) {
			$kids = $xml->children($ns);
			// phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps -- SOAP XML element.
			if (isset($kids->{'Body'}) === true) {
				// phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps -- SOAP XML element.
				return $kids->{'Body'};
			}
		}

		return null;
	}//end extractSoapBody()

	/**
	 * Resolve a namespace URI from the namespace map by hint.
	 *
	 * @param array $namespaces The namespace map (prefix => URI).
	 * @param string $hint Lowercase hint string (e.g. 'zkn', 'stuf', 'soap').
	 *
	 * @return string The namespace URI, or empty string if not found.
	 *
	 * @spec openspec/changes/archive/2026-06-14-stuf-adapter/tasks.md#task-8
	 */
	private function resolveNamespace(array $namespaces, string $hint): string {
		return StufNamespaces::byHint(namespaces: $namespaces, hint: $hint);
	}//end resolveNamespace()
}//end class

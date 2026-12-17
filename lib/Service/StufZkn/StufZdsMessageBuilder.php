<?php

/**
 * Integriq StUF-ZDS Case Message Builder.
 *
 * Builds the outbound StUF-ZKN 0310 case messages a ZDS client sends to a
 * legacy case system: zakLk01 (creeerZaak, updateZaak, actualiseerZaakstatus),
 * zakLv01 (geefZaakdetails), genereerZaakIdentificatie_Di02 and a vrij
 * bericht from a template the source registers. Every message is a complete
 * SOAP envelope, with a WS-Security UsernameToken header when the source
 * names one.
 *
 * Ported from dossiq's StufMessageBuilder (outbound half). The caller hands
 * in what the case system needs to know, including the zaaktype omschrijving:
 * which case type maps to which zaaktype is the calling app's configuration,
 * not this builder's.
 *
 * @category Service
 * @package  OCA\Integriq\Service\StufZkn
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-case-message-construction
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\StufZkn;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Integriq\Exception\StufZknTranslationException;

/**
 * Renders StUF-ZDS case envelopes.
 *
 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-case-message-construction
 */
class StufZdsMessageBuilder {

	/**
	 * StUF-BG namespace (betrokkene BSN elements).
	 *
	 * @var string
	 */
	public const NS_BG = 'http://www.egem.nl/StUF/sector/bg/0310';

	/**
	 * WS-Security extension namespace.
	 *
	 * @var string
	 */
	public const NS_WSSE = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-secext-1.0.xsd';

	/**
	 * Default ceiling of the inline documents, before base64 (25 MiB).
	 *
	 * @var int
	 */
	public const PAYLOAD_LIMIT_BYTES = (25 * 1024 * 1024);

	/**
	 * The zone tijdstipBericht is written in: Dutch case systems read local time.
	 *
	 * @var string
	 */
	private const ZONE = 'Europe/Amsterdam';

	/**
	 * The fields an updateZaak may change, in ZDS 1.2 element order, field name to the path below the zaak object.
	 *
	 * @var array<string,string[]>
	 */
	private const UPDATABLE_FIELDS = [
		'omschrijving' => ['omschrijving'],
		'resultaattoelichting' => ['resultaat', 'toelichting'],
		'einddatum' => ['einddatum'],
	];

	/**
	 * The XML Schema instance namespace, declared where an element is sent empty.
	 *
	 * @var string
	 */
	private const NS_XSI = 'http://www.w3.org/2001/XMLSchema-instance';

	/**
	 * Build a zakLk01 creeerZaak.
	 *
	 * The shape is the one StUF-ZKN 3.10 defines and integriq's own provider side
	 * reads ({@see StufProviderOperationMapper::caseOperation()}): the mutatiesoort
	 * in `parameters`, the zaaktype under `isVan/gerelateerde` and each person under
	 * `<role>/gerelateerde/natuurlijkPersoon`, or a company by KvK number under
	 * `<role>/gerelateerde/nietNatuurlijkPersoon`.
	 *
	 * @param array       $case                 The case: omschrijving, startdatum, betrokkenen[] (bsn or kvk, role), documenten[] (name, mime, bytes).
	 * @param string      $zaaktypeOmschrijving The zaaktype the calling app maps the case type to.
	 * @param array       $routing              Zender, ontvanger and optional wsse (see routing()).
	 * @param string|null $caseIdentification   A pre-allocated zaak identificatie, or null.
	 * @param array       $opts                 includeDocuments (bool), payloadLimitBytes (int).
	 *
	 * @return array{referentienummer:string,xml:string}
	 *
	 * @throws StufZknTranslationException When no zaaktype is given or the documents exceed the ceiling.
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-case-message-construction
	 */
	public function caseCreation(
		array $case,
		string $zaaktypeOmschrijving,
		array $routing,
		?string $caseIdentification=null,
		array $opts=[],
	): array {
		if (trim($zaaktypeOmschrijving) === '') {
			throw new StufZknTranslationException(message: 'No zaaktype for this case: the calling app maps its case type to a zaaktype omschrijving.');
		}

		$documentXml     = $this->documentsXml(case: $case, opts: $opts);
		$referenceNumber = $this->generateReferentienummer();
		$head            = new ZdsMessageHead(messageCode: 'Lk01', entityType: 'ZAK', role: 'creeerZaak', referenceNumber: $referenceNumber);
		$object          = $this->identificationXml(caseIdentification: $caseIdentification)
			. $this->caseFieldsXml(case: $case, zaaktypeOmschrijving: $zaaktypeOmschrijving) . $documentXml;

		$body = '<zkn:zakLk01>' . $this->stuurgegevens(head: $head, routing: $routing)
			. '<zkn:parameters><stuf:mutatiesoort>T</stuf:mutatiesoort><stuf:indicatorOvername>V</stuf:indicatorOvername></zkn:parameters>'
			. '<zkn:object stuf:entiteittype="ZAK" stuf:verwerkingssoort="T">' . $object . '</zkn:object></zkn:zakLk01>';

		return ['referentienummer' => $referenceNumber, 'xml' => $this->envelope(bodyXml: $body, routing: $routing)];
	}//end caseCreation()

	/**
	 * The zkn:identificatie of a pre-allocated zaak identificatie, or '' when there is none.
	 *
	 * @param string|null $caseIdentification The pre-allocated identificatie, or null.
	 *
	 * @return string The XML.
	 */
	private function identificationXml(?string $caseIdentification): string {
		if ($caseIdentification === null || $caseIdentification === '') {
			return '';
		}

		return $this->element(name: 'zkn:identificatie', value: $caseIdentification);
	}//end identificationXml()

	/**
	 * The case's omschrijving, startdatum, zaaktype and betrokkenen.
	 *
	 * @param array  $case                 The case: omschrijving, startdatum, betrokkenen[] (bsn, role).
	 * @param string $zaaktypeOmschrijving The zaaktype omschrijving.
	 *
	 * @return string The XML.
	 */
	private function caseFieldsXml(array $case, string $zaaktypeOmschrijving): string {
		$xml = $this->element(name: 'zkn:omschrijving', value: (string)($case['omschrijving'] ?? ''))
			. $this->element(name: 'zkn:startdatum', value: (string)($case['startdatum'] ?? ''))
			. '<zkn:isVan stuf:entiteittype="ZAKZKT"><zkn:gerelateerde stuf:entiteittype="ZKT">'
			. $this->element(name: 'zkn:omschrijving', value: $zaaktypeOmschrijving)
			. '</zkn:gerelateerde></zkn:isVan>';

		return $xml . implode(
			'',
			array_map(
				function ($party): string {
					$role = $this->escape(value: (string)($party['role'] ?? 'heeftAlsInitiator'));

					return '<zkn:' . $role . '><zkn:gerelateerde>' . $this->partyXml(party: (array)$party)
						. '</zkn:gerelateerde></zkn:' . $role . '>';
				},
				(array)($case['betrokkenen'] ?? [])
			)
		);
	}//end caseFieldsXml()

	/**
	 * One betrokkene: a niet-natuurlijk persoon by KvK number, else a natuurlijk persoon by BSN.
	 *
	 * A KvK number goes in `bg:inn.nnpId` of a `zkn:nietNatuurlijkPersoon`
	 * (NNP), the element Open Formulieren's StUF-ZDS plugin sends a KvK
	 * initiator in against the case systems it is used with.
	 *
	 * @param array $party The betrokkene: kvk, or bsn.
	 *
	 * @return string The XML.
	 *
	 * @spec openspec/specs/submission-registration/spec.md#requirement-an-app-registers-a-submission-through-one-typed-command-req-sreg-002
	 */
	private function partyXml(array $party): string {
		$kvk = trim((string)($party['kvk'] ?? ''));
		if ($kvk !== '') {
			return '<zkn:nietNatuurlijkPersoon stuf:entiteittype="NNP">'
				. $this->element(name: 'bg:inn.nnpId', value: $kvk)
				. '</zkn:nietNatuurlijkPersoon>';
		}

		return '<zkn:natuurlijkPersoon stuf:entiteittype="NPS">'
			. $this->element(name: 'bg:inp.bsn', value: (string)($party['bsn'] ?? ''))
			. '</zkn:natuurlijkPersoon>';
	}//end partyXml()

	/**
	 * The case's documents as zkn:heeftRelevant, when the options include them.
	 *
	 * @param array $case The case: documenten[] (name, mime, bytes).
	 * @param array $opts includeDocuments (bool), payloadLimitBytes (int).
	 *
	 * @return string The XML, '' when documents are not included.
	 *
	 * @throws StufZknTranslationException When the documents exceed the ceiling.
	 */
	private function documentsXml(array $case, array $opts): string {
		if ((bool)($opts['includeDocuments'] ?? false) === false) {
			return '';
		}

		$documents = $this->encodeDocuments(
			documents: (array)($case['documenten'] ?? []),
			limitBytes: (int)($opts['payloadLimitBytes'] ?? self::PAYLOAD_LIMIT_BYTES)
		);

		return implode(
			'',
			array_map(
				fn (array $document): string => '<zkn:heeftRelevant><zkn:gerelateerde stuf:entiteittype="EDC">'
					. $this->element(name: 'stuf:bestandsnaam', value: $document['name'])
					. $this->element(name: 'stuf:formaat', value: $document['mime'])
					. '<stuf:bestandsinhoud>' . $document['base64'] . '</stuf:bestandsinhoud>'
					. '</zkn:gerelateerde></zkn:heeftRelevant>',
				$documents
			)
		);
	}//end documentsXml()

	/**
	 * Build an updateZaak_ZakLk01 (ZDS 1.2): the old and the new state of the fields that change.
	 *
	 * ZDS 1.2 has no zakLk02. An update is a zakLk01 with mutatiesoort `W` and
	 * exactly two objects: the first holds the old values, the second the new
	 * ones. A field given in $changes with a non-null value is written in both;
	 * a field the case system held no value for is written empty
	 * (`xsi:nil`, `StUF:noValue="geenWaarde"`) in the old object.
	 *
	 * @param string $caseIdentification The zaak identificatie in the case system.
	 * @param array  $changes            The new values (omschrijving, einddatum, resultaattoelichting).
	 * @param array  $previous           The old values of the same fields, as the case system holds them.
	 * @param array  $routing            Zender, ontvanger and optional wsse.
	 *
	 * @return array{referentienummer:string,xml:string}
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-case-message-construction
	 */
	public function caseUpdate(string $caseIdentification, array $changes, array $previous, array $routing): array {
		$referenceNumber = $this->generateReferentienummer();

		$changed = array_intersect_key(self::UPDATABLE_FIELDS, array_filter($changes, static fn ($value): bool => $value !== null));
		$fields  = array_keys($changed);
		$old     = implode(
			'',
			array_map(
				fn ($path, $field): string => $this->pathXml(path: $path, value: self::text(value: $previous[$field] ?? null)),
				$changed,
				$fields
			)
		);
		$new     = implode(
			'',
			array_map(fn ($path, $field): string => $this->pathXml(path: $path, value: (string)$changes[$field]), $changed, $fields)
		);

		$head = new ZdsMessageHead(messageCode: 'Lk01', entityType: 'ZAK', role: 'updateZaak', referenceNumber: $referenceNumber);
		$body = '<zkn:zakLk01>' . $this->stuurgegevens(head: $head, routing: $routing)
			. '<zkn:parameters><stuf:mutatiesoort>W</stuf:mutatiesoort><stuf:indicatorOvername>V</stuf:indicatorOvername></zkn:parameters>'
			. $this->updateObjects(caseIdentification: $caseIdentification, old: $old, new: $new)
			. '</zkn:zakLk01>';

		return ['referentienummer' => $referenceNumber, 'xml' => $this->envelope(bodyXml: $body, routing: $routing)];
	}//end caseUpdate()

	/**
	 * Build an actualiseerZaakstatus_ZakLk01 (ZDS 1.2): give a zaak a new status.
	 *
	 * Mutatiesoort `W` with the old/new object pair ZDS requires: the old object
	 * names the zaak, the new one adds the status as a `heeft` relation
	 * (ZAKSTT, verwerkingssoort `T`) to the statustype the case system knows.
	 *
	 * @param string $caseIdentification The zaak identificatie in the case system.
	 * @param array  $status             volgnummer, code, omschrijving (the statustype), datumStatusGezet (yyyymmddhhmmss or yyyymmdd), toelichting.
	 * @param array  $routing            Zender, ontvanger and optional wsse.
	 *
	 * @return array{referentienummer:string,xml:string}
	 *
	 * @throws StufZknTranslationException When the status names no statustype or no datumStatusGezet.
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-case-message-construction
	 */
	public function caseStatusUpdate(string $caseIdentification, array $status, array $routing): array {
		$volgnummer   = self::text(value: $status['volgnummer'] ?? null);
		$code         = self::text(value: $status['code'] ?? null);
		$omschrijving = self::text(value: $status['omschrijving'] ?? null);
		$setAt        = self::text(value: $status['datumStatusGezet'] ?? null);
		if (($volgnummer === '' && $code === '' && $omschrijving === '') || $setAt === '') {
			throw new StufZknTranslationException(
				message: 'actualiseerZaakstatus needs a statustype (volgnummer, code or omschrijving) and a datumStatusGezet.'
			);
		}

		$named      = array_filter(
			['volgnummer' => $volgnummer, 'code' => $code, 'omschrijving' => $omschrijving],
			static fn (string $value): bool => $value !== ''
		);
		$statusType = implode(
			'',
			array_map(fn ($value, $name): string => $this->element(name: 'zkn:' . $name, value: $value), $named, array_keys($named))
		);

		$explanation = self::text(value: $status['toelichting'] ?? null);
		$relation    = '<zkn:heeft stuf:entiteittype="ZAKSTT" stuf:verwerkingssoort="T">'
			. '<zkn:gerelateerde stuf:entiteittype="STT" stuf:verwerkingssoort="I">' . $statusType . '</zkn:gerelateerde>';
		if ($explanation !== '') {
			$relation .= $this->element(name: 'zkn:toelichting', value: $explanation);
		}

		$relation .= $this->element(name: 'zkn:datumStatusGezet', value: $setAt) . '</zkn:heeft>';

		$referenceNumber = $this->generateReferentienummer();
		$head            = new ZdsMessageHead(messageCode: 'Lk01', entityType: 'ZAK', role: 'actualiseerZaakstatus', referenceNumber: $referenceNumber);
		$body            = '<zkn:zakLk01>' . $this->stuurgegevens(head: $head, routing: $routing)
			. '<zkn:parameters><stuf:mutatiesoort>W</stuf:mutatiesoort><stuf:indicatorOvername>V</stuf:indicatorOvername></zkn:parameters>'
			. $this->updateObjects(caseIdentification: $caseIdentification, old: '', new: $relation)
			. '</zkn:zakLk01>';

		return ['referentienummer' => $referenceNumber, 'xml' => $this->envelope(bodyXml: $body, routing: $routing)];
	}//end caseStatusUpdate()

	/**
	 * The old/new object pair of a W kennisgeving, each naming the zaak.
	 *
	 * @param string $caseIdentification The zaak identificatie.
	 * @param string $old                The old object's fields (XML).
	 * @param string $new                The new object's fields (XML).
	 *
	 * @return string The XML.
	 */
	private function updateObjects(string $caseIdentification, string $old, string $new): string {
		$open = '<zkn:object stuf:entiteittype="ZAK" stuf:verwerkingssoort="W">'
			. $this->element(name: 'zkn:identificatie', value: $caseIdentification);

		return $open . $old . '</zkn:object>' . $open . $new . '</zkn:object>';
	}//end updateObjects()

	/**
	 * One field below the zaak object at its path; an empty value is written as an explicit no-value.
	 *
	 * @param string[] $path  The local names from the object down to the field.
	 * @param string   $value The value, '' for none.
	 *
	 * @return string The XML.
	 */
	private function pathXml(array $path, string $value): string {
		$leaf = 'zkn:' . $this->escape(value: (string)array_pop($path));
		$xml  = $this->element(name: $leaf, value: $value);
		if ($value === '') {
			$xml = '<' . $leaf . ' xmlns:xsi="' . self::NS_XSI . '" xsi:nil="true" stuf:noValue="geenWaarde"/>';
		}

		return array_reduce(
			array_reverse($path),
			function (string $inner, $group): string {
				$tag = 'zkn:' . $this->escape(value: $group);

				return '<' . $tag . '>' . $inner . '</' . $tag . '>';
			},
			$xml
		);
	}//end pathXml()

	/**
	 * A scalar as trimmed text, '' for null, arrays and objects.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string The text.
	 */
	private static function text(mixed $value): string {
		if (is_scalar($value) === false) {
			return '';
		}

		return trim((string)$value);
	}//end text()

	/**
	 * Build a zakLv01 geefZaakdetails question.
	 *
	 * @param string   $caseIdentification The zaak identificatie.
	 * @param array    $routing            Zender, ontvanger and optional wsse.
	 * @param string[] $wantedElements     The zkn elements to ask for (the scope).
	 *
	 * @return array{referentienummer:string,xml:string}
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-case-message-construction
	 */
	public function caseDetailsQuery(string $caseIdentification, array $routing, array $wantedElements=[]): array {
		$referenceNumber = $this->generateReferentienummer();

		$scope = '';
		foreach ($wantedElements as $element) {
			$scope .= '<zkn:' . $this->escape(value: (string)$element) . ' />';
		}

		$head = new ZdsMessageHead(messageCode: 'Lv01', entityType: 'ZAK', role: 'geefZaakdetails', referenceNumber: $referenceNumber);
		$body = '<zkn:zakLv01>'
			. $this->stuurgegevens(head: $head, routing: $routing)
			. '<zkn:gelijk stuf:entiteittype="ZAK">' . $this->element(name: 'zkn:identificatie', value: $caseIdentification) . '</zkn:gelijk>'
			. '<zkn:scope><zkn:object stuf:entiteittype="ZAK">' . $scope . '</zkn:object></zkn:scope>'
			. '</zkn:zakLv01>';

		return ['referentienummer' => $referenceNumber, 'xml' => $this->envelope(bodyXml: $body, routing: $routing)];
	}//end caseDetailsQuery()

	/**
	 * Build a genereerZaakIdentificatie_Di02 (ZDS 1.2): ask the case system for a zaak identificatie.
	 *
	 * @param array $routing Zender, ontvanger and optional wsse.
	 *
	 * @return array{referentienummer:string,xml:string}
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-case-message-construction
	 */
	public function caseIdentificationRequest(array $routing): array {
		$referenceNumber = $this->generateReferentienummer();

		$body = '<zkn:genereerZaakIdentificatie_Di02>'
			. $this->stuurgegevens(
				head: new ZdsMessageHead(messageCode: 'Di02', entityType: '', role: 'genereerZaakIdentificatie', referenceNumber: $referenceNumber),
				routing: $routing
			)
			. '</zkn:genereerZaakIdentificatie_Di02>';

		return ['referentienummer' => $referenceNumber, 'xml' => $this->envelope(bodyXml: $body, routing: $routing)];
	}//end caseIdentificationRequest()

	/**
	 * Build a vrij bericht from a template the source registers.
	 *
	 * @param array $template The template: name, verplichteVelden[].
	 * @param array $payload  The values, one element per key.
	 * @param array $routing  Zender, ontvanger and optional wsse.
	 *
	 * @return array{referentienummer:string,xml:string}
	 *
	 * @throws StufZknTranslationException When the payload misses a required field.
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-case-message-construction
	 */
	public function freeMessage(array $template, array $payload, array $routing): array {
		$name = (string)($template['name'] ?? '');
		foreach ((array)($template['verplichteVelden'] ?? []) as $required) {
			if (array_key_exists((string)$required, $payload) === false) {
				throw new StufZknTranslationException(message: sprintf('vrijBericht "%s" misses the required field "%s".', $name, (string)$required));
			}
		}

		$referenceNumber = $this->generateReferentienummer();

		$values = '';
		foreach ($payload as $field => $value) {
			$values .= $this->element(name: 'zkn:' . (string)$field, value: (string)$value);
		}

		$head = new ZdsMessageHead(messageCode: 'Du01', entityType: 'ZAK', role: $name, referenceNumber: $referenceNumber);
		$tag  = 'zkn:' . $this->escape(value: $name) . '_Du01';
		$body = '<' . $tag . '>'
			. $this->stuurgegevens(head: $head, routing: $routing)
			. '<zkn:parameters>' . $values . '</zkn:parameters>'
			. '</' . $tag . '>';

		return ['referentienummer' => $referenceNumber, 'xml' => $this->envelope(bodyXml: $body, routing: $routing)];
	}//end freeMessage()

	/**
	 * Read the routing of a StUF-ZKN source: zender, ontvanger and the WS-Security user.
	 *
	 * @param array                                     $source The source object.
	 * @param array{username:string,password:string}|null $wsse The resolved UsernameToken, or null.
	 *
	 * @return array{zender:array{organisatie:string,applicatie:string},ontvanger:array{organisatie:string,applicatie:string,gebruiker:string},wsse:array{username:string,password:string}|null}
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-case-message-construction
	 */
	public function routing(array $source, ?array $wsse): array {
		$configuration = (array)($source['configuration'] ?? []);

		return [
			'zender' => [
				'organisatie' => trim((string)($configuration['organisatie'] ?? '')),
				'applicatie' => trim((string)($configuration['applicatie'] ?? 'integriq')),
			],
			'ontvanger' => [
				'organisatie' => trim((string)($source['ontvangerOrganisatie'] ?? ($configuration['ontvangerOrganisatie'] ?? ''))),
				'applicatie' => trim((string)($source['ontvangerApplicatie'] ?? ($configuration['ontvangerApplicatie'] ?? ''))),
				'gebruiker' => trim((string)($configuration['ontvangerGebruiker'] ?? '')),
			],
			'wsse' => $wsse,
		];
	}//end routing()

	/**
	 * A fresh referentienummer: 26 Crockford-base32 characters, time first (ULID shape).
	 *
	 * @return string The referentienummer.
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-case-message-construction
	 */
	public function generateReferentienummer(): string {
		$alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
		$timeMs   = (int)round(microtime(true) * 1000);
		$timePart = '';
		for ($i = 0; $i < 10; $i++) {
			$timePart = $alphabet[($timeMs & 0x1F)] . $timePart;
			$timeMs   = ($timeMs >> 5);
		}

		$randomPart = '';
		for ($i = 0; $i < 16; $i++) {
			$randomPart .= $alphabet[random_int(0, 31)];
		}

		return $timePart . $randomPart;
	}//end generateReferentienummer()

	/**
	 * The current tijdstipBericht: yyyyMMddHHmmssSSS, Dutch local time.
	 *
	 * @return string The timestamp.
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-case-message-construction
	 */
	public function currentTimestamp(): string {
		$now = new DateTimeImmutable('now', new DateTimeZone(self::ZONE));
		return $now->format('YmdHis') . substr($now->format('u'), 0, 3);
	}//end currentTimestamp()

	/**
	 * Base64 the documents after checking their total size before encoding.
	 *
	 * @param array $documents  The documents (name, mime, bytes).
	 * @param int   $limitBytes The ceiling.
	 *
	 * @return array<int,array{name:string,mime:string,base64:string}>
	 *
	 * @throws StufZknTranslationException When the total exceeds the ceiling.
	 */
	private function encodeDocuments(array $documents, int $limitBytes): array {
		$total   = 0;
		$encoded = [];
		foreach ($documents as $document) {
			$bytes  = (string)($document['bytes'] ?? '');
			$total += strlen($bytes);
			if ($total > $limitBytes) {
				throw new StufZknTranslationException(
					message: sprintf('The documents are %d bytes before base64, over the limit of %d bytes.', $total, $limitBytes)
				);
			}

			$encoded[] = [
				'name' => (string)($document['name'] ?? 'document'),
				'mime' => (string)($document['mime'] ?? 'application/octet-stream'),
				'base64' => base64_encode($bytes),
			];
		}

		return $encoded;
	}//end encodeDocuments()

	/**
	 * The stuurgegevens block.
	 *
	 * @param ZdsMessageHead $head    The berichtcode, entiteittype, functie and referentienummer.
	 * @param array          $routing Zender and ontvanger.
	 *
	 * @return string The XML.
	 */
	private function stuurgegevens(ZdsMessageHead $head, array $routing): string {
		$entity = '';
		if ($head->entityType !== '') {
			$entity = $this->element(name: 'stuf:entiteittype', value: $head->entityType);
		}

		return '<zkn:stuurgegevens>'
			. $this->element(name: 'stuf:berichtcode', value: $head->messageCode)
			. $this->routingXml(routing: $routing)
			. $this->element(name: 'stuf:referentienummer', value: $head->referenceNumber)
			. $this->element(name: 'stuf:tijdstipBericht', value: $this->currentTimestamp())
			. $entity
			. $this->element(name: 'stuf:functie', value: $head->role)
			. '</zkn:stuurgegevens>';
	}//end stuurgegevens()

	/**
	 * The zender and ontvanger of the stuurgegevens.
	 *
	 * @param array $routing Zender and ontvanger.
	 *
	 * @return string The XML.
	 */
	private function routingXml(array $routing): string {
		$zender    = (array)($routing['zender'] ?? []);
		$ontvanger = (array)($routing['ontvanger'] ?? []);

		return '<stuf:zender>'
			. $this->element(name: 'stuf:organisatie', value: (string)($zender['organisatie'] ?? ''))
			. $this->element(name: 'stuf:applicatie', value: (string)($zender['applicatie'] ?? ''))
			. '</stuf:zender>'
			. '<stuf:ontvanger>'
			. $this->element(name: 'stuf:organisatie', value: (string)($ontvanger['organisatie'] ?? ''))
			. $this->element(name: 'stuf:applicatie', value: (string)($ontvanger['applicatie'] ?? ''))
			. $this->element(name: 'stuf:gebruiker', value: (string)($ontvanger['gebruiker'] ?? ''))
			. '</stuf:ontvanger>';
	}//end routingXml()

	/**
	 * Wrap a body in a SOAP envelope, with a WS-Security header when the routing names a user.
	 *
	 * @param string $bodyXml The body.
	 * @param array  $routing The routing (wsse).
	 *
	 * @return string The envelope.
	 */
	private function envelope(string $bodyXml, array $routing): string {
		$header = $this->securityHeader(wsse: ($routing['wsse'] ?? null));

		return '<?xml version="1.0" encoding="UTF-8"?>'
			. '<soapenv:Envelope'
			. ' xmlns:soapenv="' . StufZknNamespaces::SOAP . '"'
			. ' xmlns:stuf="' . StufZknNamespaces::STUF . '"'
			. ' xmlns:zkn="' . StufZknNamespaces::ZKN . '"'
			. ' xmlns:bg="' . self::NS_BG . '"'
			. ' xmlns:wsse="' . self::NS_WSSE . '">'
			. $header
			. '<soapenv:Body>' . $bodyXml . '</soapenv:Body>'
			. '</soapenv:Envelope>';
	}//end envelope()

	/**
	 * The WS-Security header of a UsernameToken, or '' when there is none.
	 *
	 * @param array|null $wsse The resolved UsernameToken (username, password), or null.
	 *
	 * @return string The `soapenv:Header` element, or ''.
	 */
	private function securityHeader(?array $wsse): string {
		if (is_array($wsse) === false || (string)($wsse['username'] ?? '') === '') {
			return '';
		}

		return '<soapenv:Header><wsse:Security><wsse:UsernameToken>'
			. $this->element(name: 'wsse:Username', value: (string)$wsse['username'])
			. $this->element(name: 'wsse:Password', value: (string)($wsse['password'] ?? ''))
			. '</wsse:UsernameToken></wsse:Security></soapenv:Header>';
	}//end securityHeader()

	/**
	 * Add the WS-Security UsernameToken to an envelope built without one.
	 *
	 * The envelope a retry resends is persisted on the `stuf_message` row, so
	 * it is built WITHOUT credentials; the token is added here, at send time,
	 * from the source's decrypted password (REQ credentials stay encrypted).
	 *
	 * @param string     $envelopeXml The envelope, without a Security header.
	 * @param array|null $wsse        The resolved UsernameToken, or null for none.
	 *
	 * @return string The envelope with the header, or unchanged when there is no token.
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-credentials-stay-encrypted
	 */
	public function withUsernameToken(string $envelopeXml, ?array $wsse): string {
		$header = $this->securityHeader(wsse: $wsse);
		$body   = strpos($envelopeXml, '<soapenv:Body>');
		if ($header === '' || $body === false || strpos($envelopeXml, '<soapenv:Header>') !== false) {
			return $envelopeXml;
		}

		return (substr($envelopeXml, 0, $body) . $header . substr($envelopeXml, $body));
	}//end withUsernameToken()

	/**
	 * One element with escaped text.
	 *
	 * @param string $name  The qualified element name.
	 * @param string $value The text.
	 *
	 * @return string The XML.
	 */
	private function element(string $name, string $value): string {
		$tag = $this->escape(value: $name);
		return '<' . $tag . '>' . $this->escape(value: $value) . '</' . $tag . '>';
	}//end element()

	/**
	 * XML-escape a value.
	 *
	 * @param string $value The value.
	 *
	 * @return string The escaped value.
	 */
	private function escape(string $value): string {
		return htmlspecialchars($value, (ENT_XML1 | ENT_QUOTES), 'UTF-8');
	}//end escape()
}//end class

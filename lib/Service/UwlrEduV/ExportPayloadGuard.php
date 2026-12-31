<?php

/**
 * Integriq UWLR/Edu-V export payload guard.
 *
 * The two literal-leak checks every UWLR/Edu-V envelope translator
 * (Basispoort sync, Entree content sync, Edu-V export, UWLR export) runs:
 * every required payload field is present before the envelope is built,
 * and no unresolved template marker survives in the rendered XML. Both
 * refuse with UwlrEduVTranslationException, naming the envelope kind.
 *
 * @category Service
 * @package  OCA\Integriq\Service\UwlrEduV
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
 * @spec openspec/specs/uwlr-eduv-adapter/spec.md#requirement-req-004-basispoort-sync-translation-with-sso-hand-off
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\UwlrEduV;

use OCA\Integriq\Exception\UwlrEduVTranslationException;
use OCA\Integriq\Service\Stuf\ExportEnvelope;
use OCA\Integriq\Service\Stuf\RequiredPayloadFields;
use OCA\Integriq\Service\Stuf\StufLiteralLeakGuard;

/**
 * Refuses an export payload or rendered envelope that would leak unresolved data.
 *
 * @spec openspec/specs/uwlr-eduv-adapter/spec.md#requirement-req-004-basispoort-sync-translation-with-sso-hand-off
 */
final class ExportPayloadGuard {

	/**
	 * Constructor.
	 *
	 * @param StufLiteralLeakGuard $leakGuard     Shared literal-leak scan.
	 * @param string               $envelopeLabel The envelope kind with its article, as refusals name it (`a Basispoort sync`).
	 */
	public function __construct(
		private readonly StufLiteralLeakGuard $leakGuard,
		private readonly string $envelopeLabel,
	) {

	}//end __construct()

	/**
	 * Refuse an empty kenmerk (the correlation id) before anything is built.
	 *
	 * @param string $kenmerk The correlation id.
	 *
	 * @return void
	 *
	 * @throws UwlrEduVTranslationException When the kenmerk is empty.
	 *
	 * @spec openspec/specs/uwlr-eduv-adapter/spec.md#requirement-req-004-basispoort-sync-translation-with-sso-hand-off
	 */
	public function assertKenmerk(string $kenmerk): void {
		if (trim($kenmerk) === '') {
			throw new UwlrEduVTranslationException(
				message: ucfirst($this->envelopeLabel) . ' requires a non-empty kenmerk (correlation id).'
			);
		}

	}//end assertKenmerk()

	/**
	 * The envelope XML of a guarded payload.
	 *
	 * Every required field is asserted first; the header gets the given texts,
	 * the message time and the body, and the rendered XML is refused when a
	 * template marker survives.
	 *
	 * @param ExportEnvelope       $envelope   The envelope, root and kenmerk set.
	 * @param array<int, string>   $fields     The required field names, in check order.
	 * @param array                $payload    The field payload.
	 * @param array<string,string> $headerText Header texts by element name, in order.
	 *
	 * @return string The fully rendered envelope XML.
	 *
	 * @throws UwlrEduVTranslationException When a required field is missing/empty, or a marker survives.
	 *
	 * @spec openspec/specs/uwlr-eduv-adapter/spec.md#requirement-req-004-basispoort-sync-translation-with-sso-hand-off
	 */
	public function render(ExportEnvelope $envelope, array $fields, array $payload, array $headerText = []): string {
		$this->assertRequiredFields(fields: $fields, payload: $payload);

		foreach ($headerText as $name => $value) {
			$envelope->header()->addText(name: $name, value: $value);
		}

		$envelope->stampMessageTime();
		$envelope->addBody(fields: $fields, payload: $payload);
		$xml = $envelope->toXml();
		$this->assertNoUnresolvedPlaceholder(xml: $xml);

		return $xml;
	}//end render()

	/**
	 * Assert every required field is present and non-empty — the
	 * literal-leak guard's first line of defence.
	 *
	 * @param array<int, string> $fields  The required field names, in check order.
	 * @param array              $payload The field payload.
	 *
	 * @return void
	 *
	 * @throws UwlrEduVTranslationException Naming the first missing/empty required field found.
	 *
	 * @spec openspec/specs/uwlr-eduv-adapter/spec.md#requirement-req-004-basispoort-sync-translation-with-sso-hand-off
	 */
	public function assertRequiredFields(array $fields, array $payload): void {
		$missing = RequiredPayloadFields::firstMissing(fields: $fields, payload: $payload);
		if ($missing !== null) {
			throw new UwlrEduVTranslationException(
				message: 'Required field "' . $missing . '" is missing or empty for ' . $this->envelopeLabel
					. ' — refusing to build an envelope with unresolved data.'
			);
		}

	}//end assertRequiredFields()

	/**
	 * Scan the rendered envelope for leftover unresolved template markers.
	 *
	 * @param string $xml The fully rendered envelope XML.
	 *
	 * @return void
	 *
	 * @throws UwlrEduVTranslationException When any marker survives.
	 *
	 * @spec openspec/specs/uwlr-eduv-adapter/spec.md#requirement-req-004-basispoort-sync-translation-with-sso-hand-off
	 */
	public function assertNoUnresolvedPlaceholder(string $xml): void {
		if ($this->leakGuard->hasUnresolvedPlaceholder(xml: $xml) === true) {
			throw new UwlrEduVTranslationException(
				message: 'Rendered envelope still contains an unresolved template marker — refusing to send.'
			);
		}

	}//end assertNoUnresolvedPlaceholder()
}//end class

<?php

/**
 * Integriq EudiOfferInput.
 *
 * Checks the data a caller hands in to create an EUDI credential offer and
 * names the default credential configuration of a format.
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
 * @spec openspec/specs/eudi-wallet-credential-issuance/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use OCA\Integriq\Exception\EudiIssuanceException;

/**
 * Offer input rules of the EUDI credential issuance adapter.
 */
class EudiOfferInput {

	/**
	 * The credential formats an offer may name.
	 *
	 * @var string[]
	 */
	private const SUPPORTED_FORMATS = ['jwt_vc_json', 'dc+sd-jwt'];

	/**
	 * Check the caller's offer data and return the format, subject and the payload as it is stored.
	 *
	 * @param array $data The offer data: format, subjectId, credentialPayload.
	 *
	 * @return array{format: string, subjectId: string, storedPayload: string} The validated values.
	 *
	 * @throws EudiIssuanceException When a field is missing or the format is not supported.
	 *
	 * @spec openspec/specs/eudi-wallet-credential-issuance/spec.md
	 */
	public function validate(array $data): array {
		$format    = $this->formatOf(data: $data);
		$subjectId = $this->subjectOf(data: $data);

		return ['format' => $format, 'subjectId' => $subjectId, 'storedPayload' => $this->storedPayloadOf(data: $data)];
	}//end validate()

	/**
	 * The offer's credential format, one of the supported ones.
	 *
	 * @param array $data The offer data.
	 *
	 * @return string The format.
	 *
	 * @throws EudiIssuanceException When the format is not supported.
	 */
	private function formatOf(array $data): string {
		$format = ($data['format'] ?? '');
		if (in_array(needle: $format, haystack: self::SUPPORTED_FORMATS, strict: true) === false) {
			throw $this->invalid(message: 'format must be one of: ' . implode(', ', self::SUPPORTED_FORMATS));
		}

		return $format;
	}//end formatOf()

	/**
	 * The offer's subject id, never empty.
	 *
	 * @param array $data The offer data.
	 *
	 * @return string The subject id.
	 *
	 * @throws EudiIssuanceException When the subject id is missing.
	 */
	private function subjectOf(array $data): string {
		$subjectId = ($data['subjectId'] ?? '');
		if (is_string($subjectId) === false || $subjectId === '') {
			throw $this->invalid(message: 'subjectId is required');
		}

		return $subjectId;
	}//end subjectOf()

	/**
	 * The credential payload as it is stored: an array as JSON, anything else as a string.
	 *
	 * @param array $data The offer data.
	 *
	 * @return string The stored payload.
	 *
	 * @throws EudiIssuanceException When the payload is missing.
	 */
	private function storedPayloadOf(array $data): string {
		$credentialPayload = ($data['credentialPayload'] ?? null);
		if ($credentialPayload === null || $credentialPayload === '' || $credentialPayload === []) {
			throw $this->invalid(message: 'credentialPayload is required');
		}

		return match (is_array($credentialPayload)) {
			true => (string)json_encode(value: $credentialPayload, flags: JSON_UNESCAPED_SLASHES),
			default => (string)$credentialPayload,
		};
	}//end storedPayloadOf()

	/**
	 * The 400 refusal of an invalid offer request.
	 *
	 * @param string $message What is wrong with the request.
	 *
	 * @return EudiIssuanceException The refusal.
	 */
	private function invalid(string $message): EudiIssuanceException {
		return new EudiIssuanceException(message: $message, httpStatus: 400, errorCode: 'invalid_request');
	}//end invalid()

	/**
	 * Default credential_configuration_id for a format when the caller does not supply one.
	 *
	 * @param string $format `jwt_vc_json` or `dc+sd-jwt`.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/eudi-wallet-credential-issuance/spec.md
	 */
	public function defaultConfigurationId(string $format): string {
		if ($format === 'dc+sd-jwt') {
			return 'open-badges-3';
		}

		return 'edci-diploma';
	}//end defaultConfigurationId()
}//end class

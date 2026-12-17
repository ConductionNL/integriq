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
		$format = ($data['format'] ?? '');
		if (in_array(needle: $format, haystack: self::SUPPORTED_FORMATS, strict: true) === false) {
			throw new EudiIssuanceException(
				message: 'format must be one of: ' . implode(', ', self::SUPPORTED_FORMATS),
				httpStatus: 400,
				errorCode: 'invalid_request'
			);
		}

		$subjectId = ($data['subjectId'] ?? '');
		if (is_string($subjectId) === false || $subjectId === '') {
			throw new EudiIssuanceException(message: 'subjectId is required', httpStatus: 400, errorCode: 'invalid_request');
		}

		$credentialPayload = ($data['credentialPayload'] ?? null);
		if ($credentialPayload === null || $credentialPayload === '' || $credentialPayload === []) {
			throw new EudiIssuanceException(
				message: 'credentialPayload is required',
				httpStatus: 400,
				errorCode: 'invalid_request'
			);
		}

		$storedPayload = (string)$credentialPayload;
		if (is_array($credentialPayload) === true) {
			$storedPayload = json_encode($credentialPayload, JSON_UNESCAPED_SLASHES);
		}

		return ['format' => $format, 'subjectId' => $subjectId, 'storedPayload' => $storedPayload];
	}//end validate()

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

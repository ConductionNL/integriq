<?php

/**
 * Integriq EudiOfferRowFactory.
 *
 * Builds the stored row of a new EUDI credential offer, holding only hashes
 * of its secrets.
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

/**
 * Builds the stored row of a new credential offer.
 *
 * @spec openspec/specs/eudi-wallet-credential-issuance/spec.md
 */
class EudiOfferRowFactory {

	/**
	 * @param WebhookSignatureService $signatureService Generates the callback signing secret.
	 */
	public function __construct(private readonly WebhookSignatureService $signatureService) {
	}//end __construct()

	/**
	 * Assemble the stored row of a new credential offer.
	 *
	 * @param array  $data       The request body (txCode, callbackUrl, credentialConfigurationId).
	 * @param string $consumerId The authenticated consumer's uuid.
	 * @param array  $input      The validated format, subjectId and storedPayload.
	 * @param array  $issuance   The organisationId, status-list assignment, plaintext code and expiry.
	 *
	 * @return array The offer row, holding only hashes of the secrets.
	 *
	 * @spec openspec/specs/eudi-wallet-credential-issuance/spec.md
 */
	public function build(array $data, string $consumerId, array $input, array $issuance): array {
		$txCode = ($data['txCode'] ?? null);
		$txCodeRequired = (is_string($txCode) === true && $txCode !== '');

		$callbackUrl = (new EudiOfferShape())->callbackUrlOf(data: $data);

		return [
			'consumerId' => $consumerId,
			'format' => $input['format'],
			'credentialConfigurationId' => ($data['credentialConfigurationId'] ?? (new EudiOfferInput())->defaultConfigurationId(format: $input['format'])),
			'credentialPayload' => $input['storedPayload'],
			'subjectId' => $input['subjectId'],
			'organisationId' => ($issuance['organisationId'] ?? EudiIssuerKeyService::DEFAULT_ORGANISATION_SCOPE),
			'preAuthorizedCodeHash' => hash('sha256', $issuance['preAuthorizedCode']),
			'txCodeRequired' => $txCodeRequired,
			'txCodeHash' => $this->hashOptionalSecret(value: $txCode, required: $txCodeRequired),
			'txCodeFailedAttempts' => 0,
			'status' => 'created',
			'statusListId' => $issuance['assignment']['statusListId'],
			'statusListIndex' => $issuance['assignment']['index'],
			'callbackUrl' => $callbackUrl,
			'callbackSigningSecret' => $this->callbackSecretFor(callbackUrl: $callbackUrl),
			'expiresAt' => $issuance['expiresAt']->format('c'),
		];
	}//end build()

	/**
	 * Hash of the offer's tx code, or null when none is required.
	 *
	 * @param mixed $value    The tx code from the request.
	 * @param bool  $required Whether a tx code is required.
	 *
	 * @return string|null
	 */
	private function hashOptionalSecret(mixed $value, bool $required): ?string {
		if ($required === true) {
			return hash('sha256', (string)$value);
		}

		return null;
	}//end hashOptionalSecret()

	/**
	 * A fresh callback signing secret when the offer has a callback URL.
	 *
	 * @param string|null $callbackUrl The offer's callback URL.
	 *
	 * @return string|null
	 */
	private function callbackSecretFor(?string $callbackUrl): ?string {
		if ($callbackUrl === null) {
			return null;
		}

		return $this->signatureService->generateSecret();
	}//end callbackSecretFor()
}//end class

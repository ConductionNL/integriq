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
	 * @param array $data  The request body (txCode, callbackUrl, credentialConfigurationId).
	 * @param array $offer The authenticated consumer's uuid (consumerId), the validated format, subjectId and
	 *                     storedPayload, and the organisationId, status-list assignment, plaintext code and expiry.
	 *
	 * @return array The offer row, holding only hashes of the secrets.
	 *
	 * @spec openspec/specs/eudi-wallet-credential-issuance/spec.md
	 */
	public function build(array $data, array $offer): array {
		return array_merge(
			$this->subjectFields(data: $data, offer: $offer),
			$this->codeFields(data: $data, offer: $offer),
			$this->lifecycleFields(data: $data, offer: $offer)
		);
	}//end build()

	/**
	 * Who and what the offer is for.
	 *
	 * @param array $data  The request body.
	 * @param array $offer The consumer, the validated input and the organisation.
	 *
	 * @return array The consumer, format, configuration, payload, subject and organisation fields.
	 */
	private function subjectFields(array $data, array $offer): array {
		return [
			'consumerId' => $offer['consumerId'],
			'format' => $offer['format'],
			'credentialConfigurationId' => ($data['credentialConfigurationId'] ?? (new EudiOfferInput())->defaultConfigurationId(format: $offer['format'])),
			'credentialPayload' => $offer['storedPayload'],
			'subjectId' => $offer['subjectId'],
			'organisationId' => ($offer['organisationId'] ?? EudiIssuerKeyService::DEFAULT_ORGANISATION_SCOPE),
		];
	}//end subjectFields()

	/**
	 * The hashed codes that redeem the offer.
	 *
	 * @param array $data  The request body, with the optional txCode.
	 * @param array $offer The plaintext pre-authorized code.
	 *
	 * @return array The pre-authorized code hash and the tx code requirement, hash and attempt count.
	 */
	private function codeFields(array $data, array $offer): array {
		$txCode = ($data['txCode'] ?? null);
		$txCodeRequired = (is_string($txCode) === true && $txCode !== '');

		return [
			'preAuthorizedCodeHash' => hash('sha256', $offer['preAuthorizedCode']),
			'txCodeRequired' => $txCodeRequired,
			'txCodeHash' => $this->hashOptionalSecret(value: $txCode, required: $txCodeRequired),
			'txCodeFailedAttempts' => 0,
		];
	}//end codeFields()

	/**
	 * The offer's status, its revocation slot, its callback and its expiry.
	 *
	 * @param array $data  The request body, with the optional callbackUrl.
	 * @param array $offer The status-list assignment and the expiry.
	 *
	 * @return array The status, status-list, callback and expiry fields.
	 */
	private function lifecycleFields(array $data, array $offer): array {
		$callbackUrl = (new EudiOfferShape())->callbackUrlOf(data: $data);

		return [
			'status' => 'created',
			'statusListId' => $offer['assignment']['statusListId'],
			'statusListIndex' => $offer['assignment']['index'],
			'callbackUrl' => $callbackUrl,
			'callbackSigningSecret' => $this->callbackSecretFor(callbackUrl: $callbackUrl),
			'expiresAt' => $offer['expiresAt']->format('c'),
		];
	}//end lifecycleFields()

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

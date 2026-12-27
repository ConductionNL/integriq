<?php

/**
 * Integriq EudiOfferShape.
 *
 * Reads a stored EUDI credential offer: whether a wallet may still fetch it,
 * its status-callback URL and the OpenID4VCI credential_offer body.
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

use DateTime;

/**
 * Read-only view of a stored EUDI credential offer.
 *
 * @spec openspec/specs/eudi-wallet-credential-issuance/spec.md
 */
class EudiOfferShape {

	/**
	 * The offer's status-callback URL, or null when none was requested.
	 *
	 * @param array $data The request body.
	 *
	 * @return string|null
	 *
	 * @spec openspec/specs/eudi-wallet-credential-issuance/spec.md
 */
	public function callbackUrlOf(array $data): ?string {
		$callbackUrl = ($data['callbackUrl'] ?? null);
		if (is_string($callbackUrl) === true && $callbackUrl !== '') {
			return $callbackUrl;
		}

		return null;
	}//end callbackUrlOf()

	/**
	 * Whether a stored offer may still be fetched by a wallet.
	 *
	 * @param array $data The stored offer row.
	 *
	 * @return bool False when already fetched, expired or revoked.
	 *
	 * @spec openspec/specs/eudi-wallet-credential-issuance/spec.md
 */
	public function isFetchable(array $data): bool {
		if (empty($data['offerFetchedAt'] ?? null) === false) {
			return false;
		}

		$expiresAt = ($data['expiresAt'] ?? null);
		if (empty($expiresAt) === false && (new DateTime($expiresAt)) < (new DateTime())) {
			return false;
		}

		return in_array(needle: ($data['status'] ?? ''), haystack: ['revoked', 'expired'], strict: true) === false;
	}//end isFetchable()

	/**
	 * The OpenID4VCI `credential_offer` object for a stored offer.
	 *
	 * @param array  $data The stored offer row.
	 * @param string $code The plaintext pre-authorized_code.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/eudi-wallet-credential-issuance/spec.md
 */
	public function credentialOfferBody(array $data, string $code): array {
		$grant = ['pre-authorized_code' => $code];
		if (($data['txCodeRequired'] ?? false) === true) {
			$grant['tx_code'] = ['input_mode' => 'numeric', 'description' => 'Enter the PIN provided to you'];
		}

		return [
			'credential_issuer' => 'openconnector',
			'credential_configuration_ids' => [
				($data['credentialConfigurationId'] ?? (new EudiOfferInput())->defaultConfigurationId(format: $data['format'])),
			],
			'grants' => [
				'urn:ietf:params:oauth:grant-type:pre-authorized_code' => $grant,
			],
		];
	}//end credentialOfferBody()

	/**
	 * The request options of a signed status callback.
	 *
	 * @param string $rawBody   The JSON body.
	 * @param string $signature The body's HMAC signature.
	 *
	 * @return array<string, mixed> The body, the JSON and signature headers and the timeout.
	 *
	 * @spec openspec/specs/eudi-wallet-credential-issuance/spec.md
	 */
	public function callbackRequest(string $rawBody, string $signature): array {
		return [
			'body' => $rawBody,
			'headers' => [
				'Content-Type' => 'application/json',
				'X-OpenConnector-Signature' => $signature,
			],
			'timeout' => 15,
		];
	}//end callbackRequest()
}//end class

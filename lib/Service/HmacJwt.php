<?php

/**
 * Integriq HMAC JWT signer.
 *
 * Signs HS256/HS384/HS512 tokens for outbound calls with the raw secret,
 * whatever its length.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Service;

use Symfony\Component\HttpFoundation\Exception\BadRequestException;

/**
 * Compact HMAC JWS for outbound credentials.
 *
 * Web-token refuses secrets shorter than RFC 7518's minimum ("Invalid key
 * length."), but ZGW servers such as Open Zaak accept them, so a source
 * holding a short client secret failed at its first call. The token is an
 * outbound credential: the receiving server decides what it accepts.
 * Inbound verification keeps its own minimum (OpenRegisterCredentialBridge).
 *
 * @spec openspec/specs/authentication-twig/spec.md
 */
final class HmacJwt {

	/**
	 * The hash behind each HMAC JWT algorithm.
	 */
	public const HASHES = [
		'HS256' => 'sha256',
		'HS384' => 'sha384',
		'HS512' => 'sha512',
	];

	/**
	 * Whether the algorithm is an HMAC one this signer handles.
	 *
	 * @param string $algorithm The JWT algorithm.
	 *
	 * @return bool True for HS256, HS384 and HS512.
	 *
	 * @spec openspec/specs/authentication-twig/spec.md
	 */
	public static function handles(string $algorithm): bool {
		return isset(self::HASHES[$algorithm]);
	}//end handles()

	/**
	 * Sign a payload with the raw secret.
	 *
	 * @param array       $payload   The payload for the JWT token.
	 * @param string      $secret    The raw HMAC secret.
	 * @param string      $algorithm HS256, HS384 or HS512.
	 * @param string|null $x5t       If applicable: the certificate thumbprint for the header.
	 *
	 * @return string The compact-serialised JWT.
	 *
	 * @throws BadRequestException When the secret is empty or the algorithm is not HMAC.
	 *
	 * @spec openspec/specs/authentication-twig/spec.md
	 */
	public static function sign(array $payload, string $secret, string $algorithm, ?string $x5t=null): string {
		if ($secret === '' || self::handles(algorithm: $algorithm) === false) {
			throw new BadRequestException('No JWK key could be formed with given data');
		}

		$header = ['alg' => $algorithm, 'typ' => 'JWT'];
		if ($x5t !== null) {
			$header['x5t'] = $x5t;
		}

		$input = self::encode(bytes: (string)json_encode($header, (JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
		$input .= '.' . self::encode(bytes: (string)json_encode($payload));

		return $input . '.' . self::encode(bytes: hash_hmac(self::HASHES[$algorithm], $input, $secret, true));
	}//end sign()

	/**
	 * Base64url without padding.
	 *
	 * @param string $bytes The raw bytes.
	 *
	 * @return string The encoded part.
	 */
	private static function encode(string $bytes): string {
		return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
	}//end encode()
}//end class

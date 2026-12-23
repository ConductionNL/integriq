<?php

/**
 * How a webhook delivery is signed, per signature scheme, as data.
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

declare(strict_types=1);

namespace OCA\Integriq\Service;

/**
 * Where a delivery carries its signature and what was signed, per scheme, and which
 * keys of the stored secret may have signed it. Data only: the HMAC itself is
 * computed inside OpenRegister's broker, so the secret never reaches integriq.
 *
 * `selectors` are OpenRegister's HmacSignature secret selectors, tried in order:
 * a secret document holding `webhookSecret` signs with that member; a rotated set
 * of keys signs with any of its values; a bare secret signs as it is.
 *
 * @spec openspec/changes/sessionless-credentials-broker-contracts/specs/jira-tempo-sync/spec.md#requirement-sessionless-credential-use-goes-through-openregisters-public-broker-contracts
 */
final class WebhookSignatureProfile {
	/**
	 * The signature header, the prefix before the hex digest, the header appended to the signed body, and the selectors.
	 *
	 * @var array<string, array{header: string, prefix: string, suffixHeader: string, selectors: list<string>}>
	 */
	public const SCHEMES = [
		'github' => ['header' => 'x-hub-signature-256', 'prefix' => 'sha256=', 'suffixHeader' => '', 'selectors' => ['jsonMember:webhookSecret', 'plain']],
		'jira'   => ['header' => 'x-hub-signature', 'prefix' => 'sha256=', 'suffixHeader' => '', 'selectors' => ['jsonMember:webhookSecret', 'plain']],
		'tempo'  => ['header' => 'tempo-signature', 'prefix' => '', 'suffixHeader' => 'tempo-timestamp', 'selectors' => ['anyJsonValue', 'plain']],
	];

	/**
	 * The signed message and the claimed hex digest of a delivery, or null when the scheme is unknown or a part is missing.
	 *
	 * @param string                                                              $scheme   The scheme name.
	 * @param array{scheme: string, body: string, headers: array<string, string>} $delivery The delivery.
	 *
	 * @return array{message: string, given: string, selectors: list<string>}|null
	 *
	 * @spec openspec/changes/sessionless-credentials-broker-contracts/specs/jira-tempo-sync/spec.md#requirement-sessionless-credential-use-goes-through-openregisters-public-broker-contracts
	 */
	public static function partsOf(string $scheme, array $delivery): ?array {
		$profile = (self::SCHEMES[$scheme] ?? null);
		if ($profile === null) {
			return null;
		}

		$headers = array_change_key_case($delivery['headers'], CASE_LOWER);
		$given   = self::givenOf(value: strtolower(trim((string) ($headers[$profile['header']] ?? ''))), prefix: $profile['prefix']);
		$suffix  = trim((string) ($headers[$profile['suffixHeader']] ?? ''));
		if ($given === '' || ($profile['suffixHeader'] !== '' && $suffix === '')) {
			return null;
		}

		return ['message' => $delivery['body'].$suffix, 'given' => $given, 'selectors' => $profile['selectors']];
	}//end partsOf()

	/**
	 * The digest without its prefix; empty when the prefix is missing.
	 *
	 * @param string $value  The lowercased header value.
	 * @param string $prefix The prefix the scheme puts before the digest.
	 *
	 * @return string
	 */
	private static function givenOf(string $value, string $prefix): string {
		if (str_starts_with($value, $prefix) === false) {
			return '';
		}

		return substr($value, strlen($prefix));
	}//end givenOf()
}//end class

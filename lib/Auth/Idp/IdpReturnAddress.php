<?php

/**
 * Integriq IdpReturnAddress.
 *
 * The two address helpers a broker login needs: reading the relay state an
 * identity provider hands back, and adding query parameters to a registered
 * return address. Pure functions with no collaborators.
 *
 * @category Auth
 * @package  OCA\Integriq\Auth\Idp
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/archive/2026-11-30-portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-readiness-is-one-answer-for-the-screen-and-the-runtime-req-idpc-007
 */

declare(strict_types=1);

namespace OCA\Integriq\Auth\Idp;

/**
 * Reads relay state and builds return addresses for a broker login.
 *
 * @spec openspec/changes/archive/2026-11-30-portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-readiness-is-one-answer-for-the-screen-and-the-runtime-req-idpc-007
 */
final class IdpReturnAddress {

	/**
	 * The relay state the identity provider hands back: SAML's `RelayState`
	 * or OIDC's `state`, both carrying the nonce the login started with.
	 *
	 * @param array<string,mixed> $callback What arrived on the callback.
	 *
	 * @return string The relay state, or '' when the callback carries none.
	 *
	 * @spec openspec/changes/archive/2026-11-30-portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-readiness-is-one-answer-for-the-screen-and-the-runtime-req-idpc-007
	 */
	public function relayOf(array $callback): string {
		foreach (['RelayState', 'state'] as $name) {
			$value = ($callback[$name] ?? '');
			if (is_string($value) === true && trim($value) !== '') {
				return trim($value);
			}
		}

		return '';

	}//end relayOf()

	/**
	 * Add query parameters to a registered return address.
	 *
	 * @param string $url The address.
	 * @param array<string,string> $query The parameters.
	 *
	 * @return string The address with the parameters.
	 *
	 * @spec openspec/changes/archive/2026-11-30-portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-readiness-is-one-answer-for-the-screen-and-the-runtime-req-idpc-007
	 */
	public function withQuery(string $url, array $query): string {
		$separator = '?';
		if (str_contains($url, '?') === true) {
			$separator = '&';
		}

		return $url . $separator . http_build_query($query, '', '&', PHP_QUERY_RFC3986);

	}//end withQuery()

}//end class

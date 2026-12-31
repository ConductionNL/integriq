<?php

/**
 * Integriq IdpLoginValues.
 *
 * The pure reads of a government login: the relay state the identity
 * provider hands back, the branch an eHerkenning assertion restricts the
 * login to, and the return address with its query.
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
 * @spec openspec/specs/digid-eherkenning-auth-adapter/spec.md#requirement-the-callback-returns-the-browser-with-a-one-time-code-req-idp-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Auth\Idp;

use OCA\Integriq\Exception\IdpAssertionException;

/**
 * Reads the relay state and branch of a login and builds the return address.
 *
 * @spec openspec/specs/digid-eherkenning-auth-adapter/spec.md#requirement-the-callback-returns-the-browser-with-a-one-time-code-req-idp-002
 */
final class IdpLoginValues {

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
	public static function relayOf(array $callback): string {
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
	 * @spec openspec/specs/digid-eherkenning-auth-adapter/spec.md#requirement-the-callback-returns-the-browser-with-a-one-time-code-req-idp-002
	 */
	public static function withQuery(string $url, array $query): string {
		$separator = '?';
		if (str_contains($url, '?') === true) {
			$separator = '&';
		}

		return $url . $separator . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
	}//end withQuery()

	/**
	 * The branch an eHerkenning login was restricted to.
	 *
	 * @param string $provider The provider.
	 * @param array<string,mixed> $assertion The assertion.
	 *
	 * @return string The twelve-digit vestigingsnummer, or empty.
	 *
	 * @throws IdpAssertionException When an eHerkenning assertion carries a branch that is not a vestigingsnummer.
	 *
	 * @spec openspec/specs/digid-eherkenning-auth-adapter/spec.md#requirement-an-eherkenning-envelope-carries-the-branch-the-login-was-restricted-to-req-idp-004
	 */
	public static function branchOf(string $provider, array $assertion): string {
		if ($provider !== TrustLevelMapper::PROVIDER_EHERKENNING) {
			return '';
		}

		$branch = trim((string)($assertion['branch'] ?? ''));
		if ($branch !== '' && preg_match('/^\d{12}$/', $branch) !== 1) {
			// Refused rather than dropped: dropping it would widen a login
			// restricted to one branch into one for the whole company.
			throw new IdpAssertionException(message: 'The assertion restricts the login to a branch that is not a vestigingsnummer.');
		}

		return $branch;
	}//end branchOf()

}//end class

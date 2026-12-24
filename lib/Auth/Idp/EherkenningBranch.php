<?php

/**
 * Integriq EherkenningBranch.
 *
 * Reads the branch (vestigingsnummer) an eHerkenning login was restricted to, and refuses one that is not twelve digits.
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
 * @spec openspec/specs/digid-eherkenning-auth-adapter/spec.md#requirement-an-eherkenning-envelope-carries-the-branch-the-login-was-restricted-to-req-idp-004
 */

declare(strict_types=1);

namespace OCA\Integriq\Auth\Idp;

use OCA\Integriq\Exception\IdpAssertionException;

/**
 * Reads the branch (vestigingsnummer) an eHerkenning login was restricted to, and refuses one that is not twelve digits.
 *
 * @spec openspec/specs/digid-eherkenning-auth-adapter/spec.md#requirement-an-eherkenning-envelope-carries-the-branch-the-login-was-restricted-to-req-idp-004
 */
final class EherkenningBranch {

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
	public function branchOf(string $provider, array $assertion): string {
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

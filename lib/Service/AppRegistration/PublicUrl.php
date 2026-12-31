<?php

/**
 * Whether a provider on the internet can reach an address.
 *
 * @category Service
 * @package  OCA\Integriq\Service\AppRegistration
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

namespace OCA\Integriq\Service\AppRegistration;

/**
 * A public address is http(s) on a host with a dot that is not localhost, a private,
 * loopback or reserved address, or a .local, .localhost, .internal, .test, .lan or
 * .home name. Providers refuse a webhook address they cannot reach.
 *
 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
 */
final class PublicUrl {
	/**
	 * Whether an address is reachable from the internet.
	 *
	 * @param string $url The address.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
	 */
	public function isPublic(string $url): bool {
		$host = trim(strtolower((string) parse_url($url, PHP_URL_HOST)), '[]');
		if ($host === '' || $host === 'localhost' || preg_match('/\.(local|localhost|internal|test|lan|home)$/', $host) === 1) {
			return false;
		}

		if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
			return filter_var($host, FILTER_VALIDATE_IP, (FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) !== false;
		}

		return str_contains($host, '.');
	}//end isPublic()
}//end class

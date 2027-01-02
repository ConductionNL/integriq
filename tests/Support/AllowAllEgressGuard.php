<?php

/**
 * An egress guard that allows every URL, for tests that are not about egress.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Support
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Support;

use OCA\Integriq\Service\Security\EgressGuardInterface;

/**
 * The real guard resolves the host, which a test with a made-up host cannot do.
 * A test that is about egress uses the real guard or a mock that refuses.
 *
 * @spec openspec/changes/mtls-egress-check/specs/mtls-client-certificate-transport/spec.md
 */
class AllowAllEgressGuard implements EgressGuardInterface {
	/**
	 * Allow the URL.
	 *
	 * @param string $url The URL.
	 *
	 * @return void
	 */
	public function assertAllowed(string $url): void {
	}//end assertAllowed()
}//end class

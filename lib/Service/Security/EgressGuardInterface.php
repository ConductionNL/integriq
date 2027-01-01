<?php

/**
 * Contract of the EgressGuard.
 *
 * @category Contract
 * @package  OCA\Integriq\Service\Security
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

namespace OCA\Integriq\Service\Security;

use OCA\Integriq\Exception\EgressRefusedException;

/**
 * Public operations of {@see EgressGuard} that other components call.
 */
interface EgressGuardInterface {

	/**
	 * App config key holding the comma-separated list of allowed internal hosts.
	 *
	 * @var string
	 */
	public const ALLOWED_HOSTS_KEY = 'egress_allowed_hosts';

	/**
	 * Refuse an outbound URL that may not be called.
	 *
	 * @param string $url The URL about to be called.
	 *
	 * @return void
	 *
	 * @throws EgressRefusedException When the URL is refused; the message names
	 *                                the rule and the host, never a credential.
	 *
	 * @spec openspec/changes/archive/2026-11-20-events-async-api-products/design.md
	 */
	public function assertAllowed(string $url): void;
}

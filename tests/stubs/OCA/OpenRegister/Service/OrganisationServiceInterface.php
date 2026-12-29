<?php

/**
 * Stub for OCA\OpenRegister\Service\OrganisationServiceInterface.
 *
 * The real interface composes several organisation contracts; the stub
 * declares only what the actor-forwarding stubs call.
 *
 * @category Test
 * @package  OCA\OpenRegister\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Service;

/**
 * The organisation service, as the actor-forwarded job stubs use it.
 */
interface OrganisationServiceInterface {

	/**
	 * The active organisation of the current user, or null.
	 *
	 * @param array|null $preloadedOrgs Organisations already loaded, if any.
	 *
	 * @return object|null The active organisation.
	 */
	public function getActiveOrganisation(?array $preloadedOrgs = null): ?object;
}//end interface

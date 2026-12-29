<?php

/**
 * Who a registered app's credential belongs to.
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
 * The administrator who registered the app and the OpenRegister organisation the credential
 * is minted for, so every member of that organisation (the sync service account included)
 * can use it.
 *
 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-registered-app-credential-belongs-to-an-organisation-req-par-002
 */
final class AppCredentialOwner {
	/**
	 * Constructor.
	 *
	 * @param string $userId       The administrator, recorded as the credential's owner.
	 * @param string $organisation The OpenRegister organisation uuid the credential belongs to.
	 *
	 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-registered-app-credential-belongs-to-an-organisation-req-par-002
	 */
	public function __construct(
		public readonly string $userId,
		public readonly string $organisation,
	) {
	}//end __construct()
}//end class

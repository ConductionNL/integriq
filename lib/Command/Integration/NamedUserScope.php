<?php

/**
 * Runs command work as a named Nextcloud user.
 *
 * An occ command has no session, so a command that writes through OpenRegister is
 * refused as Anonymous unless it names the user it acts for. This resolves
 * that uid and runs the work through OpenRegister's ObjectService::runAs(),
 * which applies that user's RBAC and restores the previous identity
 * afterwards. There is no system-context fallback.
 *
 * @category Command
 * @package  OCA\Integriq\Command\Integration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/archive/2026-11-30-platform-integrations-as-code/specs/integrations-as-code/spec.md#requirement-a-directory-imports-with-a-preview-and-only-when-confirmed-req-iac-003
 */

declare(strict_types=1);

namespace OCA\Integriq\Command\Integration;

use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\IUser;
use OCP\IUserManager;

/**
 * Resolves a uid and runs work as that user.
 *
 * @spec openspec/changes/archive/2026-11-30-platform-integrations-as-code/specs/integrations-as-code/spec.md#requirement-a-directory-imports-with-a-preview-and-only-when-confirmed-req-iac-003
 */
class NamedUserScope {

	/**
	 * Constructor.
	 *
	 * @param IUserManager    $userManager   Resolves the uid.
	 * @param OrObjectService $objectService OpenRegister's runAs(), the named-user scope.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-30-platform-integrations-as-code/specs/integrations-as-code/spec.md#requirement-a-directory-imports-with-a-preview-and-only-when-confirmed-req-iac-003
	 */
	public function __construct(
		private readonly IUserManager $userManager,
		private readonly OrObjectService $objectService,
	) {

	}//end __construct()

	/**
	 * The user a uid names, or null when the uid is blank or names nobody.
	 *
	 * @param string $uid The uid given.
	 *
	 * @return IUser|null
	 *
	 * @spec openspec/changes/archive/2026-11-30-platform-integrations-as-code/specs/integrations-as-code/spec.md#requirement-a-directory-imports-with-a-preview-and-only-when-confirmed-req-iac-003
	 */
	public function resolve(string $uid): ?IUser {
		$uid = trim($uid);
		if ($uid === '') {
			return null;
		}

		return $this->userManager->get($uid);

	}//end resolve()

	/**
	 * Run the work as the user, with that user's RBAC.
	 *
	 * @param IUser    $user      The user to act as.
	 * @param callable $operation The work.
	 *
	 * @return mixed Whatever the work returns.
	 *
	 * @spec openspec/changes/archive/2026-11-30-platform-integrations-as-code/specs/integrations-as-code/spec.md#requirement-a-directory-imports-with-a-preview-and-only-when-confirmed-req-iac-003
	 */
	public function run(IUser $user, callable $operation): mixed {
		return $this->objectService->runAs(user: $user, operation: $operation);

	}//end run()

}//end class

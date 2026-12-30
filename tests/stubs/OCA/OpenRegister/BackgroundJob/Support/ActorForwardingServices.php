<?php

/**
 * Stub for OCA\OpenRegister\BackgroundJob\Support\ActorForwardingServices.
 *
 * Mirrors openregister/lib/BackgroundJob/Support/ActorForwardingServices.php on main.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Stubs
 * @license  EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenRegister\BackgroundJob\Support;

use OCA\OpenRegister\Service\Deferral\DeferredEntryStore;
use OCA\OpenRegister\Service\OrganisationService;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * The services an ActorForwardedJob needs to run as the captured actor.
 */
final class ActorForwardingServices {
	/**
	 * Bundle the services.
	 *
	 * @param IUserSession            $userSession  Session to impersonate on / restore.
	 * @param IUserManager            $userManager  Resolver for the captured user id.
	 * @param OrganisationService     $organisation Active-organisation resolver.
	 * @param LoggerInterface         $logger       PSR logger.
	 * @param DeferredEntryStore|null $entryStore   Store of entries too large for a job's arguments.
	 */
	public function __construct(
		public readonly IUserSession $userSession,
		public readonly IUserManager $userManager,
		public readonly OrganisationService $organisation,
		public readonly LoggerInterface $logger,
		public readonly ?DeferredEntryStore $entryStore = null,
	) {
	}
}

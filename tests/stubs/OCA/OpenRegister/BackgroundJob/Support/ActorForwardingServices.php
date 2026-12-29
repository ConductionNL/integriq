<?php

/**
 * Stub for OCA\OpenRegister\BackgroundJob\Support\ActorForwardingServices.
 *
 * Mirrors openregister/lib/BackgroundJob/Support/ActorForwardingServices.php: the
 * identity plumbing an ActorForwardedJob is constructed with.
 *
 * @category Test
 * @package  OCA\OpenRegister\BackgroundJob\Support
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

namespace OCA\OpenRegister\BackgroundJob\Support;

use OCA\OpenRegister\Service\Deferral\DeferredEntryStore;
use OCA\OpenRegister\Service\OrganisationServiceInterface;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * The session, user manager, organisation resolver, logger and entry store of an actor-forwarded job.
 */
final class ActorForwardingServices {

	/**
	 * Constructor.
	 *
	 * @param IUserSession            $userSession  Session to impersonate on and restore.
	 * @param IUserManager            $userManager  Resolver for the captured user id.
	 * @param OrganisationServiceInterface $organisation Active-organisation resolver (drift detection).
	 * @param LoggerInterface         $logger       PSR logger.
	 * @param DeferredEntryStore|null $entryStore   Store for entries kept aside.
	 */
	public function __construct(
		public readonly IUserSession $userSession,
		public readonly IUserManager $userManager,
		public readonly OrganisationServiceInterface $organisation,
		public readonly LoggerInterface $logger,
		public readonly ?DeferredEntryStore $entryStore = null,
	) {
	}//end __construct()
}//end class

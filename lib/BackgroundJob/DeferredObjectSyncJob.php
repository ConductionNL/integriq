<?php

/**
 * Runs the synchronization of followed objects off the request that wrote them.
 *
 * @category BackgroundJob
 * @package  OCA\Integriq\BackgroundJob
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
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-synchronization-orchestration-and-direction-routing-req-001
 */

declare(strict_types=1);

namespace OCA\Integriq\BackgroundJob;

use OCA\Integriq\Service\SynchronizationServiceInterface;
use OCA\OpenRegister\BackgroundJob\ActorForwardedJob;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Deferral\DeferredListenerContext;
use OCA\OpenRegister\Service\OrganisationService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Synchronises each object event that ObjectSyncQueue deferred, as the user who wrote it.
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-synchronization-orchestration-and-direction-routing-req-001
 */
class DeferredObjectSyncJob extends ActorForwardedJob {

	private const MUTATIONS = ['create', 'update', 'delete'];

	/**
	 * Constructor.
	 *
	 * @param ITimeFactory                    $time                   The time factory.
	 * @param IUserSession                    $userSession            Session used to re-establish the acting user.
	 * @param IUserManager                    $userManager            Resolver for the captured user id.
	 * @param OrganisationService             $organisation           Active-organisation resolver (drift logging).
	 * @param LoggerInterface                 $logger                 The logger.
	 * @param SynchronizationServiceInterface $synchronizer           Service that performs the synchronization.
	 */
	public function __construct(
		ITimeFactory $time,
		IUserSession $userSession,
		IUserManager $userManager,
		OrganisationService $organisation,
		LoggerInterface $logger,
		private readonly SynchronizationServiceInterface $synchronizer,
	) {
		parent::__construct(time: $time, userSession: $userSession, userManager: $userManager, organisation: $organisation, logger: $logger);
	}//end __construct()

	/**
	 * Synchronise every entry; an entry that cannot be read is logged and skipped.
	 *
	 * @param DeferredListenerContext $context The captured dispatch-time context.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-synchronization-orchestration-and-direction-routing-req-001
	 */
	protected function runDeferred(DeferredListenerContext $context): void {
		foreach ($context->getEntries() as $entry) {
			$object = $this->objectOf(entry: $entry);
			if ($object === null) {
				$this->logger->warning(
					'Integriq: a deferred object synchronization entry could not be read and was skipped',
					['uuid' => (string)($entry['uuid'] ?? '')]
				);
				continue;
			}

			// The service logs its own failures and never throws.
			$this->synchronizer->handleObjectEventSynchronization(
				object: $object,
				eventMutationType: (string)$entry['mutation']
			);
		}
	}//end runDeferred()

	/**
	 * The object an entry carries, or null when the entry is malformed.
	 *
	 * @param mixed $entry One entry as ObjectSyncQueue wrote it.
	 *
	 * @return ObjectEntity|null The object rebuilt from its serialised form.
	 */
	private function objectOf(mixed $entry): ?ObjectEntity {
		if (is_array($entry) === false
			|| in_array($entry['mutation'] ?? null, self::MUTATIONS, true) === false
			|| is_array($entry['object'] ?? null) === false
			|| is_array($entry['object']['@self'] ?? null) === false
		) {
			return null;
		}

		// The serialised `@self.id` is the uuid. hydrateObject() would cast it into the numeric id,
		// so it is taken out here and set as the uuid instead.
		$serialised = $entry['object'];
		$uuid = (string)($entry['uuid'] ?? ($serialised['@self']['id'] ?? ''));
		unset($serialised['@self']['id']);
		if ($uuid === '') {
			return null;
		}

		try {
			$object = (new ObjectEntity())->hydrateObject($serialised);
		} catch (\Throwable $e) {
			return null;
		}

		$object->setUuid($uuid);
		return $object;
	}//end objectOf()
}//end class

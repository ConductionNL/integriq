<?php

/**
 * The OpenRegister organisation a registered app's credential belongs to.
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

use OCA\Integriq\Service\Helper\OrganisationBoundary;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IUserManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * A registered app belongs to an organisation, not to the administrator who clicked: the
 * credential is minted for the source's own organisation, or for the administrator's active
 * organisation when the source carries none. The sync service account is made a member of
 * that organisation, so flows that run as it can use the credential.
 *
 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-registered-app-credential-belongs-to-an-organisation-req-par-002
 */
class AppRegistrationOrganisation {
	use OrganisationBoundary;

	/**
	 * OpenRegister's organisation service, resolved lazily.
	 */
	private const ORGANISATIONS = 'OCA\OpenRegister\Service\OrganisationService';

	/**
	 * The sync service account the EnsureSyncServiceAccount repair step creates.
	 */
	private const SYNC_ACCOUNT = 'integriq-sync';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves OpenRegister's organisation service.
	 * @param IUserManager       $users     Says whether the sync service account exists.
	 * @param LoggerInterface    $logger    Notes an enrolment that failed.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly IUserManager $users,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The owner of the credential a source's registration mints.
	 *
	 * @param ObjectEntity $source The source, read raw.
	 * @param string       $userId The administrator.
	 *
	 * @return AppCredentialOwner
	 *
	 * @throws RuntimeException When neither the source nor the administrator has an organisation.
	 *
	 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-registered-app-credential-belongs-to-an-organisation-req-par-002
	 */
	public function ownerFor(ObjectEntity $source, string $userId): AppCredentialOwner {
		$service      = $this->service();
		$organisation = $this->organisationOf(object: $source);
		if ($organisation === '') {
			$organisation = self::activeOrganisation(service: $service);
		}

		if ($organisation === '') {
			throw new RuntimeException(
				message: 'The app credential belongs to an organisation: choose an active organisation in OpenRegister first.'
			);
		}

		$this->enrolSyncAccount(service: $service, organisation: $organisation);

		return new AppCredentialOwner(userId: $userId, organisation: $organisation);
	}//end ownerFor()

	/**
	 * The signed-in administrator's active organisation, '' when there is none.
	 *
	 * @param object|null $service OpenRegister's organisation service.
	 *
	 * @return string
	 */
	private static function activeOrganisation(?object $service): string {
		if ($service === null || method_exists($service, 'getActiveOrganisation') === false) {
			return '';
		}

		try {
			$active = $service->getActiveOrganisation();
		} catch (Throwable) {
			return '';
		}

		return self::uuidOf(organisation: $active);
	}//end activeOrganisation()

	/**
	 * The uuid of an organisation entity, '' when it has none.
	 *
	 * @param mixed $organisation The organisation entity, or null.
	 *
	 * @return string
	 */
	private static function uuidOf(mixed $organisation): string {
		if (is_object($organisation) === false || method_exists($organisation, 'getUuid') === false) {
			return '';
		}

		return (string) $organisation->getUuid();
	}//end uuidOf()

	/**
	 * Make the sync service account a member of the organisation; a failure is logged, not thrown.
	 *
	 * @param object|null $service      OpenRegister's organisation service.
	 * @param string      $organisation The organisation uuid.
	 *
	 * @return void
	 */
	private function enrolSyncAccount(?object $service, string $organisation): void {
		$account = self::SYNC_ACCOUNT;
		if ($service === null || method_exists($service, 'joinOrganisation') === false || $this->users->userExists($account) === false) {
			return;
		}

		try {
			$service->joinOrganisation($organisation, $account);
		} catch (Throwable $exception) {
			$this->logger->warning(
				'[AppRegistrationOrganisation] The sync service account could not join the organisation of the app credential.',
				['organisation' => $organisation, 'error' => $exception::class]
			);
		}
	}//end enrolSyncAccount()

	/**
	 * OpenRegister's organisation service, null when it is not installed.
	 *
	 * @return object|null
	 */
	private function service(): ?object {
		try {
			return $this->container->get(self::ORGANISATIONS);
		} catch (Throwable) {
			return null;
		}
	}//end service()
}//end class

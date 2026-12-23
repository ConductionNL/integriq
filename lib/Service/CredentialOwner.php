<?php

/**
 * Reads the owner of a brokered credential, the identity a sessionless use acts as.
 *
 * @category Service
 * @package  OCA\Integriq\Service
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

namespace OCA\Integriq\Service;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IUserManager;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * The acting user of a sessionless credential use is the credential object's owner,
 * read from OpenRegister at call time: never a cached, guessed or hard-coded identity.
 * Who owns a credential is set where the credential is configured. An owner that is
 * missing, deleted or disabled answers null, so the caller refuses (fails closed).
 *
 * @spec openspec/changes/sessionless-credentials-broker-contracts/specs/jira-tempo-sync/spec.md#requirement-sessionless-credential-use-goes-through-openregisters-public-broker-contracts
 */
class CredentialOwner {
	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves OpenRegister's object service and the user manager.
	 */
	public function __construct(private readonly ContainerInterface $container) {
	}//end __construct()

	/**
	 * The enabled Nextcloud user who owns the credential, or null.
	 *
	 * @param string $credentialId The credential object UUID.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/sessionless-credentials-broker-contracts/specs/jira-tempo-sync/spec.md#requirement-sessionless-credential-use-goes-through-openregisters-public-broker-contracts
	 */
	public function ownerOf(string $credentialId): ?string {
		$owner = $this->recordedOwner(credentialId: $credentialId);
		if ($owner === '') {
			return null;
		}

		$user = $this->container->get(IUserManager::class)->get($owner);
		if ($user === null || $user->isEnabled() === false) {
			return null;
		}

		return $owner;
	}//end ownerOf()

	/**
	 * The owner recorded on the credential object; empty when it or the object is missing.
	 *
	 * @param string $credentialId The credential object UUID.
	 *
	 * @return string
	 */
	private function recordedOwner(string $credentialId): string {
		try {
			$credential = $this->container->get(ObjectService::class)->find(
				id: $credentialId,
				options: new ObjectFindOptions(register: BrokeredCallService::CREDENTIAL_REGISTER, schema: BrokeredCallService::CREDENTIAL_SCHEMA),
				_rbac: false
			);
		} catch (Throwable) {
			return '';
		}

		if ($credential instanceof ObjectEntity === false) {
			return '';
		}

		return (string) ($credential->getOwner() ?? '');
	}//end recordedOwner()
}//end class

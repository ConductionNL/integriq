<?php

/**
 * The broker credential a provider app registration mints and completes.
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

use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\BrokeredCallServiceInterface;
use Psr\Container\ContainerInterface;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Mints one inject-only credential holding the fields the provider answered as a JSON
 * document, owned by the administrator and readable by integriq only, and later
 * rewrites it with one more field. Errors name the step, never a value.
 *
 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
 */
class AppRegistrationCredentials {
	/**
	 * The broker's mint value objects and its inject request.
	 */
	private const MINT = 'OCA\OpenRegister\Service\Credential\CredentialMint';

	private const MINT_OPTIONS = 'OCA\OpenRegister\Service\Credential\CredentialMintOptions';

	private const REQUEST = 'OCA\OpenRegister\Service\Credential\InjectableSecretRequest';

	/**
	 * FQCN of OpenRegister's field changes for an atomic credential update (openregister#16597).
	 *
	 * @var string
	 */
	private const CHANGES = 'OCA\OpenRegister\Service\Credential\CredentialFieldChanges';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves the broker lazily.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
	) {
	}//end __construct()

	/**
	 * Mint a credential holding the fields.
	 *
	 * @param string               $userId   The owner.
	 * @param string               $name     The credential name.
	 * @param string               $provider The broker provider.
	 * @param array<string, mixed> $fields   The fields.
	 *
	 * @return string The credential id.
	 *
	 * @throws RuntimeException When the broker is missing or refuses.
	 *
	 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
	 */
	public function mint(string $userId, string $name, string $provider, #[SensitiveParameter] array $fields): string {
		$broker = $this->broker();
		if (method_exists($broker, 'mintCredential') === false || class_exists(self::MINT) === false) {
			throw new RuntimeException(message: 'The installed OpenRegister credential broker cannot store the app. Update OpenRegister first.');
		}

		$mintClass    = self::MINT;
		$optionsClass = self::MINT_OPTIONS;
		try {
			$credential = $broker->mintCredential(
				new $mintClass($name, $provider, $userId),
				new $optionsClass([BrokeredCallServiceInterface::APP_ID], (string) json_encode($fields, JSON_UNESCAPED_SLASHES), 'personal', null)
			);
		} catch (Throwable $exception) {
			throw new RuntimeException(message: 'The credential broker refused to store the app ('.$exception::class.').');
		}

		$credentialId = '';
		if (is_object($credential) === true && method_exists($credential, 'getUuid') === true) {
			$credentialId = (string) $credential->getUuid();
		}

		if ($credentialId === '') {
			throw new RuntimeException(message: 'The credential broker stored the app without an id.');
		}

		return $credentialId;
	}//end mint()

	/**
	 * Add one field to a minted credential, atomically.
	 *
	 * The broker sets the field under the credential's own lock
	 * (`updateInjectableFields`), so a concurrent completion of the same credential
	 * cannot be lost the way a read and a whole-document rewrite could lose it.
	 *
	 * @param string $userId       The owner.
	 * @param string $credentialId The credential id.
	 * @param string $field        The field.
	 * @param string $value        Its value.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the broker cannot update fields, or refuses the update.
	 *
	 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
	 */
	public function addField(string $userId, string $credentialId, string $field, #[SensitiveParameter] string $value): void {
		$broker = $this->broker();
		if (method_exists($broker, 'updateInjectableFields') === false || class_exists(self::CHANGES) === false || class_exists(self::REQUEST) === false) {
			throw new RuntimeException(message: 'The installed OpenRegister broker cannot complete the credential. Update OpenRegister first.');
		}

		$requestClass = self::REQUEST;
		$changesClass = self::CHANGES;
		try {
			$broker->updateInjectableFields(
				new $requestClass($credentialId, BrokeredCallServiceInterface::APP_ID, $userId),
				new $changesClass([$field => $value])
			);
		} catch (Throwable $exception) {
			throw new RuntimeException(message: 'The '.$field.' could not be recorded on the credential ('.$exception::class.').');
		}
	}//end addField()

	/**
	 * Remove a registered app's credential from the broker.
	 *
	 * @param string $credentialId The credential the registration stored.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the broker cannot or will not remove it.
	 *
	 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
	 */
	public function forget(string $credentialId): void {
		$broker = $this->broker();
		if (method_exists($broker, 'forget') === false) {
			throw new RuntimeException(message: 'The installed OpenRegister credential broker cannot remove a credential.');
		}

		try {
			$broker->forget($credentialId, 'personal');
		} catch (Throwable $exception) {
			throw new RuntimeException(message: 'The credential broker refused to remove the app credential ('.$exception::class.').');
		}
	}//end forget()

	/**
	 * The broker.
	 *
	 * @return object
	 *
	 * @throws RuntimeException When OpenRegister's broker is not available.
	 */
	private function broker(): object {
		try {
			return $this->container->get(BrokeredCallService::BROKER_CLASS);
		} catch (Throwable) {
			throw new RuntimeException(message: 'The OpenRegister credential broker is not available.');
		}
	}//end broker()
}//end class

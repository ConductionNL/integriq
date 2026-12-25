<?php

/**
 * Writes and reads a GitHub App connection in the OpenRegister credential broker.
 *
 * @category Service
 * @package  OCA\Integriq\Service\GitHubApp
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\GitHubApp;

use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\BrokeredCallServiceInterface;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Throwable;

/**
 * Mints, reads and rewrites the inject-only credential that holds a GitHub App connection, through
 * whichever broker API the installed OpenRegister offers.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
 */
final class GitHubAppCredentialStore {
	/**
	 * The broker provider for the connection: a plain inject-only secret integriq signs with itself.
	 */
	public const PROVIDER = 'generic-private-key';

	/**
	 * The mint value objects of OpenRegister main.
	 */
	private const MINT = 'OCA\OpenRegister\Service\Credential\CredentialMint';

	/**
	 * The mint options value object of OpenRegister main.
	 */
	private const MINT_OPTIONS = 'OCA\OpenRegister\Service\Credential\CredentialMintOptions';

	/**
	 * The secret request value object for a rewrite.
	 */
	private const REQUEST = 'OCA\OpenRegister\Service\Credential\InjectableSecretRequest';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container The server container, to reach the broker.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function __construct(
		private readonly ContainerInterface $container,
	) {
	}//end __construct()

	/**
	 * The connection JSON the broker holds for a credential.
	 *
	 * @param object                   $broker The broker.
	 * @param GitHubAppCredentialWrite $write  Who reads which credential (the secret is ignored).
	 *
	 * @return array<string, mixed>
	 *
	 * @throws RuntimeException When the credential cannot be read or is no connection.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function stored(object $broker, GitHubAppCredentialWrite $write): array {
		try {
			$stored = json_decode((string) $broker->resolveInjectable($write->target, BrokeredCallServiceInterface::APP_ID, $write->userId), true);
		} catch (Throwable $exception) {
			throw new RuntimeException(message: 'The stored App credential could not be read ('.$exception::class.').');
		}

		if (is_array($stored) === false) {
			throw new RuntimeException(message: 'The stored App credential is not a GitHub App connection.');
		}

		return $stored;
	}//end stored()

	/**
	 * Mint one inject-only credential, owned by the administrator and allowed for integriq.
	 *
	 * @param GitHubAppCredentialWrite $write The owner, the credential name and the connection JSON.
	 *
	 * @return string The credential id.
	 *
	 * @throws RuntimeException When the broker is missing or refuses.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function mint(GitHubAppCredentialWrite $write): string {
		$broker = $this->broker();
		try {
			$credential = $this->mintWith(broker: $broker, write: $write);
		} catch (Throwable $exception) {
			throw new RuntimeException(message: 'The credential broker refused to store the App ('.$exception::class.').');
		}

		return self::credentialId(credential: $credential);
	}//end mint()

	/**
	 * The id of a minted credential.
	 *
	 * @param mixed $credential The minted credential.
	 *
	 * @return string
	 *
	 * @throws RuntimeException When the credential has no id.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	private static function credentialId(mixed $credential): string {
		$credentialId = '';
		if (is_object($credential) === true && method_exists($credential, 'getUuid') === true) {
			$credentialId = (string) $credential->getUuid();
		}

		if ($credentialId === '') {
			throw new RuntimeException(message: 'The credential broker stored the App without an id.');
		}

		return $credentialId;
	}//end credentialId()

	/**
	 * Mint through the broker's value-object API on OpenRegister main, else its positional one.
	 *
	 * @param object                   $broker The broker.
	 * @param GitHubAppCredentialWrite $write  The owner, the credential name and the connection JSON.
	 *
	 * @return mixed The minted credential.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	private function mintWith(object $broker, GitHubAppCredentialWrite $write): mixed {
		$apps = [BrokeredCallServiceInterface::APP_ID];
		if (method_exists($broker, 'mintCredential') === false || class_exists(self::MINT) === false) {
			return $broker->mint($write->target, self::PROVIDER, $write->userId, $apps, $write->value(), 'personal', null);
		}

		$mintClass    = self::MINT;
		$optionsClass = self::MINT_OPTIONS;

		return $broker->mintCredential(
			new $mintClass($write->target, self::PROVIDER, $write->userId),
			new $optionsClass($apps, $write->value(), 'personal', null)
		);
	}//end mintWith()

	/**
	 * Rewrite the credential in place with the installation id.
	 *
	 * @param object                   $broker The broker.
	 * @param GitHubAppCredentialWrite $write  The administrator, the credential id and the new connection JSON.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the broker cannot or will not rewrite.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function rewrite(object $broker, GitHubAppCredentialWrite $write): void {
		if (method_exists($broker, 'rewriteInjectable') === false || class_exists(self::REQUEST) === false) {
			throw new RuntimeException(message: 'The installed OpenRegister broker cannot record the installation id.');
		}

		$requestClass = self::REQUEST;
		try {
			$broker->rewriteInjectable(new $requestClass($write->target, BrokeredCallServiceInterface::APP_ID, $write->userId), $write->value());
		} catch (Throwable $exception) {
			throw new RuntimeException(message: 'The installation id could not be recorded ('.$exception::class.').');
		}
	}//end rewrite()

	/**
	 * Remove the connection's credential and its stored secret through the broker.
	 *
	 * @param string $credentialId The credential id the connection names.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the broker cannot or will not remove it.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010
	 */
	public function forget(string $credentialId): void {
		$broker = $this->broker();
		if (method_exists($broker, 'forget') === false) {
			throw new RuntimeException(message: 'The installed OpenRegister credential broker cannot remove a credential.');
		}

		try {
			$broker->forget($credentialId, 'personal');
		} catch (Throwable $exception) {
			throw new RuntimeException(message: 'The credential broker refused to remove the App credential ('.$exception::class.').');
		}
	}//end forget()

	/**
	 * Refuse before anything happens on GitHub when the broker cannot store an App credential.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the broker is missing or cannot mint.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	public function assertCanMint(): void {
		$broker = $this->broker();
		if (method_exists($broker, 'mintCredential') === false && method_exists($broker, 'mint') === false) {
			throw new RuntimeException(message: 'The installed OpenRegister credential broker cannot store a GitHub App. Update OpenRegister first.');
		}
	}//end assertCanMint()

	/**
	 * The OpenRegister credential broker.
	 *
	 * @return object
	 *
	 * @throws RuntimeException When OpenRegister's broker is not available.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function broker(): object {
		try {
			return $this->container->get(BrokeredCallService::BROKER_CLASS);
		} catch (Throwable) {
			throw new RuntimeException(message: 'The OpenRegister credential broker is not available.');
		}
	}//end broker()
}//end class

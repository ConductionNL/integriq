<?php

/**
 * The Passwork token pair in an OpenRegister inject-only credential.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Passwork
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

namespace OCA\Integriq\Service\Passwork;

use OCA\Integriq\Exception\PassworkSessionException;
use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\BrokeredCallServiceInterface;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * The secret is the JSON object `{"accessToken": "...", "refreshToken": "..."}`. It is read
 * with the broker's `resolveInjectable()` and written back with `rewriteInjectable()`
 * (openregister#15609), which replaces the secret under the same credential id.
 *
 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#requirement-a-source-can-log-in-with-a-passwork-session-req-pwk-001
 */
final class BrokerPassworkCredentialStore implements PassworkCredentialStore {
	/**
	 * The broker's request value object for an inject-only credential.
	 */
	private const REQUEST_CLASS = 'OCA\OpenRegister\Service\Credential\InjectableSecretRequest';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves the OpenRegister broker when it is installed.
	 *
	 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#requirement-a-source-can-log-in-with-a-passwork-session-req-pwk-001
	 */
	public function __construct(
		private readonly ContainerInterface $container,
	) {
	}//end __construct()

	/**
	 * Read the stored pair.
	 *
	 * @param string $credentialId The credential id.
	 *
	 * @return array{accessToken: string, refreshToken: string} The stored pair.
	 *
	 * @throws PassworkSessionException When the credential cannot be read or holds no pair.
	 *
	 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#requirement-a-source-can-log-in-with-a-passwork-session-req-pwk-001
	 */
	public function read(string $credentialId): array {
		try {
			$secret = $this->broker()->resolveInjectable($credentialId, BrokeredCallServiceInterface::APP_ID);
		} catch (PassworkSessionException $exception) {
			throw $exception;
		} catch (Throwable $exception) {
			throw new PassworkSessionException(
				message: 'The Passwork credential could not be read (' . $exception::class . ').'
			);
		}

		if (is_string($secret) === false) {
			throw new PassworkSessionException(
				message: 'The Passwork credential is a host-locked proxy credential; use an inject-only credential.'
			);
		}

		return self::decode(secret: $secret);
	}//end read()

	/**
	 * Write a new pair over the same credential id.
	 *
	 * @param string                                           $credentialId The credential id.
	 * @param array{accessToken: string, refreshToken: string} $pair         The new pair.
	 *
	 * @return void
	 *
	 * @throws PassworkSessionException When the write is refused; the stored pair is then unchanged.
	 *
	 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#requirement-a-source-can-log-in-with-a-passwork-session-req-pwk-001
	 */
	public function write(string $credentialId, array $pair): void {
		$broker = $this->broker();
		if (method_exists($broker, 'rewriteInjectable') === false || class_exists(self::REQUEST_CLASS) === false) {
			throw new PassworkSessionException(
				message: 'The credential write failed: the installed OpenRegister broker cannot rewrite a credential in place.'
			);
		}

		$requestClass = self::REQUEST_CLASS;
		try {
			$broker->rewriteInjectable(
				new $requestClass($credentialId, BrokeredCallServiceInterface::APP_ID),
				json_encode(
					[
						'accessToken'  => $pair['accessToken'],
						'refreshToken' => $pair['refreshToken'],
					],
					JSON_THROW_ON_ERROR
				)
			);
		} catch (Throwable $exception) {
			throw new PassworkSessionException(
				message: 'The credential write failed (' . $exception::class . ').'
			);
		}
	}//end write()

	/**
	 * Decode a stored secret into a pair.
	 *
	 * @param string $secret The stored secret.
	 *
	 * @return array{accessToken: string, refreshToken: string} The pair.
	 *
	 * @throws PassworkSessionException When the secret holds no pair.
	 *
	 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#requirement-a-source-can-log-in-with-a-passwork-session-req-pwk-001
	 */
	public static function decode(string $secret): array {
		$decoded = json_decode($secret, true);
		if (is_array($decoded) === false
			|| is_string($decoded['accessToken'] ?? null) === false
			|| is_string($decoded['refreshToken'] ?? null) === false
			|| $decoded['accessToken'] === ''
			|| $decoded['refreshToken'] === ''
		) {
			throw new PassworkSessionException(
				message: 'The Passwork credential must hold a JSON object with accessToken and refreshToken.'
			);
		}

		return ['accessToken' => $decoded['accessToken'], 'refreshToken' => $decoded['refreshToken']];
	}//end decode()

	/**
	 * The OpenRegister credential broker.
	 *
	 * @return object The broker.
	 *
	 * @throws PassworkSessionException When OpenRegister's broker is not installed.
	 */
	private function broker(): object {
		try {
			return $this->container->get(BrokeredCallService::BROKER_CLASS);
		} catch (Throwable) {
			throw new PassworkSessionException(message: 'The OpenRegister credential broker is not available.');
		}
	}//end broker()
}//end class

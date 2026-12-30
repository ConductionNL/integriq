<?php

/**
 * Disconnects a source from the provider app it registered.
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

use OCA\Integriq\Service\ConnectionStoreInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use RuntimeException;

/**
 * Forgets the credential the registration stored, at the scope it was minted at, clears
 * `configuration.registration.state` and removes the credential reference at
 * `credential.writeTo` when it still points at that credential.
 * The app itself stays at the provider; a broker refusal is reported, never thrown, so
 * the source is disconnected even when the credential could not be removed.
 *
 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
 */
class AppRegistrationDisconnect {
	/**
	 * Constructor.
	 *
	 * @param AppRegistrationCredentials $credentials Removes the credential from the broker.
	 * @param ConnectionStoreInterface   $store       Saves the source.
	 */
	public function __construct(
		private readonly AppRegistrationCredentials $credentials,
		private readonly ConnectionStoreInterface $store,
	) {
	}//end __construct()

	/**
	 * Disconnect the source.
	 *
	 * @param ObjectEntity $source The source that registered an app.
	 *
	 * @return array{disconnected: bool, credentialRemoved: bool, brokerMessage: string}
	 *
	 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
	 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-registered-app-credential-belongs-to-an-organisation-req-par-002
	 */
	public function disconnect(ObjectEntity $source): array {
		$configuration = (array) (((array) $source->getObject())['configuration'] ?? []);
		$registration  = (array) ($configuration['registration'] ?? []);
		$credentialId  = trim((string) ($registration['state']['credentialId'] ?? ''));

		$refusal = $this->forget(state: (array) ($registration['state'] ?? []));

		unset($registration['state']);
		$changes = ['registration' => $registration] + $this->writtenReferenceCleared(configuration: $configuration, credentialId: $credentialId);

		$this->store->updateSource(uuid: (string) $source->getUuid(), changes: ['configuration' => $changes]);

		return ['disconnected' => true, 'credentialRemoved' => ($refusal === ''), 'brokerMessage' => $refusal];
	}//end disconnect()

	/**
	 * The change that clears the credential reference the registration wrote, when it is still the one stored.
	 *
	 * @param array<string, mixed> $configuration The source's configuration.
	 * @param string               $credentialId  The credential that was stored, '' when none.
	 *
	 * @return array<string, array<string, mixed>> The top-level key to replace, or an empty array.
	 *
	 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
	 */
	private function writtenReferenceCleared(array $configuration, string $credentialId): array {
		$registration = (array) ($configuration['registration'] ?? []);
		$path         = explode('.', (string) ($registration['credential']['writeTo'] ?? 'authentication.credential'));
		$top          = $path[0];
		if ($credentialId === '' || $top === '' || $top === 'registration'
			|| self::valueAt(data: $configuration, path: $path) !== ['credentialRef' => ['credentialId' => $credentialId]]
		) {
			return [];
		}

		return [$top => self::without(data: (array) ($configuration[$top] ?? []), path: array_slice($path, 1))];
	}//end writtenReferenceCleared()

	/**
	 * Forget the credential the state names, at the scope it was minted at, answering the broker's refusal or ''.
	 *
	 * A state without a scope was stored before registrations minted organisation credentials: it is personal.
	 *
	 * @param array<string, mixed> $state The registration state.
	 *
	 * @return string
	 */
	private function forget(array $state): string {
		$credentialId = trim((string) ($state['credentialId'] ?? ''));
		if ($credentialId === '') {
			return '';
		}

		try {
			$this->credentials->forget(credentialId: $credentialId, scope: (string) ($state['scope'] ?? 'personal'));
		} catch (RuntimeException $exception) {
			return $exception->getMessage();
		}

		return '';
	}//end forget()

	/**
	 * The value at a dotted path, null when absent.
	 *
	 * @param array<string, mixed> $data The data.
	 * @param list<string>         $path The path segments.
	 *
	 * @return mixed
	 */
	private static function valueAt(array $data, array $path): mixed {
		foreach ($path as $segment) {
			if (is_array($data) === false || array_key_exists($segment, $data) === false) {
				return null;
			}

			$data = $data[$segment];
		}

		return $data;
	}//end valueAt()

	/**
	 * The data with the value at a path removed; an empty path empties it.
	 *
	 * @param array<string, mixed> $data The data.
	 * @param list<string>         $path The path segments below the data.
	 *
	 * @return array<string, mixed>
	 */
	private static function without(array $data, array $path): array {
		if ($path === []) {
			return [];
		}

		$segment = array_shift($path);
		if ($path === []) {
			unset($data[$segment]);
			return $data;
		}

		$data[$segment] = self::without(data: (array) ($data[$segment] ?? []), path: $path);

		return $data;
	}//end without()
}//end class

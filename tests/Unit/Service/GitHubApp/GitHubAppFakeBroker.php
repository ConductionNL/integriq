<?php

/**
 * An in-memory credential broker for the GitHub App connection tests.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\GitHubApp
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

namespace OCA\Integriq\Tests\Unit\Service\GitHubApp;

use RuntimeException;

/**
 * The value-object API of OpenRegister main's broker: mint, read and rewrite, all in memory.
 */
final class GitHubAppFakeBroker {
	/**
	 * The stored secrets by credential id.
	 *
	 * @var array<string, string>
	 */
	public array $secrets = [];

	/**
	 * Every mint, as [mint, options].
	 *
	 * @var list<array{0: object, 1: object}>
	 */
	public array $mints = [];

	/**
	 * The credential id the next mint answers ('' answers an object without an id).
	 *
	 * @var string
	 */
	public string $nextId = 'cred-1';

	/**
	 * Throw on every call when set.
	 *
	 * @var bool
	 */
	public bool $refuse = false;

	/**
	 * The credentials forget() removed, as [id, scope].
	 *
	 * @var array<int, array{0: string, 1: string}>
	 */
	public array $forgotten = [];

	/**
	 * Mint a credential.
	 *
	 * @param object $mint    The name, provider and owner.
	 * @param object $options The apps, secret and scope.
	 *
	 * @return object
	 */
	public function mintCredential(object $mint, object $options): object {
		$this->guard();
		$this->mints[] = [$mint, $options];
		if ($this->nextId === '') {
			return new \stdClass();
		}

		$this->secrets[$this->nextId] = (string) $options->secret();
		$id = $this->nextId;

		return new class($id) {
			/**
			 * @param string $id The id.
			 */
			public function __construct(private readonly string $id) {
			}

			/**
			 * @return string
			 */
			public function getUuid(): string {
				return $this->id;
			}
		};
	}//end mintCredential()

	/**
	 * Read a secret.
	 *
	 * @param string      $credentialId The credential.
	 * @param string      $appId        The app.
	 * @param string|null $userId       The acting user.
	 *
	 * @return string|null
	 */
	public function resolveInjectable(string $credentialId, string $appId, ?string $userId=null): ?string {
		$this->guard();

		return $this->secrets[$credentialId] ?? null;
	}//end resolveInjectable()

	/**
	 * Rewrite a secret in place.
	 *
	 * @param object $request The credential, app and acting user.
	 * @param string $secret  The new secret.
	 *
	 * @return void
	 */
	public function rewriteInjectable(object $request, string $secret): void {
		$this->guard();
		$this->secrets[$request->credentialId] = $secret;
	}//end rewriteInjectable()

	/**
	 * Remove a credential and its secret.
	 *
	 * @param string $credentialId The credential id.
	 * @param string $scope        The scope.
	 *
	 * @return void
	 */
	public function forget(string $credentialId, string $scope): void {
		$this->guard();
		$this->forgotten[] = [$credentialId, $scope];
		unset($this->secrets[$credentialId]);
	}//end forget()

	/**
	 * Throw when refusing.
	 *
	 * @return void
	 */
	private function guard(): void {
		if ($this->refuse === true) {
			throw new RuntimeException(message: 'refused');
		}
	}//end guard()
}//end class

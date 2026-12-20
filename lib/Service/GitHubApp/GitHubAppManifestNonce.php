<?php

/**
 * The one-hour, single-use nonce that ties a GitHub App manifest callback to the administrator who started it.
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

use OCP\IConfig;
use RuntimeException;

/**
 * Issued when an administrator presses Create GitHub App and checked before anything else when GitHub
 * sends the browser back (REQ-GHA-006). Kept as a user preference of that administrator, not in the PHP
 * session, so the check still matches after a Nextcloud login on the way back. Used once; refused when
 * missing, expired or another user's.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
 */
final class GitHubAppManifestNonce {
	/**
	 * How long a nonce is valid, in seconds.
	 */
	public const TTL = 3600;

	/**
	 * The user preference key.
	 */
	private const KEY = 'github_app_manifest_state';

	/**
	 * Constructor.
	 *
	 * @param IConfig $config The config, for the administrator's preference.
	 */
	public function __construct(
		private readonly IConfig $config,
	) {
	}//end __construct()

	/**
	 * Issue a fresh nonce for a user; an earlier one is replaced.
	 *
	 * @param string $userId The administrator.
	 * @param int    $now    The current time.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function issue(string $userId, int $now): string {
		$nonce = bin2hex(random_bytes(32));
		$this->config->setUserValue($userId, 'integriq', self::KEY, json_encode(['nonce' => $nonce, 'expires' => ($now + self::TTL)]));

		return $nonce;
	}//end issue()

	/**
	 * Check and use up a nonce against the current time. The stored nonce is removed whatever the
	 * outcome, except when there is none.
	 *
	 * @param string $userId The administrator the callback arrives for.
	 * @param mixed  $state  The state GitHub handed back.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the state is missing, unknown, another user's or expired.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function consume(string $userId, mixed $state): void {
		if (is_string($state) === false || $state === '') {
			throw new RuntimeException(message: 'The answer from GitHub carries no state. Start again with Create GitHub App.');
		}

		$stored = $this->take(userId: $userId);
		if (hash_equals($stored['nonce'], $state) === false) {
			throw new RuntimeException(message: 'The answer from GitHub does not match the App creation you started. Start again with Create GitHub App.');
		}

		if ($stored['expires'] < time()) {
			throw new RuntimeException(message: 'The App creation started more than an hour ago. Start again with Create GitHub App.');
		}
	}//end consume()

	/**
	 * Read and remove the user's stored nonce.
	 *
	 * @param string $userId The administrator.
	 *
	 * @return array{nonce: string, expires: int}
	 *
	 * @throws RuntimeException When the user has no nonce.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	private function take(string $userId): array {
		$stored = json_decode($this->config->getUserValue($userId, 'integriq', self::KEY, ''), true);
		if (is_array($stored) === false || is_string($stored['nonce'] ?? null) === false) {
			throw new RuntimeException(message: 'No App creation was started by you. Start again with Create GitHub App.');
		}

		$this->config->deleteUserValue($userId, 'integriq', self::KEY);

		return ['nonce' => $stored['nonce'], 'expires' => (int) ($stored['expires'] ?? 0)];
	}//end take()
}//end class

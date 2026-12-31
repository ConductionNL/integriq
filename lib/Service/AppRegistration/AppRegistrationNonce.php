<?php

/**
 * The one-hour nonce of a provider app registration.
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

use OCP\IConfig;
use RuntimeException;

/**
 * Issued when an administrator starts a registration and checked before anything else when the
 * provider sends the browser back. Kept as a user preference per source, not in the PHP session,
 * so the check still matches after a Nextcloud login on the way back. Used once; refused when
 * missing, expired or another user's.
 *
 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
 */
final class AppRegistrationNonce {
	/**
	 * How long a nonce is valid, in seconds.
	 */
	public const TTL = 3600;

	/**
	 * The user preference key prefix, followed by the source uuid.
	 */
	private const KEY = 'app_registration_state_';

	/**
	 * Constructor.
	 *
	 * @param IConfig $config Holds the user preference.
	 */
	public function __construct(
		private readonly IConfig $config,
	) {
	}//end __construct()

	/**
	 * Issue a fresh nonce for a user and source; an earlier one is replaced.
	 *
	 * @param string $userId   The administrator.
	 * @param string $sourceId The source uuid.
	 * @param int    $now      The current Unix time.
	 *
	 * @return string The nonce.
	 *
	 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
	 */
	public function issue(string $userId, string $sourceId, int $now): string {
		$nonce = bin2hex(random_bytes(32));
		$stored = (string) json_encode(['nonce' => $nonce, 'expires' => ($now + self::TTL)]);
		$this->config->setUserValue($userId, 'integriq', self::key(sourceId: $sourceId), $stored);

		return $nonce;
	}//end issue()

	/**
	 * Check and use up a nonce. The stored nonce is removed whatever the outcome, except when there is none.
	 *
	 * @param string $userId   The administrator.
	 * @param string $sourceId The source uuid.
	 * @param mixed  $state    The state the provider sent back.
	 * @param int    $now      The current Unix time.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the state is missing, does not match or has expired.
	 *
	 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
	 */
	public function consume(string $userId, string $sourceId, mixed $state, int $now): void {
		if (is_string($state) === false || $state === '') {
			throw new RuntimeException(message: 'The answer from the provider carries no state. Start the registration again.');
		}

		$stored = json_decode($this->config->getUserValue($userId, 'integriq', self::key(sourceId: $sourceId), ''), true);
		if (is_array($stored) === false || is_string($stored['nonce'] ?? null) === false) {
			throw new RuntimeException(message: 'No registration of this source was started by you. Start the registration again.');
		}

		$this->config->deleteUserValue($userId, 'integriq', self::key(sourceId: $sourceId));
		if (hash_equals($stored['nonce'], $state) === false) {
			throw new RuntimeException(message: 'The answer from the provider does not match the registration you started. Start the registration again.');
		}

		if ((int) ($stored['expires'] ?? 0) < $now) {
			throw new RuntimeException(message: 'The registration started more than an hour ago. Start the registration again.');
		}
	}//end consume()

	/**
	 * The preference key of a source.
	 *
	 * @param string $sourceId The source uuid.
	 *
	 * @return string
	 */
	private static function key(string $sourceId): string {
		return self::KEY.substr(hash('sha256', $sourceId), 0, 32);
	}//end key()
}//end class

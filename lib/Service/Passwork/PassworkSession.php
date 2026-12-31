<?php

/**
 * The `passwork-session` login: a brokered token pair that refreshes once and is written back in place.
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

use GuzzleHttp\ClientInterface;
use OCA\Integriq\Exception\PassworkSessionException;
use OCA\Integriq\Service\Lock\LockPath;
use OCP\Lock\ILockingProvider;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Design D3 of passwork-source, after Passwork's own client (`modules/api_client.py`):
 *
 * - The call runs with `Authorization: Bearer <accessToken>` from the stored pair.
 * - On a token-expired answer the session refreshes ONCE at `POST /api/v1/sessions/refresh`,
 *   with the old access token, the refresh token and the passed `X-Master-Key-Hash`.
 * - The new pair is written over the same credential id BEFORE the call is repeated. A failed
 *   write fails the call naming the write; the call is not repeated and the stored pair stays.
 * - The call is repeated once. A second expiry within one call is returned as it is.
 * - Refreshes on one credential run one at a time: an exclusive lock per credential id, and the
 *   pair is re-read inside it. When another call refreshed meanwhile, its pair is used and
 *   Passwork sees no second refresh (a refresh token is spent on use).
 *
 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#requirement-a-source-can-log-in-with-a-passwork-session-req-pwk-001
 */
final class PassworkSession {
	/**
	 * The authentication type a source declares.
	 */
	public const TYPE = 'passwork-session';

	/**
	 * Passwork's refresh route.
	 */
	public const REFRESH_PATH = '/api/v1/sessions/refresh';

	/**
	 * The header carrying the master key hash, passed through from the calling app.
	 */
	public const MASTER_KEY_HEADER = 'X-Master-Key-Hash';

	/**
	 * The lock prefix; the credential id follows it.
	 */
	private const LOCK_PREFIX = 'integriq/passwork-session/';

	/**
	 * Constructor.
	 *
	 * @param PassworkCredentialStore $store           The token pair under one credential id.
	 * @param ClientInterface         $client          The HTTP client for the refresh call.
	 * @param ILockingProvider|null   $lockingProvider Serialises refreshes per credential; null refreshes unlocked.
	 *
	 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#requirement-a-source-can-log-in-with-a-passwork-session-req-pwk-001
	 */
	public function __construct(
		private readonly PassworkCredentialStore $store,
		private readonly ClientInterface $client,
		private readonly ?ILockingProvider $lockingProvider = null,
	) {
	}//end __construct()

	/**
	 * Run one call with the stored access token, refreshing once on a token-expired answer.
	 *
	 * @param string                                $credentialId  The credential holding the pair.
	 * @param string                                $baseUrl       The Passwork base URL.
	 * @param string                                $masterKeyHash The `X-Master-Key-Hash` the app passed.
	 * @param callable(string): ResponseInterface $send          Sends the call with the given access token.
	 *
	 * @return ResponseInterface The answer of the (repeated) call.
	 *
	 * @throws PassworkSessionException When the pair cannot be read, the refresh fails or the write is refused.
	 *
	 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#requirement-a-source-can-log-in-with-a-passwork-session-req-pwk-001
	 */
	public function call(string $credentialId, string $baseUrl, string $masterKeyHash, callable $send): ResponseInterface {
		$pair     = $this->store->read(credentialId: $credentialId);
		$response = $send($pair['accessToken']);
		if (self::isTokenExpired(response: $response) === false) {
			return $response;
		}

		$fresh = $this->renew(credentialId: $credentialId, baseUrl: $baseUrl, masterKeyHash: $masterKeyHash, expiredAccessToken: $pair['accessToken']);

		return $send($fresh['accessToken']);
	}//end call()

	/**
	 * Renew the pair under the per-credential lock.
	 *
	 * @param string $credentialId       The credential id.
	 * @param string $baseUrl            The Passwork base URL.
	 * @param string $masterKeyHash      The master key hash.
	 * @param string $expiredAccessToken The access token Passwork called expired.
	 *
	 * @return array{accessToken: string, refreshToken: string} The pair to repeat the call with.
	 *
	 * @throws PassworkSessionException When the refresh fails or the write is refused.
	 */
	private function renew(string $credentialId, string $baseUrl, string $masterKeyHash, string $expiredAccessToken): array {
		$path = (new LockPath())->forId(prefix: self::LOCK_PREFIX, id: $credentialId);
		$this->lockingProvider?->acquireLock($path, ILockingProvider::LOCK_EXCLUSIVE);
		try {
			return $this->renewHeld(credentialId: $credentialId, baseUrl: $baseUrl, masterKeyHash: $masterKeyHash, expiredAccessToken: $expiredAccessToken);
		} finally {
			$this->lockingProvider?->releaseLock($path, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}//end renew()

	/**
	 * Renew the pair while the per-credential lock is held.
	 *
	 * Re-reads inside the lock: a call that held it before this one may have
	 * refreshed already, and then that pair is the answer.
	 *
	 * @param string $credentialId       The credential id.
	 * @param string $baseUrl            The Passwork base URL.
	 * @param string $masterKeyHash      The master key hash.
	 * @param string $expiredAccessToken The access token Passwork called expired.
	 *
	 * @return array{accessToken: string, refreshToken: string} The pair to repeat the call with.
	 *
	 * @throws PassworkSessionException When the refresh fails or the write is refused.
	 */
	private function renewHeld(string $credentialId, string $baseUrl, string $masterKeyHash, string $expiredAccessToken): array {
		$current = $this->store->read(credentialId: $credentialId);
		if ($current['accessToken'] !== $expiredAccessToken) {
			return $current;
		}

		$fresh = $this->refresh(baseUrl: $baseUrl, masterKeyHash: $masterKeyHash, pair: $current);
		$this->store->write(credentialId: $credentialId, pair: $fresh);

		return $fresh;
	}//end renewHeld()

	/**
	 * Ask Passwork for a new pair.
	 *
	 * @param string                                           $baseUrl       The Passwork base URL.
	 * @param string                                           $masterKeyHash The master key hash.
	 * @param array{accessToken: string, refreshToken: string} $pair          The expired pair.
	 *
	 * @return array{accessToken: string, refreshToken: string} The new pair.
	 *
	 * @throws PassworkSessionException When Passwork refuses or answers without a pair.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) BrokerPassworkCredentialStore::decode() is the one shared, pure parser of the stored token pair.
	 */
	private function refresh(string $baseUrl, string $masterKeyHash, array $pair): array {
		try {
			$response = $this->client->request(
				'POST',
				rtrim($baseUrl, '/') . self::REFRESH_PATH,
				[
					'headers'     => [
						'Authorization'         => 'Bearer ' . $pair['accessToken'],
						self::MASTER_KEY_HEADER => $masterKeyHash,
						'X-Response-Format'     => 'raw',
						'Accept'                => 'application/json',
					],
					'json'        => ['refreshToken' => $pair['refreshToken']],
					'http_errors' => false,
				]
			);
		} catch (Throwable $exception) {
			throw new PassworkSessionException(
				message: 'The Passwork session refresh failed (' . $exception::class . ').'
			);
		}

		if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
			throw new PassworkSessionException(
				message: 'The Passwork session refresh was refused with HTTP ' . $response->getStatusCode() . '.'
			);
		}

		try {
			return BrokerPassworkCredentialStore::decode(secret: (string) $response->getBody());
		} catch (PassworkSessionException) {
			throw new PassworkSessionException(
				message: 'The Passwork session refresh answered without an accessToken and refreshToken.'
			);
		}
	}//end refresh()

	/**
	 * Whether Passwork called the access token expired.
	 *
	 * A 401 whose body names an expired token. Any other 401 (a wrong master key hash, a revoked
	 * session) is returned to the caller as it is: refreshing cannot fix it.
	 *
	 * @param ResponseInterface $response The answer.
	 *
	 * @return boolean Whether a refresh may help.
	 *
	 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#requirement-a-source-can-log-in-with-a-passwork-session-req-pwk-001
	 */
	public static function isTokenExpired(ResponseInterface $response): bool {
		if ($response->getStatusCode() !== 401) {
			return false;
		}

		$body = $response->getBody();
		if ($body->isSeekable() === true) {
			$body->rewind();
		}

		$text = (string) $body;
		if ($body->isSeekable() === true) {
			$body->rewind();
		}

		return preg_match('/token[\s_-]*expired|expired[\s_-]*token/i', $text) === 1;
	}//end isTokenExpired()
}//end class

<?php

/**
 * The three REQ-PWK-001 scenarios of passwork-source, against a mocked Passwork and broker.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Passwork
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

namespace OCA\Integriq\Tests\Unit\Service\Passwork;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use OCA\Integriq\Exception\PassworkSessionException;
use OCA\Integriq\Service\Passwork\PassworkCredentialStore;
use OCA\Integriq\Service\Passwork\PassworkSession;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;

/**
 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#requirement-a-source-can-log-in-with-a-passwork-session-req-pwk-001
 */
final class PassworkSessionTest extends TestCase {
	private const CREDENTIAL = 'cred-1';

	private const BASE = 'https://passwork.example.test/';

	private const HASH = 'master-hash';

	/**
	 * The stored pair, per credential id.
	 *
	 * @var array<string, array{accessToken: string, refreshToken: string}>
	 */
	private array $stored = [];

	/**
	 * Whether the store refuses writes.
	 */
	private bool $refuseWrites = false;

	/**
	 * Refresh requests Passwork received: [url, headers, json].
	 *
	 * @var list<array{0: string, 1: array, 2: array}>
	 */
	private array $refreshes = [];

	/**
	 * The access token Passwork currently accepts.
	 */
	private string $liveAccessToken = 'access-2';

	/**
	 * Set up a store holding an expired pair.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->stored = [self::CREDENTIAL => ['accessToken' => 'access-1', 'refreshToken' => 'refresh-1']];
		$this->refuseWrites = false;
		$this->refreshes = [];
		$this->liveAccessToken = 'access-2';
	}//end setUp()

	/**
	 * GIVEN a stored expired access token WHEN a call runs THEN one refresh, the new pair stored
	 * under the same id, the call answered; the next call uses the new token without a refresh.
	 *
	 * @return void
	 */
	public function testAnExpiredTokenIsRenewedAndTheCallSucceeds(): void {
		$session = new PassworkSession(store: $this->store(), client: $this->passwork());
		$sent = [];

		$response = $session->call(self::CREDENTIAL, self::BASE, self::HASH, $this->vaults(sent: $sent));

		self::assertSame(200, $response->getStatusCode());
		self::assertSame('{"vaults":[]}', (string)$response->getBody());
		self::assertSame(['access-1', 'access-2'], $sent);
		self::assertSame(['accessToken' => 'access-2', 'refreshToken' => 'refresh-2'], $this->stored[self::CREDENTIAL]);

		self::assertCount(1, $this->refreshes);
		[$url, $headers, $json] = $this->refreshes[0];
		self::assertSame('https://passwork.example.test/api/v1/sessions/refresh', $url);
		self::assertSame('Bearer access-1', $headers['Authorization']);
		self::assertSame(self::HASH, $headers['X-Master-Key-Hash']);
		self::assertSame(['refreshToken' => 'refresh-1'], $json);

		$sent = [];
		$session->call(self::CREDENTIAL, self::BASE, self::HASH, $this->vaults(sent: $sent));
		self::assertSame(['access-2'], $sent);
		self::assertCount(1, $this->refreshes);
	}//end testAnExpiredTokenIsRenewedAndTheCallSucceeds()

	/**
	 * GIVEN a refresh that succeeds while the broker refuses the write WHEN the call runs THEN an
	 * error naming the credential write, the call is not repeated and the stored pair is unchanged.
	 *
	 * @return void
	 */
	public function testAFailedWriteKeepsTheOldPairAndFailsClosed(): void {
		$this->refuseWrites = true;
		$session = new PassworkSession(store: $this->store(), client: $this->passwork());
		$sent = [];

		try {
			$session->call(self::CREDENTIAL, self::BASE, self::HASH, $this->vaults(sent: $sent));
			self::fail('A refused write must fail the call.');
		} catch (PassworkSessionException $exception) {
			self::assertStringContainsString('credential write', $exception->getMessage());
			self::assertStringNotContainsString('access-2', $exception->getMessage());
		}

		self::assertSame(['access-1'], $sent);
		self::assertSame(['accessToken' => 'access-1', 'refreshToken' => 'refresh-1'], $this->stored[self::CREDENTIAL]);
	}//end testAFailedWriteKeepsTheOldPairAndFailsClosed()

	/**
	 * GIVEN two calls on one credential that both meet an expired token WHEN both refresh THEN
	 * Passwork sees one refresh and both calls succeed with the new pair.
	 *
	 * The second call is interleaved inside the first call's lock acquisition: the first call
	 * has already been told its token expired, and finds the pair renewed when it gets the lock.
	 *
	 * @return void
	 */
	public function testTwoCallsExpireTogether(): void {
		$store = $this->store();
		$lock = $this->createMock(ILockingProvider::class);
		$session = new PassworkSession(store: $store, client: $this->passwork(), lockingProvider: $lock);

		$sentB = [];
		$responseB = null;
		$interleaved = false;
		$lock->method('acquireLock')->willReturnCallback(
			function () use (&$interleaved, &$responseB, &$sentB, $session): void {
				if ($interleaved === true) {
					return;
				}

				$interleaved = true;
				$responseB = $session->call(self::CREDENTIAL, self::BASE, self::HASH, $this->vaults(sent: $sentB));
			}
		);
		$lock->expects(self::exactly(2))->method('releaseLock');

		$sentA = [];
		$responseA = $session->call(self::CREDENTIAL, self::BASE, self::HASH, $this->vaults(sent: $sentA));

		self::assertCount(1, $this->refreshes);
		self::assertSame(200, $responseA->getStatusCode());
		self::assertSame(200, $responseB?->getStatusCode());
		self::assertSame(['access-1', 'access-2'], $sentA);
		self::assertSame(['access-1', 'access-2'], $sentB);
		self::assertSame('access-2', $this->stored[self::CREDENTIAL]['accessToken']);
	}//end testTwoCallsExpireTogether()

	/**
	 * A second expiry within one call is returned as it is, never refreshed again.
	 *
	 * @return void
	 */
	public function testASecondExpiryIsNotRefreshedAgain(): void {
		$this->liveAccessToken = 'never';
		$session = new PassworkSession(store: $this->store(), client: $this->passwork());
		$sent = [];

		$response = $session->call(self::CREDENTIAL, self::BASE, self::HASH, $this->vaults(sent: $sent));

		self::assertSame(401, $response->getStatusCode());
		self::assertSame(['access-1', 'access-2'], $sent);
		self::assertCount(1, $this->refreshes);
	}//end testASecondExpiryIsNotRefreshedAgain()

	/**
	 * A 401 that does not name an expired token is not refreshed.
	 *
	 * @return void
	 */
	public function testAnotherUnauthorisedAnswerIsNotRefreshed(): void {
		$session = new PassworkSession(store: $this->store(), client: $this->passwork());

		$response = $session->call(
			self::CREDENTIAL,
			self::BASE,
			self::HASH,
			static fn (string $token): Response => new Response(401, [], '{"code":"invalidMasterKeyHash"}')
		);

		self::assertSame(401, $response->getStatusCode());
		self::assertCount(0, $this->refreshes);
	}//end testAnotherUnauthorisedAnswerIsNotRefreshed()

	/**
	 * A refused refresh fails the call and leaves the stored pair alone.
	 *
	 * @return void
	 */
	public function testARefusedRefreshFailsTheCall(): void {
		$client = $this->createMock(ClientInterface::class);
		$client->method('request')->willReturn(new Response(401, [], '{"code":"refreshTokenExpired"}'));
		$session = new PassworkSession(store: $this->store(), client: $client);
		$sent = [];

		$this->expectException(PassworkSessionException::class);
		$this->expectExceptionMessage('HTTP 401');
		try {
			$session->call(self::CREDENTIAL, self::BASE, self::HASH, $this->vaults(sent: $sent));
		} finally {
			self::assertSame(['access-1'], $sent);
			self::assertSame('access-1', $this->stored[self::CREDENTIAL]['accessToken']);
		}
	}//end testARefusedRefreshFailsTheCall()

	/**
	 * A refresh that cannot reach Passwork fails the call by class only and leaves the stored pair alone.
	 *
	 * @return void
	 */
	public function testAnUnreachableRefreshFailsTheCallByClassOnly(): void {
		$client = $this->createMock(ClientInterface::class);
		$client->method('request')->willThrowException(new \RuntimeException('connection reset: secret-detail'));
		$session = new PassworkSession(store: $this->store(), client: $client);
		$sent = [];

		try {
			$session->call(self::CREDENTIAL, self::BASE, self::HASH, $this->vaults(sent: $sent));
			self::fail('An unreachable refresh must fail the call.');
		} catch (PassworkSessionException $refusal) {
			self::assertSame('The Passwork session refresh failed (RuntimeException).', $refusal->getMessage());
		}

		self::assertSame('access-1', $this->stored[self::CREDENTIAL]['accessToken']);
	}//end testAnUnreachableRefreshFailsTheCallByClassOnly()

	/**
	 * A refresh answer without a usable pair fails the call and stores nothing.
	 *
	 * @return void
	 */
	public function testARefreshAnswerWithoutAPairFailsTheCall(): void {
		$client = $this->createMock(ClientInterface::class);
		$client->method('request')->willReturn(new Response(200, [], '{"accessToken":"access-2"}'));
		$session = new PassworkSession(store: $this->store(), client: $client);
		$sent = [];

		try {
			$session->call(self::CREDENTIAL, self::BASE, self::HASH, $this->vaults(sent: $sent));
			self::fail('A refresh without a pair must fail the call.');
		} catch (PassworkSessionException $refusal) {
			self::assertSame('The Passwork session refresh answered without an accessToken and refreshToken.', $refusal->getMessage());
		}

		self::assertSame(['accessToken' => 'access-1', 'refreshToken' => 'refresh-1'], $this->stored[self::CREDENTIAL]);
	}//end testARefreshAnswerWithoutAPairFailsTheCall()

	/**
	 * Passwork's `GET /api/v1/vaults`: 200 for the live token, token-expired otherwise.
	 *
	 * @param list<string> $sent Collects the access tokens the call was sent with.
	 *
	 * @return callable(string): Response The call.
	 */
	private function vaults(array &$sent): callable {
		return function (string $accessToken) use (&$sent): Response {
			$sent[] = $accessToken;
			if ($accessToken === $this->liveAccessToken) {
				return new Response(200, [], '{"vaults":[]}');
			}

			return new Response(401, [], '{"status":"error","code":"accessTokenExpired"}');
		};
	}//end vaults()

	/**
	 * Passwork's refresh route: spends the refresh token once.
	 *
	 * @return ClientInterface The client.
	 */
	private function passwork(): ClientInterface {
		$client = $this->createMock(ClientInterface::class);
		$client->method('request')->willReturnCallback(
			function (string $method, string $url, array $options): Response {
				$this->refreshes[] = [$url, $options['headers'], $options['json']];
				if (($options['json']['refreshToken'] ?? null) !== 'refresh-1' || count($this->refreshes) > 1) {
					return new Response(401, [], '{"code":"refreshTokenInvalid"}');
				}

				return new Response(200, [], '{"accessToken":"access-2","refreshToken":"refresh-2"}');
			}
		);

		return $client;
	}//end passwork()

	/**
	 * An in-memory broker store.
	 *
	 * @return PassworkCredentialStore The store.
	 */
	private function store(): PassworkCredentialStore {
		$test = $this;

		return new class($test) implements PassworkCredentialStore {
			/**
			 * Constructor.
			 *
			 * @param PassworkSessionTest $test The test holding the state.
			 */
			public function __construct(
				private readonly PassworkSessionTest $test,
			) {
			}//end __construct()

			/**
			 * {@inheritDoc}
			 */
			public function read(string $credentialId): array {
				return $this->test->storedPair(credentialId: $credentialId);
			}//end read()

			/**
			 * {@inheritDoc}
			 */
			public function write(string $credentialId, array $pair): void {
				$this->test->storePair(credentialId: $credentialId, pair: $pair);
			}//end write()
		};
	}//end store()

	/**
	 * The stored pair (store seam).
	 *
	 * @param string $credentialId The credential id.
	 *
	 * @return array{accessToken: string, refreshToken: string} The pair.
	 */
	public function storedPair(string $credentialId): array {
		return $this->stored[$credentialId];
	}//end storedPair()

	/**
	 * Store a pair (store seam), or refuse like a broker that denies the write.
	 *
	 * @param string $credentialId The credential id.
	 * @param array{accessToken: string, refreshToken: string} $pair The pair.
	 *
	 * @return void
	 *
	 * @throws PassworkSessionException When writes are refused.
	 */
	public function storePair(string $credentialId, array $pair): void {
		if ($this->refuseWrites === true) {
			throw new PassworkSessionException(message: 'The credential write failed (CredentialAccessDeniedException).');
		}

		$this->stored[$credentialId] = $pair;
	}//end storePair()
}//end class

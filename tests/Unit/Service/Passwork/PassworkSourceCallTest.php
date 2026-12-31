<?php

/**
 * Unit tests for PassworkSourceCall: which sources it applies to, the 502 answers when the session is missing or the credential id is absent, and the Bearer header and base URL it hands to the Passwork session.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Passwork
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Passwork;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use OCA\Integriq\Service\Passwork\PassworkCredentialStore;
use OCA\Integriq\Service\Passwork\PassworkSession;
use OCA\Integriq\Service\Passwork\PassworkSourceCall;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Service\Passwork\PassworkSourceCall::class)]
class PassworkSourceCallTest extends TestCase {

	/**
	 * Requests the source client sent: [method, url, options].
	 *
	 * @var list<array{0: string, 1: string, 2: array}>
	 */
	private array $sent = [];

	/**
	 * Credential ids the store was read with.
	 *
	 * @var list<string>
	 */
	private array $reads = [];

	protected function setUp(): void {
		$this->sent  = [];
		$this->reads = [];
	}//end setUp()

	public function testAppliesOnlyToAPassworkSessionAuthType(): void {
		$this->assertTrue(PassworkSourceCall::applies(['auth' => 'passwork-session']));
		$this->assertTrue(PassworkSourceCall::applies(['auth' => '  Passwork-Session ']));
		$this->assertFalse(PassworkSourceCall::applies(['auth' => 'basic']));
		$this->assertFalse(PassworkSourceCall::applies(['auth' => ['passwork-session']]));
		$this->assertFalse(PassworkSourceCall::applies([]));
	}//end testAppliesOnlyToAPassworkSessionAuthType()

	public function testWithoutASessionTheCallAnswers502(): void {
		$call = new PassworkSourceCall(session: null, client: $this->client());

		$response = $call->send($this->source(), 'GET', 'https://pw.example.test/api/v1/vaults', []);

		$this->assertSame(502, $response->getStatusCode());
		$this->assertSame('application/json', $response->getHeaderLine('Content-Type'));
		$this->assertStringContainsString('not available', (string) $response->getBody());
		$this->assertSame([], $this->sent);
	}//end testWithoutASessionTheCallAnswers502()

	public function testAMissingCredentialIdAnswers502WithoutReadingTheStore(): void {
		$call = new PassworkSourceCall(session: $this->session(), client: $this->client());

		$response = $call->send(['auth' => 'passwork-session', 'configuration' => ['authentication' => ['credentialId' => '  ']]], 'GET', 'https://pw.example.test/x', []);

		$this->assertSame(502, $response->getStatusCode());
		$this->assertStringContainsString('credentialId', (string) $response->getBody());
		$this->assertSame([], $this->reads);
		$this->assertSame([], $this->sent);
	}//end testAMissingCredentialIdAnswers502WithoutReadingTheStore()

	public function testTheStoredTokenReplacesAnyAuthorizationHeader(): void {
		$call = new PassworkSourceCall(session: $this->session(), client: $this->client());

		$response = $call->send(
			$this->source(),
			'POST',
			'https://pw.example.test/api/v1/vaults',
			['headers' => ['authorization' => 'Basic old', 'X-Master-Key-Hash' => ['hash-1'], 'Accept' => 'application/json'], 'json' => ['a' => 1]]
		);

		$this->assertSame(200, $response->getStatusCode());
		$this->assertSame(['cred-1'], $this->reads);
		$this->assertCount(1, $this->sent);
		[$method, $url, $options] = $this->sent[0];
		$this->assertSame('POST', $method);
		$this->assertSame('https://pw.example.test/api/v1/vaults', $url);
		$this->assertSame(['a' => 1], $options['json']);
		$this->assertSame(
			['X-Master-Key-Hash' => ['hash-1'], 'Accept' => 'application/json', 'Authorization' => 'Bearer access-1'],
			$options['headers']
		);
	}//end testTheStoredTokenReplacesAnyAuthorizationHeader()

	public function testAnExpiredTokenRefreshesAgainstTheUrlOriginWithPortAndTheMasterKeyHash(): void {
		$expired = true;
		$client  = $this->createMock(ClientInterface::class);
		$client->method('request')->willReturnCallback(
			function (string $method, string $url, array $options) use (&$expired): Response {
				$this->sent[] = [$method, $url, $options];
				if ($url === 'https://pw.example.test:8443' . PassworkSession::REFRESH_PATH) {
					return new Response(200, [], '{"accessToken":"access-2","refreshToken":"refresh-2"}');
				}

				if ($expired === true) {
					$expired = false;
					return new Response(401, [], '{"code":"accessTokenExpired"}');
				}

				return new Response(200, [], '{"ok":true}');
			}
		);
		$session = new PassworkSession(store: $this->store(), client: $client);
		$call    = new PassworkSourceCall(session: $session, client: $client);

		$response = $call->send(
			['auth' => 'passwork-session', 'location' => 'not-a-url', 'configuration' => ['authentication' => ['credentialId' => ' cred-1 ']]],
			'GET',
			'https://pw.example.test:8443/api/v1/vaults?x=1',
			['headers' => ['x-master-key-hash' => 'hash-9']]
		);

		$this->assertSame(200, $response->getStatusCode());
		$this->assertCount(3, $this->sent);
		$this->assertSame('https://pw.example.test:8443' . PassworkSession::REFRESH_PATH, $this->sent[1][1]);
		$this->assertSame('hash-9', $this->sent[1][2]['headers'][PassworkSession::MASTER_KEY_HEADER]);
		$this->assertSame('Bearer access-2', $this->sent[2][2]['headers']['Authorization']);
	}//end testAnExpiredTokenRefreshesAgainstTheUrlOriginWithPortAndTheMasterKeyHash()

	public function testAnHttpLocationIsTheRefreshBase(): void {
		$client = $this->createMock(ClientInterface::class);
		$first  = true;
		$client->method('request')->willReturnCallback(
			function (string $method, string $url, array $options) use (&$first): Response {
				$this->sent[] = [$method, $url, $options];
				if (str_ends_with($url, PassworkSession::REFRESH_PATH) === true) {
					return new Response(200, [], '{"accessToken":"access-2","refreshToken":"refresh-2"}');
				}

				if ($first === true) {
					$first = false;
					return new Response(401, [], '{"code":"accessTokenExpired"}');
				}

				return new Response(200, [], '{}');
			}
		);
		$call = new PassworkSourceCall(session: new PassworkSession(store: $this->store(), client: $client), client: $client);

		$call->send($this->source() + ['location' => 'https://vault.example.test'], 'GET', 'https://other.example.test/api', []);

		$this->assertSame('https://vault.example.test' . PassworkSession::REFRESH_PATH, $this->sent[1][1]);
		$this->assertSame('', $this->sent[1][2]['headers'][PassworkSession::MASTER_KEY_HEADER]);
	}//end testAnHttpLocationIsTheRefreshBase()

	/**
	 * A passwork-session source naming credential cred-1.
	 *
	 * @return array The source data.
	 */
	private function source(): array {
		return ['auth' => 'passwork-session', 'configuration' => ['authentication' => ['credentialId' => 'cred-1']]];
	}//end source()

	/**
	 * A session over the in-memory store and the recording client.
	 *
	 * @return PassworkSession The session.
	 */
	private function session(): PassworkSession {
		return new PassworkSession(store: $this->store(), client: $this->client());
	}//end session()

	/**
	 * A store holding access-1 / refresh-1 for every credential.
	 *
	 * @return PassworkCredentialStore The store.
	 */
	private function store(): PassworkCredentialStore {
		$store = $this->createMock(PassworkCredentialStore::class);
		$store->method('read')->willReturnCallback(
			function (string $credentialId): array {
				$this->reads[] = $credentialId;
				return ['accessToken' => 'access-1', 'refreshToken' => 'refresh-1'];
			}
		);
		return $store;
	}//end store()

	/**
	 * A client that records each request and answers 200.
	 *
	 * @return ClientInterface The client.
	 */
	private function client(): ClientInterface {
		$client = $this->createMock(ClientInterface::class);
		$client->method('request')->willReturnCallback(
			function (string $method, string $url, array $options): Response {
				$this->sent[] = [$method, $url, $options];
				return new Response(200, [], '{"vaults":[]}');
			}
		);
		return $client;
	}//end client()
}//end class

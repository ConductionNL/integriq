<?php

/**
 * The signed JWT exchange authentication: a JWT signed with a key from the
 * credential is exchanged for an access token, held until it nearly expires.
 * The provider shapes below are configuration, not code.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Authentication
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/signed-jwt-exchange-authentication/specs/source-authentication/spec.md#requirement-a-source-authenticates-by-a-signed-jwt-token-exchange-req-sja-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Authentication;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use OCA\Integriq\Service\Authentication\SignedJwtExchange;
use OCA\Integriq\Service\AuthenticationService;
use OCA\Integriq\Twig\AuthenticationRuntime;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Twig\Loader\ArrayLoader;

/**
 * Covers the exchange, the cache, both assertion placements and every refusal.
 */
class SignedJwtExchangeTest extends TestCase {
	/**
	 * A fixed clock.
	 */
	private const NOW = 1766300000;

	/**
	 * The generated private key, PEM.
	 *
	 * @var string
	 */
	private static string $privateKey = '';

	/**
	 * The generated public key, PEM.
	 *
	 * @var string
	 */
	private static string $publicKey = '';

	/**
	 * The requests the mock endpoint received.
	 *
	 * @var list<array{request: RequestInterface}>
	 */
	private array $sent = [];

	/**
	 * The current time of the test clock.
	 *
	 * @var int
	 */
	private int $now = self::NOW;

	/**
	 * Generate one RSA key pair for the class.
	 *
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		$pair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		self::assertNotFalse($pair);
		openssl_pkey_export($pair, $private);
		self::$privateKey = (string) $private;
		self::$publicKey  = (string) openssl_pkey_get_details($pair)['key'];
	}//end setUpBeforeClass()

	/**
	 * An installation-token shaped exchange: JWT in the Authorization header, the id in the URL.
	 *
	 * @return array<string, mixed>
	 */
	private static function appInstallationConfig(): array {
		return [
			'type'          => 'signedJwtExchange',
			'credential'    => json_encode(['appId' => '4242', 'installationId' => '99', 'privateKeyPem' => self::$privateKey]),
			'keyField'      => 'privateKeyPem',
			'algorithm'     => 'RS256',
			'claims'        => ['iss' => '{{ credential.appId }}'],
			'tokenEndpoint' => 'https://api.provider.example/app/installations/{{ credential.installationId }}/access_tokens',
			'tokenHeaders'  => ['Accept' => 'application/vnd.provider+json'],
			'tokenPath'     => 'token',
			'expiresPath'   => 'expires_at',
			'expectStatus'  => 201,
			'marginSeconds' => 120,
			'rejectKeyPrefixes' => ['ghp_', 'github_pat_'],
		];
	}//end appInstallationConfig()

	/**
	 * A service account shaped exchange: JWT bearer grant in a form, a relative expiry.
	 *
	 * @return array<string, mixed>
	 */
	private static function serviceAccountConfig(): array {
		return [
			'type'          => 'signedJwtExchange',
			'credential'    => ['client_email' => 'svc@project.example', 'private_key' => self::$privateKey],
			'keyField'      => 'private_key',
			'claims'        => ['iss' => '{{ credential.client_email }}', 'aud' => 'https://oauth.provider.example/token', 'scope' => 'read'],
			'tokenEndpoint' => 'https://oauth.provider.example/token',
			'assertion'     => ['in' => 'form', 'field' => 'assertion', 'form' => ['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer']],
		];
	}//end serviceAccountConfig()

	/**
	 * An exchange over a mock endpoint answering the given responses.
	 *
	 * @param list<Response> $responses The answers, in order.
	 *
	 * @return SignedJwtExchange
	 */
	private function exchange(array $responses): SignedJwtExchange {
		$stack = HandlerStack::create(new MockHandler($responses));
		$stack->push(Middleware::history($this->sent));

		return new SignedJwtExchange(http: new Client(['handler' => $stack]), clock: fn (): int => $this->now);
	}//end exchange()

	/**
	 * The service under test, wired with the exchange.
	 *
	 * @param SignedJwtExchange $exchange The exchange.
	 *
	 * @return AuthenticationService
	 */
	private static function service(SignedJwtExchange $exchange): AuthenticationService {
		return new AuthenticationService(new ArrayLoader([]), $exchange);
	}//end service()

	/**
	 * The claims of a JWT, after checking its signature against the public key.
	 *
	 * @param string $jwt The JWT.
	 *
	 * @return array<string, mixed>
	 */
	private static function verifiedClaims(string $jwt): array {
		[$header, $payload, $signature] = explode('.', $jwt);
		$decode = static fn (string $part): string => (string) base64_decode(strtr($part, '-_', '+/'));
		self::assertSame(1, openssl_verify($header.'.'.$payload, $decode($signature), self::$publicKey, OPENSSL_ALGO_SHA256));
		self::assertSame(['alg' => 'RS256', 'typ' => 'JWT'], json_decode($decode($header), true));

		return (array) json_decode($decode($payload), true);
	}//end verifiedClaims()

	/**
	 * The token comes from the endpoint the configuration names, for a JWT signed with the credential's key.
	 *
	 * @return void
	 */
	public function testMintsATokenWithASignedJwtInTheHeader(): void {
		$service = self::service($this->exchange([new Response(201, [], json_encode(['token' => 'token-1', 'expires_at' => '2025-12-21T08:00:00Z']))]));

		self::assertSame('token-1', $service->fetchSignedJwtExchangeToken(self::appInstallationConfig()));

		$request = $this->sent[0]['request'];
		self::assertSame('POST', $request->getMethod());
		self::assertSame('https://api.provider.example/app/installations/99/access_tokens', (string) $request->getUri());
		self::assertSame('application/vnd.provider+json', $request->getHeaderLine('Accept'));
		$claims = self::verifiedClaims(substr($request->getHeaderLine('Authorization'), strlen('Bearer ')));
		self::assertSame(['iss' => '4242', 'iat' => self::NOW - 60, 'exp' => self::NOW + 540], $claims);
	}//end testMintsATokenWithASignedJwtInTheHeader()

	/**
	 * A held token is reused until the margin before its expiry, then a new one is minted.
	 *
	 * @return void
	 */
	public function testTheTokenIsHeldUntilShortlyBeforeItExpires(): void {
		$expires  = gmdate('Y-m-d\TH:i:s\Z', self::NOW + 3600);
		$exchange = $this->exchange(
			[
				new Response(201, [], json_encode(['token' => 'token-1', 'expires_at' => $expires])),
				new Response(201, [], json_encode(['token' => 'token-2', 'expires_at' => $expires])),
			]
		);
		$service  = self::service($exchange);

		self::assertSame('token-1', $service->fetchSignedJwtExchangeToken(self::appInstallationConfig()));
		$this->now = (self::NOW + 3600 - 121);
		self::assertSame('token-1', $service->fetchSignedJwtExchangeToken(self::appInstallationConfig()));
		self::assertCount(1, $this->sent);

		$this->now = (self::NOW + 3600 - 120);
		self::assertSame('token-2', $service->fetchSignedJwtExchangeToken(self::appInstallationConfig()));
		self::assertCount(2, $this->sent);
	}//end testTheTokenIsHeldUntilShortlyBeforeItExpires()

	/**
	 * A different credential is a different token, never the one held for another.
	 *
	 * @return void
	 */
	public function testTheCacheIsPerExchange(): void {
		$service = self::service(
			$this->exchange(
				[
					new Response(201, [], json_encode(['token' => 'token-1'])),
					new Response(201, [], json_encode(['token' => 'token-2'])),
				]
			)
		);
		$other   = self::appInstallationConfig();
		$other['credential'] = json_encode(['appId' => '4242', 'installationId' => '100', 'privateKeyPem' => self::$privateKey]);

		self::assertSame('token-1', $service->fetchSignedJwtExchangeToken(self::appInstallationConfig()));
		self::assertSame('token-2', $service->fetchSignedJwtExchangeToken($other));
	}//end testTheCacheIsPerExchange()

	/**
	 * The assertion can travel in a form, and a relative `expires_in` is honoured.
	 *
	 * @return void
	 */
	public function testAFormAssertionWithARelativeExpiry(): void {
		$service = self::service(
			$this->exchange(
				[
					new Response(200, [], json_encode(['access_token' => 'token-a', 'expires_in' => 300])),
					new Response(200, [], json_encode(['access_token' => 'token-b', 'expires_in' => 300])),
				]
			)
		);

		self::assertSame('token-a', $service->fetchSignedJwtExchangeToken(self::serviceAccountConfig()));
		parse_str((string) $this->sent[0]['request']->getBody(), $form);
		self::assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $form['grant_type']);
		$claims = self::verifiedClaims((string) $form['assertion']);
		self::assertSame('svc@project.example', $claims['iss']);
		self::assertSame('read', $claims['scope']);
		self::assertSame('', $this->sent[0]['request']->getHeaderLine('Authorization'));

		$this->now = (self::NOW + 240);
		self::assertSame('token-b', $service->fetchSignedJwtExchangeToken(self::serviceAccountConfig()));
	}//end testAFormAssertionWithARelativeExpiry()

	/**
	 * Configurations refused before any call, and the reason given.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public static function refusedBeforeAnyCall(): array {
		$base = static fn (array $change): array => array_merge(self::appInstallationConfig(), $change);

		return [
			'another type'          => [['type' => 'oauth'], 'not of type signedJwtExchange'],
			'unsupported algorithm' => [['algorithm' => 'HS256'], 'Algorithm not supported'],
			'no key'                => [['credential' => json_encode(['appId' => '1'])], 'no readable private key'],
			'a personal token'      => [['credential' => 'ghp_abcdef'], 'does not accept as its key'],
			'no endpoint'           => [['tokenEndpoint' => ''], 'needs a tokenEndpoint'],
			'plain http endpoint'   => [['tokenEndpoint' => 'http://api.provider.example/token'], 'only https is permitted'],
			'loopback endpoint'     => [['tokenEndpoint' => 'https://127.0.0.1/token'], 'loopback'],
			'broken credential'     => [['credential' => '{not json'], 'not valid JSON'],
		];
	}//end refusedBeforeAnyCall()

	/**
	 * A configuration that cannot work is refused with its reason and nothing is sent.
	 *
	 * @param array<string, mixed> $change   The change to the working configuration.
	 * @param string               $expected Part of the refusal.
	 *
	 * @return void
	 *
	 * @dataProvider refusedBeforeAnyCall
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('refusedBeforeAnyCall')]
	public function testAnUnusableConfigurationIsRefused(array $change, string $expected): void {
		$service = self::service($this->exchange([new Response(201, [], json_encode(['token' => 'never']))]));

		try {
			$service->fetchSignedJwtExchangeToken(array_merge(self::appInstallationConfig(), $change));
			self::fail('The configuration was accepted.');
		} catch (BadRequestException $exception) {
			self::assertStringContainsString($expected, $exception->getMessage());
			self::assertStringNotContainsString('PRIVATE KEY', $exception->getMessage());
		}

		self::assertSame([], $this->sent);
	}//end testAnUnusableConfigurationIsRefused()

	/**
	 * Answers that carry no usable token, and the reason given.
	 *
	 * @return array<string, array{0: Response, 1: string}>
	 */
	public static function refusedAnswers(): array {
		return [
			'refused'         => [new Response(401, [], '{}'), 'HTTP 401'],
			'wrong status'    => [new Response(200, [], json_encode(['token' => 't'])), 'HTTP 200'],
			'not json'        => [new Response(201, [], 'oops'), 'without JSON'],
			'no token'        => [new Response(201, [], json_encode(['expires_at' => 'x'])), 'without a token'],
		];
	}//end refusedAnswers()

	/**
	 * An answer without a token is an error, and no token is held.
	 *
	 * @param Response $answer   The endpoint's answer.
	 * @param string   $expected Part of the refusal.
	 *
	 * @return void
	 *
	 * @dataProvider refusedAnswers
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('refusedAnswers')]
	public function testAnAnswerWithoutATokenIsAnError(Response $answer, string $expected): void {
		$this->expectException(BadRequestException::class);
		$this->expectExceptionMessage($expected);

		self::service($this->exchange([$answer]))->fetchSignedJwtExchangeToken(self::appInstallationConfig());
	}//end testAnAnswerWithoutATokenIsAnError()

	/**
	 * The Twig function reads the source's authentication block.
	 *
	 * @return void
	 */
	public function testTheTwigFunctionUsesTheSourceAuthentication(): void {
		$service = self::service($this->exchange([new Response(201, [], json_encode(['token' => 'token-1']))]));
		$runtime = new AuthenticationRuntime($service);

		$token = $runtime->signedJwtExchangeToken(source: ['configuration' => ['authentication' => self::appInstallationConfig()]]);

		self::assertSame('token-1', $token);
	}//end testTheTwigFunctionUsesTheSourceAuthentication()
}//end class

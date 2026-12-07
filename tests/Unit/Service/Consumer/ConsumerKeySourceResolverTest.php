<?php

/**
 * Unit tests for ConsumerKeySourceResolver called directly: the key source
 * and issuer read from a consumer's configuration, and every refusal on the
 * way from a token header and payload to the published key's PEM. Only the
 * outbound fetch is faked.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Consumer
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-28-access-oauth-and-token-validation/specs/authorization-jwt/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Consumer;

use OCA\Integriq\Exception\AuthenticationException;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\Consumer\ConsumerKeySourceResolver;
use OCA\Integriq\Service\Jwks\JwksLookup;
use OCA\Integriq\Service\Jwks\JwksResolver;
use OCA\Integriq\Service\Jwks\JwksResolverProfile;
use OCA\Integriq\Tests\Helpers\ArrayCache;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The key source resolver, directly.
 */
#[CoversClass(ConsumerKeySourceResolver::class)]
#[UsesClass(JwksResolver::class)]
#[UsesClass(JwksLookup::class)]
#[UsesClass(JwksResolverProfile::class)]
#[UsesClass(AuthenticationException::class)]
final class ConsumerKeySourceResolverTest extends TestCase {

	private const ISSUER = 'https://login.example.nl/realms/gemeente';

	private const JWKS_URI = 'https://keys.example.nl/jwks.json';

	/**
	 * The RSA signing key, made once.
	 *
	 * @var \OpenSSLAsymmetricKey|null
	 */
	private static ?\OpenSSLAsymmetricKey $key = null;

	/**
	 * The documents served, by URL; a missing URL answers 404.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $served = [];

	/**
	 * The URLs fetched, in order.
	 *
	 * @var array<int, string>
	 */
	private array $fetched = [];

	/**
	 * The resolver's cache.
	 *
	 * @var ArrayCache
	 */
	private ArrayCache $cache;

	/**
	 * Reset state.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->fetched = [];
		$this->cache = new ArrayCache();
		$this->served = [
			self::JWKS_URI => ['keys' => [self::rsaJwk(kid: 'k1', alg: 'RS256')]],
			self::ISSUER . '/.well-known/openid-configuration' => ['issuer' => self::ISSUER, 'jwks_uri' => self::JWKS_URI],
		];
	}//end setUp()

	/**
	 * Base64url without padding.
	 *
	 * @param string $raw The bytes.
	 *
	 * @return string
	 */
	private static function b64(string $raw): string {
		return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
	}//end b64()

	/**
	 * The RSA key.
	 *
	 * @return \OpenSSLAsymmetricKey
	 */
	private static function key(): \OpenSSLAsymmetricKey {
		if (self::$key === null) {
			self::$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		}

		return self::$key;
	}//end key()

	/**
	 * The public JWK of the RSA key.
	 *
	 * @param string      $kid The kid.
	 * @param string|null $alg The alg, or null to leave it out.
	 *
	 * @return array<string, string>
	 */
	private static function rsaJwk(string $kid, ?string $alg): array {
		$rsa = openssl_pkey_get_details(self::key())['rsa'];
		$jwk = ['kty' => 'RSA', 'kid' => $kid, 'use' => 'sig', 'n' => self::b64($rsa['n']), 'e' => self::b64($rsa['e'])];
		if ($alg !== null) {
			$jwk['alg'] = $alg;
		}

		return $jwk;
	}//end rsaJwk()

	/**
	 * A resolver over this test's cache and served documents.
	 *
	 * @return ConsumerKeySourceResolver
	 */
	private function resolver(): ConsumerKeySourceResolver {
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->expects($this->once())->method('createDistributed')->with(ConsumerKeySourceResolver::CACHE_NAMESPACE)->willReturn($this->cache);
		$callService = $this->createMock(CallService::class);
		$callService->method('call')->willReturnCallback(
			function (ObjectEntity $source, string $endpoint): ObjectEntity {
				$url = $source->getObject()['location'] . $endpoint;
				$this->fetched[] = $url;
				$log = new ObjectEntity();
				if (isset($this->served[$url]) === false) {
					$log->setObject(['response' => ['statusCode' => 404, 'body' => '']]);
					return $log;
				}

				$log->setObject(['response' => ['statusCode' => 200, 'body' => json_encode($this->served[$url])]]);
				return $log;
			}
		);

		return new ConsumerKeySourceResolver(cacheFactory: $cacheFactory, callService: $callService, logger: new NullLogger());
	}//end resolver()

	/**
	 * The refusal reason of a resolution, or the resulting configuration.
	 *
	 * @param array<string, mixed> $configuration The consumer's configuration.
	 * @param array<string, mixed> $header        The token header.
	 * @param array<string, mixed> $payload       The token payload.
	 *
	 * @return string|array<string, mixed>
	 */
	private function outcome(array $configuration, array $header = ['alg' => 'RS256', 'kid' => 'k1'], array $payload = []): string|array {
		try {
			return $this->resolver()->configurationFor(consumerUuid: 'c-1', configuration: $configuration, header: $header, payload: $payload);
		} catch (AuthenticationException $exception) {
			$this->assertSame('The token could not be validated', $exception->getMessage());
			return (string) $exception->getDetails()['reason'];
		}
	}//end outcome()

	/**
	 * The key source defaults to static and is read trimmed and in lower case.
	 *
	 * @return void
	 */
	public function testTheKeySourceIsReadFromTheConfiguration(): void {
		$this->assertSame('static', ConsumerKeySourceResolver::keySourceOf(configuration: []));
		$this->assertSame('static', ConsumerKeySourceResolver::keySourceOf(configuration: ['keySource' => '  ']));
		$this->assertSame('static', ConsumerKeySourceResolver::keySourceOf(configuration: ['keySource' => 7]));
		$this->assertSame('oidc', ConsumerKeySourceResolver::keySourceOf(configuration: ['keySource' => ' OIDC ']));
	}//end testTheKeySourceIsReadFromTheConfiguration()

	/**
	 * The configured issuer is `issuer` for jwks and `issuerUrl` for oidc, without its trailing slash; static has none.
	 *
	 * @return void
	 */
	public function testTheConfiguredIssuerDependsOnTheKeySource(): void {
		$this->assertSame(self::ISSUER, ConsumerKeySourceResolver::configuredIssuerOf(configuration: ['keySource' => 'jwks', 'issuer' => ' ' . self::ISSUER . '/ ']));
		$this->assertSame(self::ISSUER, ConsumerKeySourceResolver::configuredIssuerOf(configuration: ['keySource' => 'oidc', 'issuerUrl' => self::ISSUER, 'issuer' => 'ignored']));
		$this->assertNull(ConsumerKeySourceResolver::configuredIssuerOf(configuration: ['keySource' => 'oidc', 'issuer' => self::ISSUER]));
		$this->assertNull(ConsumerKeySourceResolver::configuredIssuerOf(configuration: ['keySource' => 'jwks', 'issuer' => ' ']));
		$this->assertNull(ConsumerKeySourceResolver::configuredIssuerOf(configuration: ['issuer' => self::ISSUER]));
	}//end testTheConfiguredIssuerDependsOnTheKeySource()

	/**
	 * A static consumer's configuration is returned untouched, without a fetch.
	 *
	 * @return void
	 */
	public function testAStaticConfigurationIsReturnedAsIs(): void {
		$configuration = ['algorithm' => 'HS256', 'secret' => 's'];

		$this->assertSame($configuration, $this->outcome(configuration: $configuration, header: []));
		$this->assertSame([], $this->fetched);
	}//end testAStaticConfigurationIsReturnedAsIs()

	/**
	 * A jwks consumer gets the token's algorithm and the published key as PEM, merged into its configuration.
	 *
	 * @return void
	 */
	public function testAJwksConsumerGetsThePublishedKeyAsPem(): void {
		$result = $this->outcome(configuration: ['keySource' => 'jwks', 'jwksUri' => self::JWKS_URI, 'extra' => 1]);

		$this->assertIsArray($result);
		$this->assertSame('RS256', $result['algorithm']);
		$this->assertSame(1, $result['extra']);
		$this->assertSame(openssl_pkey_get_details(self::key())['key'], openssl_pkey_get_details(openssl_pkey_get_public($result['publicKey']))['key']);
		$this->assertSame([self::JWKS_URI], $this->fetched);
	}//end testAJwksConsumerGetsThePublishedKeyAsPem()

	/**
	 * The header must name an accepted algorithm and a kid, and the key source must be a known one.
	 *
	 * @return void
	 */
	public function testTheHeaderAndKeySourceAreChecked(): void {
		$jwks = ['keySource' => 'jwks', 'jwksUri' => self::JWKS_URI];

		$this->assertSame('The consumer names an unknown key source', $this->outcome(configuration: ['keySource' => 'x509']));
		$this->assertSame('The token algorithm  is not accepted for a published key set; only RS and PS algorithms are', $this->outcome(configuration: $jwks, header: ['alg' => ['RS256'], 'kid' => 'k1']));
		$this->assertSame('The token algorithm none is not accepted for a published key set; only RS and PS algorithms are', $this->outcome(configuration: $jwks, header: ['alg' => 'none', 'kid' => 'k1']));
		$this->assertSame('The token names no key id (kid), so no key of the published set can be chosen', $this->outcome(configuration: $jwks, header: ['alg' => 'PS256']));
		$this->assertSame('The token names no key id (kid), so no key of the published set can be chosen', $this->outcome(configuration: $jwks, header: ['alg' => 'PS256', 'kid' => 5]));
		$this->assertSame('The consumer has no JWKS address configured', $this->outcome(configuration: ['keySource' => 'jwks']));
		$this->assertSame([], $this->fetched);
	}//end testTheHeaderAndKeySourceAreChecked()

	/**
	 * The published key must be an RSA key that can be read, for the token's algorithm, under the kid the token names.
	 *
	 * @return void
	 */
	public function testThePublishedKeyMustBeAReadableRsaKey(): void {
		$jwks = ['keySource' => 'jwks', 'jwksUri' => self::JWKS_URI];

		$this->served[self::JWKS_URI] = ['keys' => [['kty' => 'EC', 'kid' => 'k1', 'crv' => 'P-256', 'x' => self::b64(str_repeat('x', 32)), 'y' => self::b64(str_repeat('y', 32))]]];
		$this->assertSame('The published key is not an RSA key', $this->outcome(configuration: $jwks));

		$this->setUp();
		$this->served[self::JWKS_URI] = ['keys' => [['kty' => 'RSA', 'kid' => 'k1', 'n' => '', 'e' => '']]];
		$this->assertSame('The published key could not be read', $this->outcome(configuration: $jwks));

		$this->setUp();
		$this->served[self::JWKS_URI] = ['keys' => [self::rsaJwk(kid: 'k1', alg: 'RS512')]];
		$this->assertSame('The token algorithm does not match the key\'s algorithm', $this->outcome(configuration: $jwks));

		$this->setUp();
		$this->assertSame('The key the token names was not found in the issuer\'s published key set', $this->outcome(configuration: $jwks, header: ['alg' => 'RS256', 'kid' => 'k9']));

		$this->setUp();
		$this->served[self::JWKS_URI] = ['keys' => [self::rsaJwk(kid: 'k1', alg: null)]];
		$this->assertSame('PS384', $this->outcome(configuration: $jwks, header: ['alg' => 'PS384', 'kid' => 'k1'])['algorithm']);
	}//end testThePublishedKeyMustBeAReadableRsaKey()

	/**
	 * An oidc consumer reads the discovery document once, caches it, and checks the token issuer against it.
	 *
	 * @return void
	 */
	public function testAnOidcConsumerUsesTheCachedDiscovery(): void {
		$oidc = ['keySource' => 'oidc', 'issuerUrl' => self::ISSUER . '/', 'audience' => 'integriq'];
		$payload = ['iss' => self::ISSUER, 'aud' => 'integriq'];

		$this->assertIsArray($this->outcome(configuration: $oidc, payload: $payload));
		$this->assertSame([self::ISSUER . '/.well-known/openid-configuration', self::JWKS_URI], $this->fetched);
		$this->assertSame(
			['configured' => self::ISSUER, 'issuer' => self::ISSUER, 'jwks_uri' => self::JWKS_URI],
			json_decode($this->cache->store['oidc:c-1'], true)
		);

		$this->assertSame('The token issuer does not match the provider\'s issuer', $this->outcome(configuration: $oidc, payload: ['iss' => 'https://evil.example'] + $payload));
		$this->assertCount(2, $this->fetched, 'the discovery came from the cache');
	}//end testAnOidcConsumerUsesTheCachedDiscovery()

	/**
	 * A cached discovery for another configured issuer is not used, and is replaced.
	 *
	 * @return void
	 */
	public function testACachedDiscoveryForAnotherIssuerIsRefetched(): void {
		$this->cache->set('oidc:c-1', json_encode(['configured' => 'https://old.example', 'issuer' => 'https://old.example', 'jwks_uri' => 'https://old.example/keys']));

		$result = $this->outcome(configuration: ['keySource' => 'oidc', 'issuerUrl' => self::ISSUER, 'audience' => 'integriq'], payload: ['iss' => self::ISSUER, 'aud' => ['integriq']]);

		$this->assertIsArray($result);
		$this->assertSame(self::ISSUER . '/.well-known/openid-configuration', $this->fetched[0]);
		$this->assertSame(self::ISSUER, json_decode($this->cache->store['oidc:c-1'], true)['configured']);
	}//end testACachedDiscoveryForAnotherIssuerIsRefetched()

	/**
	 * An oidc consumer without an issuer URL, or whose discovery document is unreadable or incomplete, is refused.
	 *
	 * @return void
	 */
	public function testAnOidcConsumerNeedsAReadableDiscovery(): void {
		$this->assertSame('The consumer has no OpenID Connect issuer URL configured', $this->outcome(configuration: ['keySource' => 'oidc']));
		$this->assertSame([], $this->fetched);

		$this->served[self::ISSUER . '/.well-known/openid-configuration'] = ['issuer' => self::ISSUER];
		$this->assertSame('The OpenID Connect provider\'s discovery document could not be read', $this->outcome(configuration: ['keySource' => 'oidc', 'issuerUrl' => self::ISSUER]));

		unset($this->served[self::ISSUER . '/.well-known/openid-configuration']);
		$this->assertSame('The OpenID Connect provider\'s discovery document could not be read', $this->outcome(configuration: ['keySource' => 'oidc', 'issuerUrl' => self::ISSUER]));
		$this->assertArrayNotHasKey('oidc:c-1', $this->cache->store);
	}//end testAnOidcConsumerNeedsAReadableDiscovery()

	/**
	 * An oidc consumer without an audience is refused.
	 *
	 * @return void
	 */
	public function testAnOidcConsumerNeedsAnAudience(): void {
		$this->assertSame(
			'The consumer has no audience configured for its OpenID Connect provider',
			$this->outcome(configuration: ['keySource' => 'oidc', 'issuerUrl' => self::ISSUER], payload: ['iss' => self::ISSUER, 'aud' => 'integriq'])
		);
	}//end testAnOidcConsumerNeedsAnAudience()

	/**
	 * Required claims that are not a list are ignored; listed ones must be present, or equal when a value is given.
	 *
	 * @return void
	 */
	public function testRequiredClaims(): void {
		$jwks = ['keySource' => 'jwks', 'jwksUri' => self::JWKS_URI];

		$this->assertIsArray($this->outcome(configuration: $jwks + ['requiredClaims' => 'azp']));
		$this->assertSame('The token lacks the required claim azp', $this->outcome(configuration: $jwks + ['requiredClaims' => ['azp' => 'zs']], payload: ['azp' => 'other']));
		$this->assertSame('The token lacks the required claim sub', $this->outcome(configuration: $jwks + ['requiredClaims' => ['sub']], payload: ['azp' => 'zs']));
		$this->assertIsArray($this->outcome(configuration: $jwks + ['requiredClaims' => ['sub', 'azp' => 'zs']], payload: ['azp' => 'zs', 'sub' => null]));
	}//end testRequiredClaims()

	/**
	 * A jwks consumer with an audience checks it; a payload `aud` that is neither string nor list is refused.
	 *
	 * @return void
	 */
	public function testAJwksAudienceIsCheckedWhenConfigured(): void {
		$jwks = ['keySource' => 'jwks', 'jwksUri' => self::JWKS_URI, 'audience' => 'integriq'];

		$this->assertSame('The token audience does not include integriq', $this->outcome(configuration: $jwks));
		$this->assertSame('The token audience does not include integriq', $this->outcome(configuration: $jwks, payload: ['aud' => 5]));
		$this->assertIsArray($this->outcome(configuration: $jwks, payload: ['aud' => 'integriq']));
	}//end testAJwksAudienceIsCheckedWhenConfigured()
}//end class

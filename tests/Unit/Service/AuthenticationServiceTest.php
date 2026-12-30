<?php

/**
 * Unit tests for AuthenticationService — WS-Security UsernameToken coverage
 * and JWT private-key temp-file hygiene (secret-hygiene).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/stuf-adapter/spec.md#requirement-ws-security-usernametoken-authentication-req-stuf-012
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

// getRSJWK()'s temp-file calls (tempnam/chmod in OCA\Integriq\Service,
// made by PemKeyFile) are observed through the shared pass-through shadows in
// tests/Support/function-shadows/OCA.Integriq.Service.php: getRSJWK() deletes
// its temp file in a `finally` block, so the file is otherwise unobservable
// from a black-box test (secret-hygiene TC-14/TC-15).

namespace OCA\Integriq\Tests\Unit\Service {

	use OCA\Integriq\Service\AuthenticationService;
	use OCA\Integriq\Tests\Support\FunctionShadow;
	use PHPUnit\Framework\TestCase;
	use Symfony\Component\HttpFoundation\Exception\BadRequestException;
	use Twig\Loader\ArrayLoader;

	/**
	 * Tests for `AuthenticationService::buildWsSecurityHeader()` (REQ-STUF-012)
	 * and `AuthenticationService::fetchJWTToken()`/`getRSJWK()` private-key
	 * temp-file hygiene (secret-hygiene TC-14/TC-15).
	 *
	 * The `PasswordDigest` assertions do not merely check "a non-empty string is
	 * present" — they extract the actual nonce/created values the method
	 * produced from the returned XML and independently recompute
	 * `Base64(SHA1(rawNonce + Created + Password))` per the WS-Security
	 * UsernameToken 1.0 profile, then assert the method's own digest matches
	 * that hand-computed value. This proves the formula, not just its presence.
	 *
	 * @spec openspec/specs/stuf-adapter/spec.md#requirement-ws-security-usernametoken-authentication-req-stuf-012
	 */
	class AuthenticationServiceTest extends TestCase {

		/**
		 * @var AuthenticationService
		 */
		private AuthenticationService $service;

		/**
		 * Set up test fixtures.
		 *
		 * @return void
		 */
		protected function setUp(): void {
			parent::setUp();

			$this->service = new AuthenticationService(new ArrayLoader([]));

			// Spy on getRSJWK()'s temp-file calls (PemKeyFile, same namespace)
			// through the shared shadows; every call reaches the real function
			// unless a test sets __oc_tempnam_fail.
			$GLOBALS['__oc_tempnam_spy_calls'] = [];
			$GLOBALS['__oc_chmod_spy_calls'] = [];
			$GLOBALS['__oc_tempnam_fail'] = false;
			FunctionShadow::override(
				'tempnam',
				static function (array $args, callable $real): string|false {
					if ($GLOBALS['__oc_tempnam_fail'] === true) {
						return false;
					}

					$result = $real(...$args);
					$GLOBALS['__oc_tempnam_spy_calls'][] = $result;

					return $result;
				}
			);
			FunctionShadow::override(
				'chmod',
				static function (array $args, callable $real): bool {
					$GLOBALS['__oc_chmod_spy_calls'][] = ['filename' => $args[0], 'permissions' => $args[1]];

					return $real(...$args);
				}
			);

		}//end setUp()

		/**
		 * Drop the spies.
		 *
		 * @return void
		 */
		protected function tearDown(): void {
			FunctionShadow::reset();
			parent::tearDown();
		}//end tearDown()

		/**
		 * REQ-STUF-012 scenario "UsernameToken header added to SOAP request":
		 * the returned XML fragment contains a `wsse:Security` header with a
		 * `wsse:UsernameToken` carrying the configured username.
		 *
		 * @spec openspec/specs/stuf-adapter/spec.md#scenario-usernametoken-header-added-to-soap-request
		 *
		 * @return void
		 */
		public function testUsernameTokenHeaderStructureAndUsername(): void {
			$xml = $this->service->buildWsSecurityHeader(
				[
					'username' => 'stuf-gebruiker',
					'password' => 'stuf-wachtwoord',
				]
			);

			$this->assertStringContainsString('<wsse:Security', $xml);
			$this->assertStringContainsString('<wsse:UsernameToken>', $xml);
			$this->assertStringContainsString('<wsse:Username>stuf-gebruiker</wsse:Username>', $xml);
			$this->assertStringContainsString('<wsse:Nonce>', $xml);
			$this->assertStringContainsString('<wsu:Created>', $xml);

		}//end testUsernameTokenHeaderStructureAndUsername()

		/**
		 * REQ-STUF-012 scenario "PasswordDigest hashing applied": the digest is
		 * verified against an independently, hand-computed
		 * `Base64(SHA1(rawNonce + Created + Password))` value derived from the
		 * nonce/created the method itself emitted — not just checked for
		 * non-emptiness.
		 *
		 * @spec openspec/specs/stuf-adapter/spec.md#scenario-passworddigest-hashing-applied
		 *
		 * @return void
		 */
		public function testPasswordDigestMatchesHandComputedFormula(): void {
			$password = 'stuf-wachtwoord';

			$xml = $this->service->buildWsSecurityHeader(
				[
					'username' => 'stuf-gebruiker',
					'password' => $password,
					'passwordType' => 'PasswordDigest',
				]
			);

			$this->assertStringContainsString('Type="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-username-token-profile-1.0#PasswordDigest"', $xml);

			$nonce = $this->extractElement($xml, 'wsse:Nonce');
			$created = $this->extractElement($xml, 'wsu:Created');
			$digest = $this->extractPasswordValue($xml);

			$this->assertNotEmpty($nonce);
			$this->assertNotEmpty($created);
			$this->assertNotEmpty($digest);

			// Hand-computed per the WS-Security UsernameToken 1.0 profile:
			// PasswordDigest = Base64(SHA1(rawNonce + Created + Password)).
			$expectedDigest = base64_encode(sha1(base64_decode($nonce) . $created . $password, true));

			$this->assertSame($expectedDigest, $digest);

		}//end testPasswordDigestMatchesHandComputedFormula()

		/**
		 * Two calls to `buildWsSecurityHeader()` with PasswordDigest MUST produce
		 * different nonces (and therefore different digests), proving the nonce
		 * is genuinely randomized per call and not a fixed/reused value.
		 *
		 * @return void
		 */
		public function testPasswordDigestNonceIsRandomizedPerCall(): void {
			$config = [
				'username' => 'stuf-gebruiker',
				'password' => 'stuf-wachtwoord',
				'passwordType' => 'PasswordDigest',
			];

			$first = $this->service->buildWsSecurityHeader($config);
			$second = $this->service->buildWsSecurityHeader($config);

			$this->assertNotSame(
				$this->extractElement($first, 'wsse:Nonce'),
				$this->extractElement($second, 'wsse:Nonce')
			);

		}//end testPasswordDigestNonceIsRandomizedPerCall()

		/**
		 * REQ-STUF-012 scenario "PasswordText included as plaintext": the exact,
		 * unmodified plaintext password is present in the `wsse:Password`
		 * element.
		 *
		 * @spec openspec/specs/stuf-adapter/spec.md#scenario-passwordtext-included-as-plaintext
		 *
		 * @return void
		 */
		public function testPasswordTextIncludesPlaintextUnmodified(): void {
			$password = 'plain-text-secret!';

			$xml = $this->service->buildWsSecurityHeader(
				[
					'username' => 'stuf-gebruiker',
					'password' => $password,
					'passwordType' => 'PasswordText',
				]
			);

			$this->assertStringContainsString('Type="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-username-token-profile-1.0#PasswordText"', $xml);
			$this->assertSame($password, $this->extractPasswordValue($xml));

		}//end testPasswordTextIncludesPlaintextUnmodified()

		/**
		 * Defaulting `passwordType` (omitted) MUST behave as `PasswordText`, per
		 * the method's own docblock default.
		 *
		 * @return void
		 */
		public function testDefaultPasswordTypeIsPasswordText(): void {
			$xml = $this->service->buildWsSecurityHeader(
				[
					'username' => 'stuf-gebruiker',
					'password' => 'default-mode-secret',
				]
			);

			$this->assertStringContainsString('#PasswordText', $xml);
			$this->assertSame('default-mode-secret', $this->extractPasswordValue($xml));

		}//end testDefaultPasswordTypeIsPasswordText()

		/**
		 * Missing username or password MUST fail closed with a
		 * `BadRequestException` rather than emitting a header with an empty
		 * credential.
		 *
		 * @return void
		 */
		public function testMissingCredentialsThrows(): void {
			$this->expectException(BadRequestException::class);

			$this->service->buildWsSecurityHeader(['username' => 'only-username']);

		}//end testMissingCredentialsThrows()

		/**
		 * Special XML characters in the username are escaped, so a maliciously
		 * or accidentally XML-unsafe username cannot break out of the
		 * `wsse:Username` element.
		 *
		 * @return void
		 */
		public function testUsernameIsXmlEscaped(): void {
			$xml = $this->service->buildWsSecurityHeader(
				[
					'username' => 'a&b<c>',
					'password' => 'irrelevant',
				]
			);

			$this->assertStringContainsString('<wsse:Username>a&amp;b&lt;c&gt;</wsse:Username>', $xml);
			$this->assertStringNotContainsString('<wsse:Username>a&b<c></wsse:Username>', $xml);

		}//end testUsernameIsXmlEscaped()

		/**
		 * Extract the text content of the first occurrence of a simple XML
		 * element by tag name (test helper — the fragment is a flat, known
		 * shape so a regex is sufficient and avoids pulling in a full XML
		 * parser dependency just for assertions).
		 *
		 * @param string $xml The XML fragment.
		 * @param string $tag The element tag name (e.g. `wsse:Nonce`).
		 *
		 * @return string The element's text content.
		 */
		private function extractElement(string $xml, string $tag): string {
			$pattern = '#<' . preg_quote($tag, '#') . '>(.*?)</' . preg_quote($tag, '#') . '>#';
			$matches = [];
			preg_match($pattern, $xml, $matches);

			return ($matches[1] ?? '');
		}//end extractElement()

		/**
		 * Extract the `wsse:Password` element's text content, ignoring its
		 * `Type` attribute.
		 *
		 * @param string $xml The XML fragment.
		 *
		 * @return string The password element's text content.
		 */
		private function extractPasswordValue(string $xml): string {
			$matches = [];
			preg_match('#<wsse:Password Type="[^"]*">(.*?)</wsse:Password>#', $xml, $matches);

			return ($matches[1] ?? '');
		}//end extractPasswordValue()

		/**
		 * A fixture 2048-bit RSA private key (PKCS#1, PEM) used only by the
		 * JWT temp-file-hygiene tests below — not a real credential.
		 *
		 * @var string
		 */
		private const RSA_PRIVATE_KEY_PEM = <<<'PEM'
    -----BEGIN RSA PRIVATE KEY-----
    MIIEowIBAAKCAQEAoWByC28xnKMI6XlZxxkt3RfkBe1xzw8I/1y2KvQ6IgYB2rS2
    FXAMh5anF7ReA2c8ly432+6Ka3EHtT3IQ+qwSfxJQEz3k9sdV5NpC7eNuO0PWlZd
    B3U/Ft1pP/0qS43rs146UT/168q25HpXiBej8OsXZLzD9jBB9W3YWmrGyOsk95Ek
    MojwRXW8sMi305Umvs3X/XWMdaixKmySxcCwYKSQM3YWP80TZDdRdKSIq3XxwAnZ
    8jlF6NqztZo1W9cXTq407xCKhrgia6+rn1ViVna+QOze42xZjIxcIRkfvYjHHv3/
    TqOpN3NcYVMn+cxpBdVBF1oH1Q9txjf9eC7saQIDAQABAoIBAAOsgmwoN+TtAULv
    dE/IDvc9l/9ajIC+QuItZihMLxafNGOaQZrzVhWwJFWx0YIaU5LNhpAHOjd/90D1
    Cx4gtaq5h6FjHy/KiTx5KqcNorhXDUZtOOj2jl0i5UaDqPbXYEpRFtrKrfqUPt2s
    u1lp0F2nvHyan4t3RckkmwxT6fqg9pBAFkJDvesb1ULtIKzVpkmXvj5jvQAT272Z
    0CnQc65pgGgVc4WzDmFGB/B3gIjLVOJNfqF6ijr/iPZlB4pG8p643SWJDLzNR3Zm
    bm2ul5niIdqw+e4buI/eIqIvcG/mRCeC5wE01dX8uL49LY4EhceF60bqNzgHfy9o
    U68lJgECgYEA0WROKs7D9ODJceWLkFeLSu0jZPE/edbfWmLnR243AprzbgTX4shf
    sU9b3l/O+NgSidG9c3LhZLIGX95Uy3huMnvQ9LzFzh4CKElMbrj1/FnZK56QWvnT
    q0c3fQFMB7vfUhsFjoizPc3T7edJmoguHWLsRLDPeFXZMMuVe8kI9BkCgYEAxUwd
    e2NtGcny65t47t54ggpIVStxM5h2UxjtUDXNXlpsBGXkRiSgKF+Yqu5+6a8JNYxu
    jnsGQbjtunV4jmH0EHZMdVF8cqeBxVeYoRWN2TVIg2TK6EX3nz4BZZbdzU9we5Lj
    a0OQf4SjFL8G17SFn1xFKN5kckk2X3u/fPhxRNECgYEAr/cuZXUbYlfhklDIR4X6
    bf35J6RBpr93Nfs1x2aM3iifeA6j6lZfbJ93Ydp8Ec1rTtyu7C1X0wp0pu4trkxH
    ty8sO+/D/2Jih76Jd+cB+Y78HVcEkx+tzRttOyTy4vD0TIie09h3YPHvLteWmEHn
    FxUB3vwDbmoeuo3r0nnwh0kCgYABIcaphpCBrV7vaxzugeg/FsADfRRRL3a+U05J
    P4XGHM6x18PPgzZIBQRjNqsTvCVZYUzhFGOczOrQPwxKBNXZolQd+DG2lq9v6mi9
    w9nkfSHFXzaqznv1Ne3cH1l2bBZBHz6exux1TtWAsPfhFPAPUgAzk9MPtMvTEGqw
    1NwRgQKBgDrFVDJ/eRA2T6ZLrgYM/VC1radKEdhCSwMSsqQPAGU94RuZ+vRna4GG
    zjCR8UBbxXgg3Vkm1ZIGUXBo6t7Wjx386rbgnFdvyN21FfLD+5dv0FWFv8ufQyMw
    orFHAN58DRl6weUosC3c017tgftILx/URWlGmxm3jXZ7hjOsig7E
    -----END RSA PRIVATE KEY-----
    PEM;

		/**
		 * TC-14 — the private-key temp file `getRSJWK()` allocates is created via
		 * `tempnam()` (unpredictable name, NOT the legacy
		 * `privatekey-<microtime><pid>` shape) and is `chmod`-ed to `0600` both
		 * immediately after allocation and again after the key bytes are
		 * written. The file no longer exists once `fetchJWTToken()` returns.
		 *
		 * @spec openspec/specs/authentication-twig/spec.md#scenario-the-private-key-temp-file-is-created-with-0600-permissions-and-an-unpredictable-name
		 *
		 * @return void
		 *
		 * @spec openspec/specs/authentication-twig/spec.md#requirement-jwt-token-minting-with-hsrsps-algorithms-req-002
		 */
		public function testGetRSJWKTempFileHasMode0600AndUnpredictableName(): void {
			$GLOBALS['__oc_tempnam_spy_calls'] = [];
			$GLOBALS['__oc_chmod_spy_calls'] = [];

			$configuration = [
				'payload' => '{"sub":"x"}',
				'secret' => base64_encode(self::RSA_PRIVATE_KEY_PEM),
				'algorithm' => 'RS256',
			];

			$token = $this->service->fetchJWTToken($configuration);

			$this->assertIsString($token);
			$this->assertNotSame('', $token);

			// Exactly one temp file was allocated for the private key.
			$this->assertCount(1, $GLOBALS['__oc_tempnam_spy_calls']);
			$tempPath = $GLOBALS['__oc_tempnam_spy_calls'][0];
			$this->assertIsString($tempPath);

			// Unpredictable tempnam()-generated name, not the legacy
			// `privatekey-<microtime><pid>` shape.
			$this->assertStringContainsString('oc_privatekey_', basename($tempPath));
			$this->assertDoesNotMatchRegularExpression('/^privatekey-[0-9. ]+$/', basename($tempPath));

			// chmod(0600) asserted at least twice for this exact file (immediately
			// after tempnam(), and again after the key bytes were written).
			$chmodCallsForFile = array_values(
				array_filter(
					$GLOBALS['__oc_chmod_spy_calls'],
					static function ($call) use ($tempPath) {
						return ($call['filename'] === $tempPath);
					}
				)
			);
			$this->assertGreaterThanOrEqual(2, count($chmodCallsForFile));
			foreach ($chmodCallsForFile as $call) {
				$this->assertSame(0600, $call['permissions']);
			}

			// The temp file no longer exists once fetchJWTToken() has returned.
			$this->assertFileDoesNotExist($tempPath);
		}//end testGetRSJWKTempFileHasMode0600AndUnpredictableName()

		/**
		 * TC-15 — when `configuration.secret` does not decode to valid RSA key
		 * material, `JWKFactory::createFromKeyFile` throws, the exception
		 * propagates to the caller, and the temp file created for the (invalid)
		 * key material does NOT remain on disk afterward.
		 *
		 * @spec openspec/specs/authentication-twig/spec.md#scenario-the-private-key-temp-file-is-removed-even-when-key-parsing-fails
		 *
		 * @return void
		 *
		 * @spec openspec/specs/authentication-twig/spec.md#requirement-jwt-token-minting-with-hsrsps-algorithms-req-002
		 */
		public function testGetRSJWKRemovesTempFileWhenKeyParsingFails(): void {
			$GLOBALS['__oc_tempnam_spy_calls'] = [];
			$GLOBALS['__oc_chmod_spy_calls'] = [];

			$configuration = [
				'payload' => '{"sub":"x"}',
				'secret' => base64_encode('not a valid RSA private key'),
				'algorithm' => 'RS256',
			];

			$thrown = null;
			try {
				$this->service->fetchJWTToken($configuration);
			} catch (\Throwable $exception) {
				$thrown = $exception;
			}

			$this->assertNotNull($thrown, 'Expected an exception to propagate for invalid key material.');

			$this->assertCount(1, $GLOBALS['__oc_tempnam_spy_calls']);
			$tempPath = $GLOBALS['__oc_tempnam_spy_calls'][0];
			$this->assertFileDoesNotExist($tempPath);
		}//end testGetRSJWKRemovesTempFileWhenKeyParsingFails()

		/**
		 * No temp file can be allocated for the RSA key: the JWT is refused
		 * with that reason and no key material was written anywhere.
		 *
		 * @return void
		 *
		 * @spec openspec/specs/authentication-twig/spec.md#requirement-jwt-token-minting-with-hsrsps-algorithms-req-002
		 */
		public function testGetRSJWKRefusesWhenNoTempFileCanBeAllocated(): void {
			$GLOBALS['__oc_chmod_spy_calls'] = [];
			$GLOBALS['__oc_tempnam_fail'] = true;

			try {
				$this->service->fetchJWTToken(
					[
						'payload' => '{"sub":"x"}',
						'secret' => base64_encode('-----BEGIN PRIVATE KEY-----'),
						'algorithm' => 'RS256',
					]
				);
				$this->fail('Expected the JWT to be refused.');
			} catch (\Exception $exception) {
				$this->assertSame('Could not allocate a temp file for the private key.', $exception->getMessage());
			}

			$this->assertSame([], $GLOBALS['__oc_chmod_spy_calls']);
		}//end testGetRSJWKRefusesWhenNoTempFileCanBeAllocated()

		/**
		 * The OAuth basic_auth option is the string pair Guzzle's typed `auth`
		 * option expects, also when the stored client id or username is numeric.
		 *
		 * @return void
		 *
		 * @spec openspec/specs/authentication-twig/spec.md#scenario-client_credentials-with-basic_auth-attaches-credentials-to-guzzle-auth
		 */
		public function testBasicAuthOptionIsAStringPair(): void {
			$clientCredentials = new \ReflectionMethod(AuthenticationService::class, 'createClientCredentialConfig');
			$password = new \ReflectionMethod(AuthenticationService::class, 'createPasswordConfig');

			$base = ['scope' => 'read', 'authentication' => 'basic_auth'];
			$client = $clientCredentials->invoke(
				$this->service,
				$base + ['grant_type' => 'client_credentials', 'client_id' => 4021, 'client_secret' => 'secret']
			);
			$user = $password->invoke(
				$this->service,
				$base + ['grant_type' => 'password', 'username' => 1234, 'password' => 'pw']
			);

			$this->assertSame(expected: ['4021', 'secret'], actual: $client['auth']);
			$this->assertSame(expected: ['1234', 'pw'], actual: $user['auth']);
			$this->assertSame(expected: 'client_credentials', actual: $client['form_params']['grant_type']);
			$this->assertArrayNotHasKey(key: 'client_id', array: $client['form_params']);
		}//end testBasicAuthOptionIsAStringPair()
	}//end class
}//end namespace

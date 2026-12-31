<?php

/**
 * Integriq authentication service.
 *
 * Service class for handling authentication on other services. Builds
 * OAuth/JWT/Decos call options and signs JWT tokens used by outbound calls.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Service;

use DateTime;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use OCA\Integriq\Service\Authentication\SignedJwtExchange;
use SensitiveParameter;
use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\Signature\Algorithm\HS256;
use Jose\Component\Signature\Algorithm\HS384;
use Jose\Component\Signature\Algorithm\HS512;
use Jose\Component\Signature\Algorithm\PS256;
use Jose\Component\Signature\Algorithm\RS256;
use Jose\Component\Signature\Algorithm\RS384;
use Jose\Component\Signature\Algorithm\RS512;
use Jose\Component\Signature\JWSBuilder;
use Jose\Component\Signature\Serializer\CompactSerializer;
use Symfony\Component\Config\Definition\Exception\Exception;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Twig\Environment;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Sandbox\SecurityPolicy;

/**
 * Service class for handling authentication on other services.
 *
 * @todo We should test the effect of @Authors & @Package(s) in Class doc-blocks. And add them if possible.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.StaticAccess)
 * @SuppressWarnings(PHPMD.UndefinedVariable)
 * @SuppressWarnings(PHPMD.UnusedLocalVariable)
 */
class AuthenticationService implements AuthenticationServiceInterface {

	/**
	 * The refusal of a token URL on an RFC-1918 private address.
	 *
	 * @var string
	 */
	private const SSRF_PRIVATE = 'Token URL resolves to an RFC-1918 private address - SSRF blocked';

	/**
	 * Token endpoint hosts refused by exact name (C4: SSRF guard): loopback,
	 * cloud metadata endpoints and the unroutable any-address.
	 *
	 * @var array<string, string>
	 */
	private const BLOCKED_TOKEN_HOSTS = [
		'localhost' => 'Token URL resolves to a loopback address - SSRF blocked',
		'::1' => 'Token URL resolves to a loopback address - SSRF blocked',
		// GCP metadata; AWS IMDS and Azure sit on the link-local prefix below.
		'metadata.google.internal' => 'Token URL resolves to a cloud metadata endpoint - SSRF blocked',
		'metadata' => 'Token URL resolves to a cloud metadata endpoint - SSRF blocked',
		'0.0.0.0' => 'Token URL resolves to an unroutable address - SSRF blocked',
		'::' => 'Token URL resolves to an unroutable address - SSRF blocked',
	];

	/**
	 * Token endpoint host prefixes refused (C4: SSRF guard): loopback, link-local
	 * (AWS IMDS / Azure 169.254.169.254) and the RFC-1918 10/8 and 192.168/16 ranges.
	 *
	 * @var array<string, string>
	 */
	private const BLOCKED_TOKEN_HOST_PREFIXES = [
		'127.' => 'Token URL resolves to a loopback address - SSRF blocked',
		'169.254.' => 'Token URL resolves to a link-local address - SSRF blocked',
		'10.' => self::SSRF_PRIVATE,
		'192.168.' => self::SSRF_PRIVATE,
	];

	public const REQUIRED_PARAMETERS_CLIENT_CREDENTIALS = [
		'grant_type',
		'scope',
		'authentication',
		'client_id',
		'client_secret',
	];
	public const REQUIRED_PARAMETERS_PASSWORD = [
		'grant_type',
		'scope',
		'authentication',
		'username',
		'password',
	];

	public const REQUIRED_PARAMETERS_JWT = [
		'payload',
		'secret',
		'algorithm',
	];

	/**
	 * Twig environment used for template rendering in authentication flows.
	 *
	 * @var Environment
	 */
	private Environment $twig;

	/**
	 * Mints and holds the tokens of signed JWT exchanges.
	 *
	 * @var SignedJwtExchange
	 */
	private readonly SignedJwtExchange $signedJwtExchange;

	/**
	 * The HTTP client for the Decos token request; a default one is built when null.
	 *
	 * @var ClientInterface|null
	 */
	private readonly ?ClientInterface $httpClient;

	/**
	 * Setting up the class with required service.
	 *
	 * Sandbox the authentication Twig environment — templates here expand OAuth/JWT
	 * configuration tokens and should not call any PHP methods on injected objects. Only basic
	 * control-flow tags and string filters are needed, plus the `date` filter: a JWT payload
	 * stamps its `iat` with `{{ 'now'|date('U') }}` (every shipped ZGW set source does), and the
	 * filter only formats a time, it reaches nothing.
	 *
	 * @param ArrayLoader            $loader            The ArrayLoader for Twig.
	 * @param SignedJwtExchange|null $signedJwtExchange The signed JWT exchange; a default one when null.
	 * @param ClientInterface|null   $httpClient        The client for the Decos token request; a default one when null.
	 *
	 * @psalm-suppress InternalClass  Twig marks its sandbox extension internal; it is the only way to
	 * @psalm-suppress InternalMethod sandbox a template, and WebhookTemplates builds its sandbox the same way.
	 */
	public function __construct(
		ArrayLoader $loader,
		?SignedJwtExchange $signedJwtExchange=null,
		?ClientInterface $httpClient=null,
	) {
		$this->httpClient = $httpClient;
		$this->twig = new Environment(loader: $loader);
		$this->signedJwtExchange = ($signedJwtExchange ?? new SignedJwtExchange());

		$authSandboxPolicy = new SecurityPolicy(
			allowedTags: ['if', 'for', 'set'],
			allowedFilters: ['upper', 'lower', 'trim', 'default', 'escape', 'raw', 'replace', 'date'],
			allowedFunctions: ['date', 'max', 'min', 'random'],
		);
		$this->twig->addExtension(new SandboxExtension(policy: $authSandboxPolicy, sandboxed: true));
	}//end __construct()

	/**
	 * Assert that a token endpoint URL is safe to call (C4: SSRF guard).
	 *
	 * Blocks URLs that resolve to RFC-1918 private ranges, loopback addresses,
	 * the AWS Instance Metadata Service (169.254.169.254), and cloud-internal
	 * metadata endpoints.  An admin who can set `tokenUrl` on a source could
	 * otherwise pivot to internal services (IMDS, internal APIs, etc.).
	 *
	 * Allowed schemes: https only (http is rejected to prevent credential
	 * exposure in transit and to limit the SSRF blast radius).
	 *
	 * @param string $url The token endpoint URL to validate.
	 *
	 * @return void
	 *
	 * @throws BadRequestException When the URL is missing, uses a disallowed
	 *                             scheme, or resolves to a private/loopback host.
	 */
	private function assertSafeTokenUrl(string $url): void {
		if ($url === '') {
			throw new BadRequestException(message: 'Token URL must not be empty');
		}

		$scheme = strtolower((string)(parse_url($url, PHP_URL_SCHEME) ?? ''));
		if ($scheme !== 'https') {
			throw new BadRequestException(
				message: 'Token URL scheme not allowed: only https is permitted (got "' . $scheme . '")'
			);
		}

		$host = strtolower(trim((string)(parse_url($url, PHP_URL_HOST) ?? ''), '[]'));
		if ($host === '') {
			throw new BadRequestException(message: 'Token URL does not contain a valid host');
		}

		$blocked = $this->blockedTokenHost(host: $host);
		if ($blocked !== null) {
			throw new BadRequestException(message: $blocked);
		}

	}//end assertSafeTokenUrl()

	/**
	 * Why a token endpoint host is refused, or null when it may be called.
	 *
	 * The categories do not overlap, so the first match is the only one.
	 *
	 * @param string $host The lower-cased host, without IPv6 brackets.
	 *
	 * @return string|null The refusal message.
	 */
	private function blockedTokenHost(string $host): ?string {
		if (isset(self::BLOCKED_TOKEN_HOSTS[$host]) === true) {
			return self::BLOCKED_TOKEN_HOSTS[$host];
		}

		foreach (self::BLOCKED_TOKEN_HOST_PREFIXES as $prefix => $reason) {
			if (str_starts_with($host, $prefix) === true) {
				return $reason;
			}
		}

		if ($this->isPrivate172(host: $host) === true) {
			return self::SSRF_PRIVATE;
		}

		return null;

	}//end blockedTokenHost()

	/**
	 * Whether a host lies in 172.16.0.0 – 172.31.255.255 (second octet 16..31).
	 *
	 * @param string $host The lower-cased host.
	 *
	 * @return bool
	 */
	private function isPrivate172(string $host): bool {
		if (str_starts_with($host, '172.') === false) {
			return false;
		}

		$parts = explode('.', $host);
		if (count($parts) < 2) {
			return false;
		}

		$secondOctet = (int)$parts[1];
		return $secondOctet >= 16 && $secondOctet <= 31;

	}//end isPrivate172()

	/**
	 * Create call options for OAuth with Client Credentials
	 *
	 * @param array $configuration Configuration array for authentication.
	 *
	 * @return array{form_params: array<string, mixed>, auth?: array{0: string, 1: string}} The call options for OAuth with Client Credentials.
	 *
	 * @spec openspec/specs/authentication-twig/spec.md
	 */
	private function createClientCredentialConfig(array $configuration): array {
		$callConfig = $this->grantForm(configuration: $configuration, required: self::REQUIRED_PARAMETERS_CLIENT_CREDENTIALS);

		if ($configuration['authentication'] === 'body') {
			$callConfig['form_params']['client_id'] = $configuration['client_id'];
			$callConfig['form_params']['client_secret'] = $configuration['client_secret'];
		}

		if ($configuration['authentication'] === 'basic_auth') {
			// Guzzle reads the auth option positionally: [username, password].
			$callConfig['auth'] = [(string)$configuration['client_id'], (string)$configuration['client_secret']];
		}

		return $this->withClientAssertion(callConfig: $callConfig, configuration: $configuration);
	}//end createClientCredentialConfig()

	/**
	 * The call config with a signed client assertion when the configuration asks for a JWT bearer assertion.
	 *
	 * @param array<string,mixed> $callConfig    The call config built so far.
	 * @param array<string,mixed> $configuration Configuration array for authentication.
	 *
	 * @return array<string,mixed>
	 */
	private function withClientAssertion(array $callConfig, array $configuration): array {
		// @todo: check for off-cases, i.e. camelCase (not according to OAuth standards).
		$jwtBearer = 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer';
		if (($configuration['client_assertion_type'] ?? null) !== $jwtBearer) {
			return $callConfig;
		}

		$callConfig['form_params']['client_assertion_type'] = $configuration['client_assertion_type'];
		$assertion = ['algorithm' => 'PS256', 'secret' => $configuration['private_key']];
		$assertion += ['x5t' => $configuration['x5t'], 'payload' => $configuration['payload']];
		$callConfig['form_params']['client_assertion'] = $this->fetchJWTToken(configuration: $assertion);

		return $callConfig;
	}//end withClientAssertion()

	/**
	 * The grant form every OAuth call starts from, once the required parameters are present.
	 *
	 * @param array<string,mixed> $configuration Configuration array for authentication.
	 * @param list<string>        $required      The parameters the grant needs.
	 *
	 * @return array{form_params: array{grant_type: mixed, scope: mixed}} The call options so far.
	 *
	 * @throws BadRequestException When a required parameter is missing.
	 *
	 * @spec openspec/specs/authentication-twig/spec.md
	 */
	private function grantForm(array $configuration, array $required): array {
		$diff = array_diff($required, array_keys(array: $configuration));
		if ($diff !== []) {
			throw new BadRequestException(message: 'Some required parameters are not set: [' . implode(separator: ',', array: $diff) . ']');
		}

		return [
			'form_params' => [
				'grant_type' => $configuration['grant_type'],
				'scope' => $configuration['scope'],
			],
		];
	}//end grantForm()

	/**
	 * Create call options for OAuth with Password Credentials
	 *
	 * @param array $configuration Configuration array for authentication.
	 *
	 * @return array{form_params: array<string, mixed>, auth?: array{0: string, 1: string}} The call options for OAuth with Password Credentials
	 *
	 * @spec openspec/specs/authentication-twig/spec.md
	 */
	private function createPasswordConfig(array $configuration): array {
		$callConfig = $this->grantForm(configuration: $configuration, required: self::REQUIRED_PARAMETERS_PASSWORD);

		if ($configuration['authentication'] === 'body') {
			$callConfig['form_params']['username'] = $configuration['username'];
			$callConfig['form_params']['password'] = $configuration['password'];
		}

		if ($configuration['authentication'] === 'basic_auth') {
			// Guzzle reads the auth option positionally: [username, password].
			$callConfig['auth'] = [(string)$configuration['username'], (string)$configuration['password']];
		}

		return $callConfig;
	}//end createPasswordConfig()

	/**
	 * Requests an OAuth Access Token with predefined configuration
	 *
	 * @param array $configuration The configuration for the OAuth call.
	 *
	 * @return string The resulting access token
	 *
	 * @throws BadRequestException Thrown if the configuration is not compatible with OAuth,
	 *                             or if the tokenUrl is unsafe (C4: SSRF guard).
	 * @throws \GuzzleHttp\Exception\GuzzleException Thrown if the token endpoint does not respond with an access token.
	 * @todo   Convert GuzzleException to another error.
	 *
	 * @spec openspec/specs/authentication-twig/spec.md
	 */
	public function fetchOAuthTokens(array $configuration): string {
		if (isset($configuration['grant_type']) === false) {
			throw new BadRequestException(message: 'Grant type not set, cannot request token');
		}

		if (isset($configuration['tokenUrl']) === false) {
			throw new BadRequestException(message: 'Token URL not set, cannot request token');
		}

		// C4: SSRF guard — validate the token endpoint before making the outbound call.
		$this->assertSafeTokenUrl(url: (string)$configuration['tokenUrl']);

		switch ($configuration['grant_type']) {
			case 'client_credentials':
				$callConfig = $this->createClientCredentialConfig(configuration: $configuration);
				break;
			case 'password':
				$callConfig = $this->createPasswordConfig(configuration: $configuration);
				break;
			default:
				throw new BadRequestException(message: 'Grant type not supported');
		}

		$client = new Client();

		$response = $client->post(uri: $configuration['tokenUrl'], options: $callConfig);

		$result = json_decode(json: $response->getBody()->getContents(), associative: true);

		if (isset($configuration['tokenLocation']) === true) {
			return $result[$configuration['tokenLocation']];
		}

		return $result['access_token'];
	}//end fetchOAuthTokens()

	/**
	 * Fetch an access token from the DeCOS non-implementation of OAuth 2.0
	 *
	 * @param array $configuration The configuration of the source.
	 *
	 * @return string The access token
	 *
	 * @throws BadRequestException When the tokenUrl is unsafe (C4: SSRF guard).
	 * @throws \GuzzleHttp\Exception\GuzzleException
	 *
	 * @spec openspec/specs/authentication-twig/spec.md
	 */
	public function fetchDecosToken(array $configuration): string {
		$url = $configuration['tokenUrl'];
		$tokenLocation = ($configuration['tokenLocation'] ?? null);
		unset($configuration['tokenUrl']);

		// C4: SSRF guard — validate the token endpoint before making the outbound call.
		$this->assertSafeTokenUrl(url: (string)$url);

		$callConfig['json'] = $configuration;

		$client = ($this->httpClient ?? new Client());
		$response = $client->request('POST', $url, $callConfig);

		$result = json_decode(json: $response->getBody()->getContents(), associative: true);

		if (isset($tokenLocation) === true) {
			return $result[$tokenLocation];
		}

		return $result['token'];
	}//end fetchDecosToken()

	/**
	 * Get RSA key for RS and PS (asymmetrical) encryption.
	 *
	 * #1012(a): private keys were previously written to /var/tmp/privatekey-<microtime><pid>
	 * with default-umask perms (often world-readable on shared hosting) and a predictable name
	 * derived from process metadata. If the process died between file_put_contents and unlink,
	 * the key leaked indefinitely. Use tempnam() + chmod 0600 + try/finally so:
	 * - the filename is unpredictable,
	 * - the bytes are never readable to other local users,
	 * - cleanup runs even when JWKFactory::fromKeyFile throws.
	 *
	 * @param array $configuration The auth configuration for the source.
	 *
	 * @return JWK The resulting JWK key.
	 *
	 * @throws Exception When no temp file can be allocated for the private key.
	 *
	 * @spec openspec/specs/authentication-twig/spec.md
	 */
	private function getRSJWK(array $configuration): JWK {
		$jwk = PemKeyFile::jwk(request: new PemKeyFileRequest(prefix: 'oc_privatekey_', pem: base64_decode($configuration['secret'])));
		if ($jwk === null) {
			throw new Exception('Could not allocate a temp file for the private key.');
		}

		return $jwk;
	}//end getRSJWK()

	/**
	 * Generates the JWT Payload by rendering the payload before decoding it.
	 *
	 * @param array $configuration The source auth configuration.
	 *
	 * @return array The resulting JWT payload.
	 *
	 * @throws \Twig\Error\LoaderError When the template cannot be loaded.
	 * @throws \Twig\Error\SyntaxError When the template has invalid syntax.
	 *
	 * @spec openspec/specs/authentication-twig/spec.md
	 */
	private function getJWTPayload(array $configuration): array {
		$renderedPayload = $this->twig->createTemplate($configuration['payload'])->render($configuration);

		return json_decode($renderedPayload, true);
	}//end getJWTPayload()

	/**
	 * Gets the JWK key based upon algorithm and secret in the configuration.
	 *
	 * @param array $configuration The auth configuration for the source.
	 *
	 * @return JWK The resulting JWK key.
	 *
	 * @spec openspec/specs/authentication-twig/spec.md
	 */
	private function getJWK(array $configuration): JWK {
		if (in_array(needle: $configuration['algorithm'], haystack: ['RS256', 'RS384', 'RS512', 'PS256']) === true) {
			return $this->getRSJWK(configuration: $configuration);
		}

		throw new BadRequestException('Algorithm not supported by key generator');
	}//end getJWK()

	/**
	 * Generates a signed JWT token based on key, payload and algorithm.
	 *
	 * @param array $payload The payload for the JWT token.
	 * @param JWK $jwk The JWT Key for the token.
	 * @param string $algorithm The algorithm.
	 * @param string|null $x5t If applicable: the Base64 encoded SHA-1 thumbprint of the used certificate.
	 *
	 * @return string The serialised JWT token.
	 *
	 * @throws BadRequestException When JWS building fails — callers must NOT silently swallow this.
	 *                             Returning the error message as a Bearer token would send the raw
	 *                             exception text to a third-party endpoint (C1).
	 *
	 * @spec openspec/specs/authentication-twig/spec.md
	 */
	private function generateJWT(array $payload, JWK $jwk, string $algorithm, ?string $x5t = null): string {
		$algorithmManager = new AlgorithmManager(
			[
				new HS256(),
				new HS384(),
				new HS512(),
				new RS256(),
				new RS384(),
				new RS512(),
				new PS256(),
			]
		);
		$jwsBuilder = new JWSBuilder($algorithmManager);
		$jwsSerializer = new CompactSerializer();

		$header = ['alg' => $algorithm, 'typ' => 'JWT'];
		if ($x5t !== null) {
			$header['x5t'] = $x5t;
		}

		// C1 fix: rethrow instead of returning the error message as a JWT string.
		// Previously `catch (Exception $e) { return $e->getMessage(); }` would hand the
		// raw error text to the caller as the Bearer token value, silently sending it to
		// the remote service.  Now we let the exception propagate so callers can log and
		// surface a proper error response.
		$jws = $jwsBuilder
			->withPayload(json_encode($payload))
			->addSignature($jwk, $header)
			->build();

		return $jwsSerializer->serialize($jws, 0);
	}//end generateJWT()

	/**
	 * Generates a JWT token that can be used for authentication.
	 *
	 * @param array $configuration The auth configuration for the JWT token. Must at least contain payload, algorithm and secret.
	 *
	 * @return string The generated JWT token
	 *
	 * @throws BadRequestException When required parameters are missing or the JWK cannot be formed.
	 * @throws Exception When JWS signing fails (propagated from generateJWT — C1 fix).
	 *
	 * @spec openspec/specs/authentication-twig/spec.md
	 */
	public function fetchJWTToken(array $configuration): string {
		$diff = array_diff(self::REQUIRED_PARAMETERS_JWT, array_keys(array: $configuration));
		if ($diff !== []) {
			throw new BadRequestException(message: 'Some required parameters are not set: [' . implode(separator: ',', array: $diff) . ']');
		}

		$payload = $this->getJWTPayload(configuration: $configuration);

		if (HmacJwt::handles(algorithm: (string)$configuration['algorithm']) === true) {
			return HmacJwt::sign(
				payload: $payload,
				secret: (string)$configuration['secret'],
				algorithm: $configuration['algorithm'],
				x5t: $configuration['x5t'] ?? null
			);
		}

		$jwk = $this->getJWK(configuration: $configuration);

		if (isset($configuration['x5t']) === true) {
			return $this->generateJWT(
				payload: $payload,
				jwk: $jwk,
				algorithm: $configuration['algorithm'],
				x5t: $configuration['x5t']
			);
		}

		return $this->generateJWT(payload: $payload, jwk: $jwk, algorithm: $configuration['algorithm']);
	}//end fetchJWTToken()

	/**
	 * The access token of a `signedJwtExchange` authentication, minted or held until it expires.
	 *
	 * The token endpoint passes the same SSRF guard as every other token URL, and the
	 * claims and endpoint render in the same sandbox as an OAuth or JWT configuration.
	 *
	 * @param array $configuration The source's `configuration.authentication`, its placeholders hydrated.
	 *
	 * @return string The access token.
	 *
	 * @throws BadRequestException When the configuration is unusable, the endpoint unsafe, or the exchange refused.
	 *
	 * @spec openspec/specs/source-authentication/spec.md#requirement-a-source-authenticates-by-a-signed-jwt-token-exchange-req-sja-001
	 */
	public function fetchSignedJwtExchangeToken(#[SensitiveParameter] array $configuration): string {
		return $this->signedJwtExchange->token(
			configuration: $configuration,
			assertUrl: function (string $url): void {
				$this->assertSafeTokenUrl(url: $url);
			},
			render: fn (string $template, array $context): string => $this->twig->createTemplate($template)->render($context)
		);
	}//end fetchSignedJwtExchangeToken()

	/**
	 * Build a WS-Security UsernameToken SOAP header XML string.
	 *
	 * Supports PasswordText (plaintext) and PasswordDigest
	 * (Base64(SHA1(Nonce + Created + Password))) authentication modes per the
	 * WS-Security UsernameToken 1.0 profile.
	 *
	 * @param array $configuration Auth configuration. Required keys: username, password.
	 *                             Optional: passwordType ('PasswordText'|'PasswordDigest'), nonce.
	 *
	 * @return string The wsse:Security SOAP header XML fragment.
	 *
	 * @throws BadRequestException When required username or password is missing.
	 *
	 * @spec openspec/specs/stuf-adapter/spec.md
	 */
	public function buildWsSecurityHeader(array $configuration): string {
		if (isset($configuration['username']) === false || isset($configuration['password']) === false) {
			throw new BadRequestException(message: 'WS-Security requires username and password in configuration.');
		}

		$username = (string)$configuration['username'];
		$password = (string)$configuration['password'];
		$passwordType = (string)($configuration['passwordType'] ?? 'PasswordText');
		$created = (new DateTime())->format('Y-m-d\TH:i:s\Z');

		$wsseNs = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-secext-1.0.xsd';
		$wsuNs = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-utility-1.0.xsd';
		$pwNs = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-username-token-profile-1.0';

		$nonce = base64_encode(random_bytes(length: 16));
		$passwordValue = $password;
		$pwTypeUri = $pwNs . '#PasswordText';
		if ($passwordType === 'PasswordDigest') {
			$digestInput = base64_decode($nonce) . $created . $password;
			$passwordValue = base64_encode(sha1(string: $digestInput, binary: true));
			$pwTypeUri = $pwNs . '#PasswordDigest';
		}

		return '<wsse:Security xmlns:wsse="' . $wsseNs . '" xmlns:wsu="' . $wsuNs . '">'
			. '<wsse:UsernameToken>'
			. '<wsse:Username>' . htmlspecialchars(string: $username, flags: ENT_XML1) . '</wsse:Username>'
			. '<wsse:Password Type="' . $pwTypeUri . '">'
			. htmlspecialchars(string: $passwordValue, flags: ENT_XML1)
			. '</wsse:Password>'
			. '<wsse:Nonce>' . htmlspecialchars(string: $nonce, flags: ENT_XML1) . '</wsse:Nonce>'
			. '<wsu:Created>' . $created . '</wsu:Created>'
			. '</wsse:UsernameToken>'
			. '</wsse:Security>';

	}//end buildWsSecurityHeader()
}//end class

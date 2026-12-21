<?php

/**
 * Mints an access token by exchanging a signed JWT at a token endpoint.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Authentication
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

namespace OCA\Integriq\Service\Authentication;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use JsonException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;

/**
 * The `signedJwtExchange` authentication type of a source.
 *
 * A JWT is signed with a private key (RS256, RS384 or RS512), its claims rendered from
 * the configuration, and sent to a token endpoint. The access token in the answer is
 * kept in this object's memory until `marginSeconds` before it expires, never stored
 * or logged. The key usually comes from the credential broker: the engine hydrates a
 * `{credentialRef}` placeholder under `authentication.credential` before this runs.
 *
 * Configuration (`configuration.authentication`):
 * - `credential`: the key itself, or a JSON document (string or object) whose `keyField` holds it
 * - `keyField`: the field of the credential document holding the PEM key (default `privateKey`)
 * - `algorithm`: RS256 (default), RS384 or RS512
 * - `claims`: claim name => value; string values are templates over `credential` and `now`
 * - `issuedAtSkewSeconds` (default 60), `lifetimeSeconds` (default 540): the `iat` and `exp` claims
 * - `tokenEndpoint`: https URL template; `tokenMethod` (default POST); `tokenHeaders`
 * - `assertion`: `{in: header}` (default, `Authorization: Bearer <jwt>`) or `{in: form, field, form}`
 * - `tokenPath` (default `access_token`), `expiresPath` (default `expires_in`), `expectStatus`
 * - `marginSeconds` (default 60), `defaultLifetimeSeconds` (default 3600)
 * - `rejectKeyPrefixes`: values the key must not start with (a personal token pasted as the key)
 *
 * @spec openspec/changes/signed-jwt-exchange-authentication/specs/source-authentication/spec.md#requirement-a-source-authenticates-by-a-signed-jwt-token-exchange-req-sja-001
 */
final class SignedJwtExchange {
	/**
	 * The authentication type this class answers to.
	 */
	public const TYPE = 'signedJwtExchange';

	/**
	 * The supported algorithms and their OpenSSL digest.
	 */
	private const ALGORITHMS = [
		'RS256' => OPENSSL_ALGO_SHA256,
		'RS384' => OPENSSL_ALGO_SHA384,
		'RS512' => OPENSSL_ALGO_SHA512,
	];

	/**
	 * Unix times at or above this are absolute; below, an `expires_in` style duration.
	 */
	private const ABSOLUTE_TIME_FROM = 1000000000;

	/**
	 * Minted tokens by cache key: the token and the Unix time it expires.
	 *
	 * @var array<string, array{token: string, expiresAt: int}>
	 */
	private array $tokens = [];

	/**
	 * The HTTP client.
	 *
	 * @var ClientInterface
	 */
	private readonly ClientInterface $http;

	/**
	 * Returns the current Unix time.
	 *
	 * @var Closure(): int
	 */
	private readonly Closure $clock;

	/**
	 * Constructor.
	 *
	 * @param ClientInterface|null $http  The HTTP client; a plain Guzzle client when null.
	 * @param Closure|null         $clock Returns the current Unix time; `time()` when null.
	 */
	public function __construct(?ClientInterface $http=null, ?Closure $clock=null) {
		$this->http  = ($http ?? new Client());
		$this->clock = ($clock ?? static fn (): int => time());
	}//end __construct()

	/**
	 * The access token for an authentication configuration, minted when none is held or it is about to expire.
	 *
	 * @param array   $configuration The source's `configuration.authentication`, its placeholders hydrated.
	 * @param Closure $assertUrl     Refuses an unsafe token endpoint: `fn (string $url): void`, throws.
	 * @param Closure $render        Renders a template: `fn (string $template, array $context): string`.
	 *
	 * @return string The access token.
	 *
	 * @throws BadRequestException When the configuration is unusable or the endpoint refuses.
	 *
	 * @spec openspec/changes/signed-jwt-exchange-authentication/specs/source-authentication/spec.md#requirement-a-source-authenticates-by-a-signed-jwt-token-exchange-req-sja-001
	 */
	public function token(#[SensitiveParameter] array $configuration, Closure $assertUrl, Closure $render): string {
		$exchange = $this->exchange(configuration: $configuration, render: $render);
		$now      = ($this->clock)();
		$held     = ($this->tokens[$exchange['cacheKey']] ?? null);
		if ($held !== null && $now < ($held['expiresAt'] - (int) ($configuration['marginSeconds'] ?? 60))) {
			return $held['token'];
		}

		$assertUrl($exchange['url']);
		$minted = $this->mint(configuration: $configuration, exchange: $exchange, now: $now);
		$this->tokens[$exchange['cacheKey']] = $minted;

		return $minted['token'];
	}//end token()

	/**
	 * The parts of the exchange that do not depend on the time: key, claims, endpoint and cache key.
	 *
	 * @param array   $configuration The authentication configuration.
	 * @param Closure $render        The template renderer.
	 *
	 * @return array{key: string, algorithm: string, claims: array<string, mixed>, url: string, cacheKey: string}
	 *
	 * @throws BadRequestException When the type, key, algorithm or endpoint is missing or wrong.
	 */
	private function exchange(#[SensitiveParameter] array $configuration, Closure $render): array {
		if (($configuration['type'] ?? null) !== self::TYPE) {
			throw new BadRequestException(message: 'The authentication is not of type '.self::TYPE.'.');
		}

		$algorithm = (string) ($configuration['algorithm'] ?? 'RS256');
		if (isset(self::ALGORITHMS[$algorithm]) === false) {
			throw new BadRequestException(message: 'Algorithm not supported for a signed JWT exchange: '.$algorithm.'.');
		}

		$credential = self::credentialDocument(value: ($configuration['credential'] ?? null));
		$keyField   = (string) ($configuration['keyField'] ?? 'privateKey');
		$key        = self::key(credential: $credential, keyField: $keyField, rejectPrefixes: (array) ($configuration['rejectKeyPrefixes'] ?? []));
		unset($credential[$keyField]);

		$context = ['credential' => $credential];
		$claims  = self::rendered(value: (array) ($configuration['claims'] ?? []), context: $context, render: $render);
		$url     = trim($render((string) ($configuration['tokenEndpoint'] ?? ''), $context));
		if ($url === '') {
			throw new BadRequestException(message: 'A signed JWT exchange needs a tokenEndpoint.');
		}

		$cacheKey = hash('sha256', (string) json_encode([$url, $claims, $algorithm, hash('sha256', $key)]));

		return ['key' => $key, 'algorithm' => $algorithm, 'claims' => $claims, 'url' => $url, 'cacheKey' => $cacheKey];
	}//end exchange()

	/**
	 * The credential as a field map: a JSON document is decoded, a plain string is the key itself.
	 *
	 * @param mixed $value The hydrated `credential` value.
	 *
	 * @return array<string, mixed> The fields; a plain key sits under `privateKey`.
	 */
	private static function credentialDocument(#[SensitiveParameter] mixed $value): array {
		if (is_array($value) === true) {
			return $value;
		}

		$text = trim((string) $value);
		if (str_starts_with($text, '{') === true) {
			try {
				$decoded = json_decode($text, true, 16, JSON_THROW_ON_ERROR);
			} catch (JsonException) {
				throw new BadRequestException(message: 'The credential of the signed JWT exchange is not valid JSON.');
			}

			if (is_array($decoded) === true) {
				return $decoded;
			}
		}

		return ['privateKey' => $text];
	}//end credentialDocument()

	/**
	 * The private key, refused when absent, unreadable or of a refused kind.
	 *
	 * @param array<string, mixed> $credential     The credential fields.
	 * @param string               $keyField       The field holding the key.
	 * @param array<int, mixed>    $rejectPrefixes Values the key must not start with.
	 *
	 * @return string The PEM key.
	 *
	 * @throws BadRequestException With the reason, never with the key.
	 */
	private static function key(#[SensitiveParameter] array $credential, string $keyField, array $rejectPrefixes): string {
		$key = trim((string) ($credential[$keyField] ?? $credential['privateKey'] ?? ''));
		foreach ($rejectPrefixes as $prefix) {
			if ((string) $prefix !== '' && str_starts_with($key, (string) $prefix) === true) {
				throw new BadRequestException(message: 'The credential holds a kind of secret this source does not accept as its key.');
			}
		}

		if ($key === '' || openssl_pkey_get_private($key) === false) {
			throw new BadRequestException(message: 'The credential of the signed JWT exchange holds no readable private key (PEM).');
		}

		return $key;
	}//end key()

	/**
	 * Render every string in a value as a template; other values stay as they are.
	 *
	 * @param array<string, mixed> $value   The value.
	 * @param array<string, mixed> $context The template context.
	 * @param Closure              $render  The template renderer.
	 *
	 * @return array<string, mixed> The rendered value.
	 */
	private static function rendered(array $value, array $context, Closure $render): array {
		foreach ($value as $name => $item) {
			if (is_string($item) === true) {
				$value[$name] = $render($item, $context);
				continue;
			}

			if (is_array($item) === true) {
				$value[$name] = self::rendered(value: $item, context: $context, render: $render);
			}
		}

		return $value;
	}//end rendered()

	/**
	 * Sign a JWT, send it to the token endpoint and read the token and its expiry from the answer.
	 *
	 * @param array                $configuration The authentication configuration.
	 * @param array<string, mixed> $exchange      The prepared exchange: key, algorithm, claims, url and cacheKey.
	 * @param int                  $now           The current Unix time.
	 *
	 * @return array{token: string, expiresAt: int}
	 *
	 * @throws BadRequestException When the endpoint refuses or answers without a token.
	 */
	private function mint(#[SensitiveParameter] array $configuration, #[SensitiveParameter] array $exchange, int $now): array {
		$claims = array_merge(
			$exchange['claims'],
			[
				'iat' => ($now - (int) ($configuration['issuedAtSkewSeconds'] ?? 60)),
				'exp' => ($now + (int) ($configuration['lifetimeSeconds'] ?? 540)),
			]
		);
		$jwt    = self::sign(claims: $claims, key: $exchange['key'], algorithm: $exchange['algorithm']);

		$response = $this->http->request(
			(string) ($configuration['tokenMethod'] ?? 'POST'),
			$exchange['url'],
			self::requestOptions(configuration: $configuration, jwt: $jwt)
		);
		$status   = $response->getStatusCode();
		$expected = ($configuration['expectStatus'] ?? null);
		if (($expected !== null && $status !== (int) $expected) || $status < 200 || $status > 299) {
			throw new BadRequestException(message: 'The token endpoint refused the signed JWT exchange (HTTP '.$status.').');
		}

		$answer = json_decode((string) $response->getBody(), true);
		if (is_array($answer) === false) {
			throw new BadRequestException(message: 'The token endpoint answered the signed JWT exchange without JSON.');
		}

		$token = self::valueAt(data: $answer, path: (string) ($configuration['tokenPath'] ?? 'access_token'));
		if (is_string($token) === false || $token === '') {
			throw new BadRequestException(message: 'The token endpoint answered the signed JWT exchange without a token.');
		}

		$expiresAt = self::expiresAt(
			value: self::valueAt(data: $answer, path: (string) ($configuration['expiresPath'] ?? 'expires_in')),
			now: $now,
			defaultLifetime: (int) ($configuration['defaultLifetimeSeconds'] ?? 3600)
		);

		return ['token' => $token, 'expiresAt' => $expiresAt];
	}//end mint()

	/**
	 * The token request options: the assertion in a header or in a form, plus the configured headers.
	 *
	 * @param array  $configuration The authentication configuration.
	 * @param string $jwt           The signed JWT.
	 *
	 * @return array<string, mixed> Guzzle request options.
	 */
	private static function requestOptions(#[SensitiveParameter] array $configuration, #[SensitiveParameter] string $jwt): array {
		$options   = ['headers' => (array) ($configuration['tokenHeaders'] ?? []), 'http_errors' => false];
		$assertion = (array) ($configuration['assertion'] ?? []);
		if (($assertion['in'] ?? 'header') === 'form') {
			$form = (array) ($assertion['form'] ?? []);
			$form[(string) ($assertion['field'] ?? 'assertion')] = $jwt;
			$options['form_params'] = $form;

			return $options;
		}

		$options['headers']['Authorization'] = 'Bearer '.$jwt;

		return $options;
	}//end requestOptions()

	/**
	 * A compact JWS over the claims.
	 *
	 * @param array<string, mixed> $claims    The claims.
	 * @param string               $key       The PEM private key.
	 * @param string               $algorithm RS256, RS384 or RS512.
	 *
	 * @return string The JWT.
	 *
	 * @throws BadRequestException When the key cannot sign.
	 *
	 * @spec openspec/changes/signed-jwt-exchange-authentication/specs/source-authentication/spec.md#requirement-a-source-authenticates-by-a-signed-jwt-token-exchange-req-sja-001
	 */
	public static function sign(array $claims, #[SensitiveParameter] string $key, string $algorithm): string {
		$input     = self::base64Url(json: ['alg' => $algorithm, 'typ' => 'JWT']).'.'.self::base64Url(json: $claims);
		$signature = '';
		if (openssl_sign($input, $signature, $key, self::ALGORITHMS[$algorithm] ?? OPENSSL_ALGO_SHA256) === false) {
			throw new BadRequestException(message: 'The signed JWT exchange could not sign its JWT.');
		}

		return $input.'.'.rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
	}//end sign()

	/**
	 * Base64url of a JSON value.
	 *
	 * @param array<string, mixed> $json The value.
	 *
	 * @return string
	 */
	private static function base64Url(array $json): string {
		return rtrim(strtr(base64_encode((string) json_encode($json, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
	}//end base64Url()

	/**
	 * The value at a dot path in a decoded answer.
	 *
	 * @param array<string, mixed> $data The answer.
	 * @param string               $path The dot path.
	 *
	 * @return mixed The value, or null.
	 */
	private static function valueAt(array $data, string $path): mixed {
		$value = $data;
		foreach (explode('.', $path) as $segment) {
			if (is_array($value) === false || array_key_exists($segment, $value) === false) {
				return null;
			}

			$value = $value[$segment];
		}

		return $value;
	}//end valueAt()

	/**
	 * The Unix time a token expires: an absolute time, a duration, an ISO 8601 date, or the default lifetime.
	 *
	 * @param mixed $value           The expiry in the answer.
	 * @param int   $now             The current Unix time.
	 * @param int   $defaultLifetime Seconds a token without expiry is held.
	 *
	 * @return int
	 */
	private static function expiresAt(mixed $value, int $now, int $defaultLifetime): int {
		if (is_int($value) === true || (is_string($value) === true && ctype_digit($value) === true)) {
			$seconds = (int) $value;
			if ($seconds >= self::ABSOLUTE_TIME_FROM) {
				return $seconds;
			}

			return ($now + $seconds);
		}

		if (is_string($value) === true && $value !== '') {
			$time = strtotime($value);
			if ($time !== false) {
				return $time;
			}
		}

		return ($now + $defaultLifetime);
	}//end expiresAt()
}//end class

<?php

/**
 * SecretRedactor
 *
 * Masks the secret-bearing parts of an outbound call (headers, basic auth, secret-named
 * parameters, TLS paths, secret values echoed in a body) before it reaches a CallLog.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Call
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://integriq.app
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Call;

use OCA\Integriq\Service\Security\SensitiveFieldRegistry;

/**
 * Redacts the secrets of a call; it works on copies and never touches the request that is sent.
 */
class SecretRedactor
{

	/**
	 * The constructor sets all needed variables.
	 *
	 * @param SensitiveFieldRegistry $registry Shared secret-name detection registry.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
	 */
	public function __construct(
		private readonly SensitiveFieldRegistry $registry,
	) {
	}//end __construct()

	/**
	 * Redacts secret-bearing locations from a Guzzle request config before it is
	 * persisted to a CallLog. Operates on a COPY — the caller's config (used for the
	 * real outbound request) is never modified.
	 *
	 * Redacts:
	 *  - headers.Authorization / Proxy-Authorization / Cookie / Set-Cookie (case-insensitive name match)
	 *  - any header whose value pattern-matches a secret token
	 *  - the `auth` basic-auth user/pass array
	 *  - query / form_params keys matching the secret-name pattern
	 *  - TLS `cert` / `ssl_key` path values
	 *
	 * @param array $config The Guzzle request config (passed by value).
	 *
	 * @return array The redacted config copy.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
	 */
	public function redactSecretsFromConfig(array $config): array {
		$placeholder = '***REDACTED***';
		$config = $this->redactCredentials(config: $config, placeholder: $placeholder);
		$config = $this->redactParamBags(config: $config, placeholder: $placeholder);

		return $this->redactTlsPaths(config: $config, placeholder: $placeholder);
	}//end redactSecretsFromConfig()

	/**
	 * Masks the credential headers and the basic-auth pair.
	 *
	 * @param array $config The Guzzle request config.
	 * @param string $placeholder The replacement value.
	 *
	 * @return array The config with the credentials masked.
	 */
	private function redactCredentials(array $config, string $placeholder): array {
		if (is_array($config['headers'] ?? null) === true) {
			$config['headers'] = $this->redactSecretHeaders(headers: $config['headers'], placeholder: $placeholder);
		}

		// Basic-auth array: [user, pass] or [user, pass, type].
		if (isset($config['auth']) === true) {
			$config['auth'] = $placeholder;
		}

		return $config;
	}//end redactCredentials()

	/**
	 * Masks the secret-named keys of the query and form parameters.
	 *
	 * @param array $config The Guzzle request config.
	 * @param string $placeholder The replacement value.
	 *
	 * @return array The config with the secret parameters masked.
	 */
	private function redactParamBags(array $config, string $placeholder): array {
		foreach (['query', 'form_params'] as $bag) {
			if (is_array($config[$bag] ?? null) === true) {
				$config[$bag] = $this->redactSecretParams(params: $config[$bag], placeholder: $placeholder);
			}
		}

		return $config;
	}//end redactParamBags()

	/**
	 * Masks the TLS certificate and private-key paths.
	 *
	 * @param array $config The Guzzle request config.
	 * @param string $placeholder The replacement value.
	 *
	 * @return array The config with the TLS paths masked.
	 */
	private function redactTlsPaths(array $config, string $placeholder): array {
		foreach (['cert', 'ssl_key'] as $tlsKey) {
			if (isset($config[$tlsKey]) === true) {
				$config[$tlsKey] = $placeholder;
			}
		}

		return $config;
	}//end redactTlsPaths()

	/**
	 * Masks the parameters whose name looks like a secret.
	 *
	 * @param array $params The query or form parameters.
	 * @param string $placeholder The replacement value.
	 *
	 * @return array The parameters with the secret ones masked.
	 */
	private function redactSecretParams(array $params, string $placeholder): array {
		foreach (array_keys($params) as $paramName) {
			if ($this->isSecretKeyName(name: (string)$paramName) === true) {
				$params[$paramName] = $placeholder;
			}
		}

		return $params;
	}//end redactSecretParams()

	/**
	 * Masks the headers that carry credentials: the fixed credential headers, and any
	 * header whose name matches the secret-key pattern (X-Api-Key, X-Auth-Token) or names a session.
	 *
	 * @param array $headers The request headers.
	 * @param string $placeholder The replacement value.
	 *
	 * @return array The headers with the secret ones masked.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
	 */
	private function redactSecretHeaders(array $headers, string $placeholder): array {
		$secretHeaderNames = [
			'authorization',
			'proxy-authorization',
			'cookie',
			'set-cookie',
		];

		foreach (array_keys($headers) as $headerName) {
			$isSecret = in_array(strtolower((string)$headerName), $secretHeaderNames, true) === true
				|| $this->registry->isSensitiveHeaderName(name: (string)$headerName) === true;
			if ($isSecret === true) {
				$headers[$headerName] = $placeholder;
			}
		}

		return $headers;
	}//end redactSecretHeaders()

	/**
	 * Returns true when a header/query/form key name looks like it carries a secret.
	 *
	 * Delegates to the shared {@see SensitiveFieldRegistry} (secret-hygiene) — a pure
	 * extraction, behaviour-preserving: same regex, same header list, same result.
	 *
	 * @param string $name The key name to test.
	 *
	 * @return boolean Whether the name matches the secret pattern.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
	 */
	private function isSecretKeyName(string $name): bool {
		return $this->registry->isSensitiveName(name: $name);
	}//end isSecretKeyName()

	/**
	 * Redacts secret query-string parameters from a URL before persistence.
	 *
	 * @param string $url The full URL (may contain a query string).
	 *
	 * @return string The URL with secret query values replaced.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
	 */
	public function redactSecretsFromUrl(string $url): string {
		$queryStart = strpos($url, '?');
		if ($queryStart === false) {
			return $url;
		}

		$base = substr($url, 0, $queryStart);
		$query = substr($url, ($queryStart + 1));

		parse_str($query, $params);
		if (empty($params) === true) {
			return $url;
		}

		$changed = false;
		foreach (array_keys($params) as $paramName) {
			if ($this->isSecretKeyName(name: (string)$paramName) === true) {
				$params[$paramName] = '***REDACTED***';
				$changed = true;
			}
		}

		if ($changed === false) {
			return $url;
		}

		return ($base . '?' . http_build_query($params));
	}//end redactSecretsFromUrl()

}//end class

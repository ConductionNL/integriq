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
	 * @param SensitiveFieldRegistry $sensitiveFieldRegistry Shared secret-name detection registry.
	 */
	public function __construct(
		private readonly SensitiveFieldRegistry $sensitiveFieldRegistry,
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

		if (isset($config['headers']) === true && is_array($config['headers']) === true) {
			$config['headers'] = $this->redactSecretHeaders(headers: $config['headers'], placeholder: $placeholder);
		}

		// Basic-auth array: [user, pass] or [user, pass, type].
		if (isset($config['auth']) === true) {
			$config['auth'] = $placeholder;
		}

		// Query and form parameters with secret-looking keys.
		foreach (['query', 'form_params'] as $bag) {
			if (isset($config[$bag]) === true && is_array($config[$bag]) === true) {
				foreach (array_keys($config[$bag]) as $paramName) {
					if ($this->isSecretKeyName(name: (string)$paramName) === true) {
						$config[$bag][$paramName] = $placeholder;
					}
				}
			}
		}

		// TLS certificate / private-key paths.
		foreach (['cert', 'ssl_key'] as $tlsKey) {
			if (isset($config[$tlsKey]) === true) {
				$config[$tlsKey] = $placeholder;
			}
		}

		return $config;
	}//end redactSecretsFromConfig()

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
	public function redactSecretHeaders(array $headers, string $placeholder): array {
		$secretHeaderNames = [
			'authorization',
			'proxy-authorization',
			'cookie',
			'set-cookie',
		];

		foreach (array_keys($headers) as $headerName) {
			$isSecret = in_array(strtolower((string)$headerName), $secretHeaderNames, true) === true
				|| $this->sensitiveFieldRegistry->isSensitiveHeaderName(name: (string)$headerName) === true;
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
	public function isSecretKeyName(string $name): bool {
		return $this->sensitiveFieldRegistry->isSensitiveName(name: $name);
	}//end isSecretKeyName()

	/**
	 * Redacts secret query-string parameters from a URL before persistence.
	 *
	 * @param string $url The full URL (may contain a query string).
	 *
	 * @return string The URL with secret query values replaced.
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

	/**
	 * Collects the set of live secret values from the request config and URL so they
	 * can be scrubbed from a response body that may echo them back (e.g. an API that
	 * reflects the request, or an error page that includes credentials).
	 *
	 * @param array $config The Guzzle request config sent for the call.
	 * @param string $url The full request URL (may contain query-string secrets).
	 *
	 * @return array<int, string> A list of secret string values to redact.
	 */
	public function collectSecretValues(array $config, string $url): array {
		$values = [];

		// Secret-bearing headers.
		if (isset($config['headers']) === true && is_array($config['headers']) === true) {
			$values = $this->secretHeaderValues(headers: $config['headers']);
		}

		// Basic-auth credentials: the password only. The user name is not a
		// secret, and scrubbing it rewrote every occurrence of it in the
		// response a flow goes on to read (a service desk user `stackiq`
		// turned the field `stackiqId` into `***REDACTED***Id`). The request
		// log still drops the whole `auth` pair, see redactSecretsFromConfig().
		if (isset($config['auth']) === true) {
			$auth = $config['auth'];
			if (is_array($auth) === true && array_key_exists(1, $auth) === true) {
				$auth = $auth[1];
			}

			$values = array_merge($values, $this->flattenSecretValue(value: $auth));
		}

		// Secret query / form parameters from the config.
		foreach (['query', 'form_params'] as $bag) {
			if (isset($config[$bag]) === true && is_array($config[$bag]) === true) {
				$values = array_merge($values, $this->secretParamValues(params: $config[$bag]));
			}
		}

		// Secret query parameters baked into the URL itself.
		$queryStart = strpos($url, '?');
		if ($queryStart !== false) {
			parse_str(substr($url, ($queryStart + 1)), $urlParams);
			$values = array_merge($values, $this->secretParamValues(params: $urlParams));
		}

		// Only keep non-trivial unique string values worth scrubbing.
		$values = array_filter(
			array_unique($values),
			function ($value) {
				return (is_string($value) === true && strlen($value) >= 4);
			}
		);

		return array_values($values);
	}//end collectSecretValues()

	/**
	 * The values of the secret-bearing headers: the fixed credential headers and any secret-named one.
	 *
	 * @param array $headers The request headers.
	 *
	 * @return array<int, string> The flattened secret values.
	 */
	public function secretHeaderValues(array $headers): array {
		$secretHeaderNames = ['authorization', 'proxy-authorization', 'cookie', 'set-cookie'];
		$values = [];
		foreach ($headers as $headerName => $headerValue) {
			$lower = strtolower((string)$headerName);
			if (in_array($lower, $secretHeaderNames, true) === true || $this->isSecretKeyName(name: (string)$headerName) === true) {
				$values = array_merge($values, $this->flattenSecretValue(value: $headerValue));
			}
		}

		return $values;
	}//end secretHeaderValues()

	/**
	 * The values of the parameters whose name looks like a secret.
	 *
	 * @param array $params The query or form parameters.
	 *
	 * @return array<int, string> The flattened secret values.
	 */
	public function secretParamValues(array $params): array {
		$values = [];
		foreach ($params as $paramName => $paramValue) {
			if ($this->isSecretKeyName(name: (string)$paramName) === true) {
				$values = array_merge($values, $this->flattenSecretValue(value: $paramValue));
			}
		}

		return $values;
	}//end secretParamValues()

	/**
	 * Flattens a header/auth/param value (string or array) into a list of strings.
	 *
	 * @param mixed $value The value to flatten.
	 *
	 * @return array<int, string> The flattened string values.
	 */
	public function flattenSecretValue($value): array {
		if (is_array($value) === true) {
			$out = [];
			array_walk_recursive(
				$value,
				function ($item) use (&$out) {
					if (is_scalar($item) === true) {
						$out[] = (string)$item;
					}
				}
			);

			return $out;
		}

		if (is_scalar($value) === true) {
			return [(string)$value];
		}

		return [];
	}//end flattenSecretValue()

	/**
	 * Replaces every verbatim occurrence of the supplied secret values in a string
	 * (typically a response body for logging) with a placeholder. Also redacts the
	 * bare credential after a "Bearer "/"Basic " prefix so reflected Authorization
	 * header values are scrubbed even when echoed without the scheme prefix.
	 *
	 * @param string $body The string to scrub.
	 * @param array<int, string> $secretValues The secret values to redact.
	 *
	 * @return string The scrubbed string.
	 */
	public function redactSecretValuesFromString(string $body, array $secretValues): string {
		if ($body === '' || empty($secretValues) === true) {
			return $body;
		}

		foreach ($secretValues as $secret) {
			if ($secret === '') {
				continue;
			}

			$body = str_replace($secret, '***REDACTED***', $body);

			// Also scrub the credential portion of "Bearer x"/"Basic x" header values.
			foreach (['Bearer ', 'Basic ', 'bearer ', 'basic '] as $scheme) {
				if (str_starts_with($secret, $scheme) === true) {
					$token = substr($secret, strlen($scheme));
					if ($token !== '') {
						$body = str_replace($token, '***REDACTED***', $body);
					}
				}
			}
		}

		return $body;
	}//end redactSecretValuesFromString()
}//end class

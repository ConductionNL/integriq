<?php

/**
 * SecretValueScrubber
 *
 * Finds the live secret values of a call and scrubs them from a body that may echo them.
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
 * Collects the secret values of a request and replaces them in a response body.
 */
class SecretValueScrubber
{

	/**
	 * The constructor sets all needed variables.
	 *
	 * @param SensitiveFieldRegistry $registry Shared secret-name detection registry.
	 */
	public function __construct(
		private readonly SensitiveFieldRegistry $registry,
	) {
	}//end __construct()

	/**
	 * Collects the set of live secret values from the request config and URL so they
	 * can be scrubbed from a response body that may echo them back (e.g. an API that
	 * reflects the request, or an error page that includes credentials).
	 *
	 * @param array $config The Guzzle request config sent for the call.
	 * @param string $url The full request URL (may contain query-string secrets).
	 *
	 * @return array<int, string> A list of secret string values to redact.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
	 */
	public function collectSecretValues(array $config, string $url): array {
		$values = array_merge(
			$this->headerSecretValues(config: $config),
			$this->authSecretValues(config: $config),
			$this->bagSecretValues(config: $config),
			$this->urlSecretValues(url: $url)
		);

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
	 * The secret values of the request headers.
	 *
	 * @param array $config The Guzzle request config.
	 *
	 * @return array<int, string> The flattened secret values.
	 */
	private function headerSecretValues(array $config): array {
		if (is_array($config['headers'] ?? null) === false) {
			return [];
		}

		return $this->secretHeaderValues(headers: $config['headers']);
	}//end headerSecretValues()

	/**
	 * The secret values of the query and form parameters.
	 *
	 * @param array $config The Guzzle request config.
	 *
	 * @return array<int, string> The flattened secret values.
	 */
	private function bagSecretValues(array $config): array {
		$values = [];
		foreach (['query', 'form_params'] as $bag) {
			if (is_array($config[$bag] ?? null) === true) {
				$values = array_merge($values, $this->secretParamValues(params: $config[$bag]));
			}
		}

		return $values;
	}//end bagSecretValues()

	/**
	 * The secret values of the query string baked into the URL itself.
	 *
	 * @param string $url The request URL.
	 *
	 * @return array<int, string> The flattened secret values.
	 */
	private function urlSecretValues(string $url): array {
		$queryStart = strpos($url, '?');
		if ($queryStart === false) {
			return [];
		}

		parse_str(substr($url, ($queryStart + 1)), $urlParams);

		return $this->secretParamValues(params: $urlParams);
	}//end urlSecretValues()

	/**
	 * The secret of the basic-auth pair: the password only.
	 *
	 * The user name is not a secret, and scrubbing it rewrote every occurrence of it in the
	 * response a flow goes on to read (a service desk user `stackiq` turned the field
	 * `stackiqId` into `***REDACTED***Id`). The request log still drops the whole pair.
	 *
	 * @param array $config The Guzzle request config.
	 *
	 * @return array<int, string> The flattened secret values.
	 */
	private function authSecretValues(array $config): array {
		if (isset($config['auth']) === false) {
			return [];
		}

		$auth = $config['auth'];
		if (is_array($auth) === true && array_key_exists(1, $auth) === true) {
			$auth = $auth[1];
		}

		return $this->flattenSecretValue(value: $auth);
	}//end authSecretValues()

	/**
	 * The values of the secret-bearing headers: the fixed credential headers and any secret-named one.
	 *
	 * @param array $headers The request headers.
	 *
	 * @return array<int, string> The flattened secret values.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
	 */
	public function secretHeaderValues(array $headers): array {
		$secretHeaderNames = ['authorization', 'proxy-authorization', 'cookie', 'set-cookie'];
		$values = [];
		foreach ($headers as $headerName => $headerValue) {
			$lower = strtolower((string)$headerName);
			if (in_array($lower, $secretHeaderNames, true) === true || $this->registry->isSensitiveName(name: (string)$headerName) === true) {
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
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
	 */
	public function secretParamValues(array $params): array {
		$values = [];
		foreach ($params as $paramName => $paramValue) {
			if ($this->registry->isSensitiveName(name: (string)$paramName) === true) {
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
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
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
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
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

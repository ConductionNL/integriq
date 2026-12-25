<?php

/**
 * How a session-login source opens, sends and ends its session.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Call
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

namespace OCA\Integriq\Service\Call;

use OCA\Integriq\Exception\SessionLoginException;
use Psr\Http\Message\ResponseInterface;

/**
 * Reads `configuration.authentication` of a `session-login` source.
 *
 * `login` is `{method, endpoint, body, tokenPath}`, `send` is `{header, prefix}` and the
 * optional `logout` is `{method, endpoint}`. Endpoints are relative to the source's location.
 *
 * @spec openspec/changes/eboekhouden-shillinq-package/specs/http-call-engine/spec.md#requirement-a-source-can-log-in-with-a-session-it-opens-through-a-login-call-req-slg-001
 */
final class SessionLoginSettings {
	/**
	 * Constructor.
	 *
	 * @param array<string,mixed> $sourceData The source as stored.
	 */
	public function __construct(
		private readonly array $sourceData,
	) {
	}//end __construct()

	/**
	 * The login call, as the read-only guard judges it.
	 *
	 * @return CallRequestLine
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/http-call-engine/spec.md#requirement-a-source-can-log-in-with-a-session-it-opens-through-a-login-call-req-slg-001
	 */
	public function loginLine(): CallRequestLine {
		$login = $this->part(name: 'login');

		return new CallRequestLine(method: (string)($login['method'] ?? 'POST'), endpoint: (string)($login['endpoint'] ?? ''));
	}//end loginLine()

	/**
	 * The full URL of the login call.
	 *
	 * @return string
	 *
	 * @throws SessionLoginException When the source has no plain http(s) location or no login endpoint.
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/http-call-engine/spec.md#requirement-a-source-can-log-in-with-a-session-it-opens-through-a-login-call-req-slg-001
	 */
	public function loginUrl(): string {
		// Built from the stored login endpoint, not from CallRequestLine::$path: that
		// property also holds caller input elsewhere, so it is never a URL source here.
		$endpoint = (string)preg_replace('/[?#].*$/s', '', (string)($this->part(name: 'login')['endpoint'] ?? ''));

		return $this->url(endpoint: $endpoint);
	}//end loginUrl()

	/**
	 * The Guzzle options of the login call, with the body of the credential-resolved source.
	 *
	 * @param array<string,mixed> $resolved The source data with its credential placeholders resolved.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/http-call-engine/spec.md#requirement-a-source-can-log-in-with-a-session-it-opens-through-a-login-call-req-slg-001
	 */
	public function loginOptions(array $resolved): array {
		$body = ($resolved['configuration']['authentication']['login']['body'] ?? []);
		if (is_array($body) === false) {
			$body = [];
		}

		return [
			'json'        => $body,
			'headers'     => ['Accept' => 'application/json'],
			'http_errors' => false,
		];
	}//end loginOptions()

	/**
	 * The header that carries the session token of a login's answer.
	 *
	 * @param ResponseInterface $response The login's answer.
	 *
	 * @return array<string,string>
	 *
	 * @throws SessionLoginException When the answer holds no token at `tokenPath`.
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/http-call-engine/spec.md#requirement-a-source-can-log-in-with-a-session-it-opens-through-a-login-call-req-slg-001
	 */
	public function headerFrom(ResponseInterface $response): array {
		$send   = $this->part(name: 'send');
		$header = (string)($send['header'] ?? 'Authorization');

		return [$header => (string)($send['prefix'] ?? '') . $this->token(response: $response)];
	}//end headerFrom()

	/**
	 * Whether a step's method and relative endpoint are the source's declared logout.
	 *
	 * @param CallRequestLine $line The step's method and endpoint, relative to the source.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/http-call-engine/spec.md#scenario-a-dry-run-ends-the-session-it-opened
	 */
	public function declaresLogout(CallRequestLine $line): bool {
		$logout = $this->part(name: 'logout');
		if (is_string($logout['endpoint'] ?? null) === false) {
			return false;
		}

		return (new CallRequestLine(method: (string)($logout['method'] ?? 'DELETE'), endpoint: $logout['endpoint']))->equals(other: $line);
	}//end declaresLogout()

	/**
	 * Whether a call is the source's declared logout.
	 *
	 * @param string $method The call's method.
	 * @param string $url    The call's full URL.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/http-call-engine/spec.md#requirement-a-source-can-log-in-with-a-session-it-opens-through-a-login-call-req-slg-001
	 */
	public function isLogout(string $method, string $url): bool {
		$logout = $this->part(name: 'logout');
		if (is_string($logout['endpoint'] ?? null) === false || $this->hasLocation() === false) {
			return false;
		}

		$line = new CallRequestLine(method: (string)($logout['method'] ?? 'DELETE'), endpoint: $logout['endpoint']);
		$call = new CallRequestLine(method: $method, endpoint: $url);

		return $line->method === $call->method && $this->url(endpoint: $line->path) === $call->path;
	}//end isLogout()

	/**
	 * The session token at `tokenPath` in the login's JSON answer.
	 *
	 * @param ResponseInterface $response The login's answer.
	 *
	 * @return string
	 *
	 * @throws SessionLoginException When there is none.
	 */
	private function token(ResponseInterface $response): string {
		$value = json_decode((string)$response->getBody(), true);
		foreach (explode('.', (string)($this->part(name: 'login')['tokenPath'] ?? 'token')) as $key) {
			$value = (array)$value;
			$value = ($value[$key] ?? null);
		}

		if (is_string($value) === false || trim($value) === '') {
			throw new SessionLoginException(message: 'The session login answered without a token at its tokenPath.');
		}

		return $value;
	}//end token()

	/**
	 * An endpoint on the source's location.
	 *
	 * @param string $endpoint The endpoint path.
	 *
	 * @return string
	 *
	 * @throws SessionLoginException When the source has no plain http(s) location or the endpoint is empty.
	 */
	private function url(string $endpoint): string {
		if ($this->hasLocation() === false || $endpoint === '') {
			throw new SessionLoginException(message: 'A session-login source needs an http(s) location and a login endpoint.');
		}

		return rtrim((string)$this->sourceData['location'], '/') . '/' . ltrim($endpoint, '/');
	}//end url()

	/**
	 * Whether the source's location is a plain http(s) URL.
	 *
	 * @return bool
	 */
	private function hasLocation(): bool {
		$location = ($this->sourceData['location'] ?? null);

		return is_string($location) === true && preg_match('#^https?://#i', $location) === 1;
	}//end hasLocation()

	/**
	 * One part of the session description (`login`, `send` or `logout`).
	 *
	 * @param string $name The part.
	 *
	 * @return array<string,mixed>
	 */
	private function part(string $name): array {
		$part = ($this->sourceData['configuration']['authentication'][$name] ?? []);
		if (is_array($part) === false) {
			return [];
		}

		return $part;
	}//end part()
}//end class

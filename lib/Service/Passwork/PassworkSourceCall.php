<?php

/**
 * Integriq PassworkSourceCall.
 *
 * Runs one outbound call of a source whose authentication is `passwork-session`
 * through {@see PassworkSession}: the brokered access token goes out as
 * `Authorization: Bearer`, and a token-expired answer is refreshed once and
 * retried once.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Passwork
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#requirement-a-source-can-log-in-with-a-passwork-session-req-pwk-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Passwork;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use OCA\Integriq\Exception\PassworkSessionException;
use Psr\Http\Message\ResponseInterface;

/**
 * The call-path half of the `passwork-session` authentication type.
 *
 * A source opts in with `auth: "passwork-session"` and names its inject-only
 * credential (a JSON `{"accessToken","refreshToken"}` secret) in
 * `configuration.authentication.credentialId`. The id is a reference, not a
 * secret, so it may sit on the source as plain text. The master key hash that
 * the refresh needs is the caller's `X-Master-Key-Hash` header, which reaches
 * the call through the connection's `passHeaders`.
 *
 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#requirement-a-source-can-log-in-with-a-passwork-session-req-pwk-001
 */
final class PassworkSourceCall {
	/**
	 * Constructor.
	 *
	 * @param PassworkSession|null $session The session that refreshes and writes back; null refuses every call.
	 * @param ClientInterface $client  Sends the call itself.
	 *
	 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#requirement-a-source-can-log-in-with-a-passwork-session-req-pwk-001
	 */
	public function __construct(
		private readonly ?PassworkSession $session,
		private readonly ClientInterface $client,
	) {
	}//end __construct()

	/**
	 * Whether a source logs in with a Passwork session.
	 *
	 * @param array<string,mixed> $sourceData The source's data.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#requirement-a-source-can-log-in-with-a-passwork-session-req-pwk-001
	 */
	public static function applies(array $sourceData): bool {
		return is_string($sourceData['auth'] ?? null) === true
			&& strtolower(trim($sourceData['auth'])) === PassworkSession::TYPE;
	}//end applies()

	/**
	 * Send one call with the session's token, refreshing once on expiry.
	 *
	 * A Passwork session failure (no credential id, an unreadable credential, a
	 * refused refresh or a refused write) is answered as a 502 whose JSON body
	 * carries `error`, so the call log records it and nothing is repeated.
	 *
	 * @param array<string,mixed> $sourceData     The source's data.
	 * @param string              $method         The HTTP method.
	 * @param string              $url            The full URL.
	 * @param array<string,mixed> $requestOptions The Guzzle options, without authorisation.
	 *
	 * @return ResponseInterface
	 *
	 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#scenario-an-expired-token-is-renewed-and-the-call-succeeds
	 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#scenario-a-failed-write-keeps-the-old-pair-and-fails-closed
	 */
	public function send(array $sourceData, string $method, string $url, array $requestOptions): ResponseInterface {
		$headers = self::withoutAuthorization(headers: (array)($requestOptions['headers'] ?? []));

		try {
			if ($this->session === null) {
				throw new PassworkSessionException(message: 'The passwork-session login is not available on this instance.');
			}

			return $this->session->call(
				credentialId: self::credentialId(sourceData: $sourceData),
				baseUrl: self::baseUrl(sourceData: $sourceData, url: $url),
				masterKeyHash: self::header(headers: $headers, name: PassworkSession::MASTER_KEY_HEADER),
				send: function (string $accessToken) use ($method, $url, $requestOptions, $headers): ResponseInterface {
					$options = $requestOptions;
					$options['headers'] = array_merge($headers, ['Authorization' => 'Bearer ' . $accessToken]);
					return $this->client->request($method, $url, $options);
				}
			);
		} catch (PassworkSessionException $exception) {
			return new Response(
				status: 502,
				headers: ['Content-Type' => 'application/json'],
				body: (string)json_encode(['error' => $exception->getMessage()])
			);
		}
	}//end send()

	/**
	 * The credential id the source names.
	 *
	 * @param array<string,mixed> $sourceData The source's data.
	 *
	 * @return string
	 *
	 * @throws PassworkSessionException When the source names none.
	 */
	private static function credentialId(array $sourceData): string {
		$id = ($sourceData['configuration']['authentication']['credentialId'] ?? null);
		if (is_string($id) === false || trim($id) === '') {
			throw new PassworkSessionException(
				message: 'A passwork-session source must name its credential in configuration.authentication.credentialId.'
			);
		}

		return trim($id);
	}//end credentialId()

	/**
	 * The Passwork base URL: the source's location, or the origin of the call when the location is not a plain URL.
	 *
	 * @param array<string,mixed> $sourceData The source's data.
	 * @param string              $url        The full URL of the call.
	 *
	 * @return string
	 */
	private static function baseUrl(array $sourceData, string $url): string {
		$location = ($sourceData['location'] ?? null);
		if (is_string($location) === true && preg_match('#^https?://#i', $location) === 1) {
			return $location;
		}

		$parts  = parse_url($url);
		$origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');
		if (isset($parts['port']) === true) {
			$origin .= ':' . $parts['port'];
		}

		return $origin;
	}//end baseUrl()

	/**
	 * The headers without any Authorization header, in any letter case: the session sets its own.
	 *
	 * @param array<mixed> $headers The request headers.
	 *
	 * @return array<mixed>
	 */
	private static function withoutAuthorization(array $headers): array {
		return array_filter(
			$headers,
			static fn ($name): bool => strtolower((string)$name) !== 'authorization',
			ARRAY_FILTER_USE_KEY
		);
	}//end withoutAuthorization()

	/**
	 * One header's value, matched in any letter case, or '' when absent.
	 *
	 * @param array<mixed> $headers The request headers.
	 * @param string       $name    The header name.
	 *
	 * @return string
	 */
	private static function header(array $headers, string $name): string {
		foreach ($headers as $key => $value) {
			if (strtolower((string)$key) !== strtolower($name)) {
				continue;
			}

			if (is_array($value) === true) {
				$value = reset($value);
			}

			if (is_scalar($value) === true) {
				return (string)$value;
			}
		}

		return '';
	}//end header()
}//end class

<?php

/**
 * Integriq EBoekhoudenClient.
 *
 * Read-only client for the e-Boekhouden.nl REST API v1 (https://api.e-boekhouden.nl/openapi/v1.json).
 *
 * @category Service
 * @package  OCA\Integriq\Service\Adapter\Saas\Accounting\EBoekhouden
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Adapter\Saas\Accounting\EBoekhouden;

use Closure;
use OCA\Integriq\Service\Adapter\Saas\Accounting\AccountingSourceException;
use SensitiveParameter;

/**
 * Session login, paging and rate-limit handling; refuses every write (D3, D4).
 *
 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-an-accounting-source-is-read-only-req-acs-002
 */
class EBoekhoudenClient {

	public const BASE_URL = 'https://api.e-boekhouden.nl';

	public const SESSION_PATH = '/v1/session';

	public const PAGE_SIZE = 2000;

	private const MAX_RETRY_AFTER = 120;

	/**
	 * The current session token, or null before login.
	 *
	 * @var string|null
	 */
	private ?string $sessionToken = null;

	/**
	 * Unix time the session token expires.
	 *
	 * @var int
	 */
	private int $expiresAt = 0;

	/**
	 * Constructor.
	 *
	 * @param EBoekhoudenTransport $transport The HTTP seam.
	 * @param string               $apiToken  The administration's API token, from the credential broker.
	 * @param string               $baseUrl   The API root.
	 * @param Closure|null        $sleep     Sleeps n seconds; replaced in tests.
	 * @param Closure|null        $clock     Answers the current unix time; replaced in tests.
	 */
	public function __construct(
		private readonly EBoekhoudenTransport $transport,
		#[SensitiveParameter]
		private readonly string $apiToken,
		private readonly string $baseUrl=self::BASE_URL,
		private readonly ?Closure $sleep=null,
		private readonly ?Closure $clock=null,
	) {
	}//end __construct()

	/**
	 * Whether the client may send this request: GET anywhere, POST and DELETE on the session only.
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Path below the API root.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-an-accounting-source-is-read-only-req-acs-002
	 */
	public static function allows(string $method, string $path): bool {
		$method = strtoupper($method);
		if ($method === 'GET') {
			return true;
		}

		return in_array($method, ['POST', 'DELETE'], true) === true && $path === self::SESSION_PATH;
	}//end allows()

	/**
	 * GET one resource as decoded JSON.
	 *
	 * @param string              $path  Path below the API root.
	 * @param array<string,mixed> $query Query parameters; filter operators as key suffix, e.g. 'id[gt]'.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-pulls-are-incremental-and-idempotent-req-acs-003
	 */
	public function get(string $path, array $query=[]): array {
		return $this->call(method: 'GET', path: $path, query: $query);
	}//end get()

	/**
	 * GET every page of a list endpoint.
	 *
	 * @param string              $path  List path.
	 * @param array<string,mixed> $query Filters.
	 *
	 * @return array<int,array<string,mixed>>
	 *
	 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-pulls-are-incremental-and-idempotent-req-acs-003
	 */
	public function all(string $path, array $query=[]): array {
		$items  = [];
		$offset = 0;
		do {
			$page    = $this->get(path: $path, query: $query + ['limit' => self::PAGE_SIZE, 'offset' => $offset]);
			$found   = ($page['items'] ?? []);
			$items   = array_merge($items, $found);
			$offset += self::PAGE_SIZE;
			$full    = count($found) === self::PAGE_SIZE;
		} while ($full === true);

		return $items;
	}//end all()

	/**
	 * Revoke the session, if one was opened.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-credentials-stay-in-the-credential-store-req-acs-004
	 */
	public function close(): void {
		if ($this->sessionToken === null) {
			return;
		}

		$this->transport->send('DELETE', $this->baseUrl.self::SESSION_PATH, $this->authHeaders(), null);
		$this->sessionToken = null;
	}//end close()

	/**
	 * Send one call with login, one renewal on 401 and one wait on 429.
	 *
	 * @param string              $method HTTP method.
	 * @param string              $path   Path below the API root.
	 * @param array<string,mixed> $query  Query parameters.
	 *
	 * @return array<string,mixed>
	 *
	 * @throws AccountingSourceException On a refused write, a failed login, a second 429 or a vendor error.
	 */
	private function call(string $method, string $path, array $query): array {
		if (self::allows(method: $method, path: $path) === false) {
			throw new AccountingSourceException(
				reason: 'write-refused',
				message: 'The e-Boekhouden source is read-only: '.strtoupper($method).' '.$path.' is refused.'
			);
		}

		$url = $this->baseUrl.$path;
		if ($query !== []) {
			$url .= '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
		}

		$this->ensureSession();
		$answer = $this->transport->send($method, $url, $this->authHeaders(), null);
		if ($answer['status'] === 401) {
			$this->sessionToken = null;
			$this->ensureSession();
			$answer = $this->transport->send($method, $url, $this->authHeaders(), null);
		}

		if ($answer['status'] === 429) {
			$wait = min(self::MAX_RETRY_AFTER, max(1, (int) ($answer['headers']['Retry-After'] ?? 1)));
			$this->pause(seconds: $wait);
			$answer = $this->transport->send($method, $url, $this->authHeaders(), null);
			if ($answer['status'] === 429) {
				throw new AccountingSourceException(reason: 'rate-limited', message: 'e-Boekhouden rate limit reached twice on '.$path.'.');
			}
		}

		if ($answer['status'] < 200 || $answer['status'] >= 300) {
			throw new AccountingSourceException(reason: 'vendor-error', message: 'e-Boekhouden answered '.$answer['status'].' on '.$path.'.');
		}

		$decoded = json_decode($answer['body'], true);
		if (is_array($decoded) === false) {
			throw new AccountingSourceException(reason: 'vendor-error', message: 'e-Boekhouden answered a body that is not JSON on '.$path.'.');
		}

		return $decoded;
	}//end call()

	/**
	 * Log in when there is no session or it has expired.
	 *
	 * @return void
	 *
	 * @throws AccountingSourceException When the login is refused.
	 */
	private function ensureSession(): void {
		if ($this->sessionToken !== null && $this->now() < $this->expiresAt) {
			return;
		}

		$answer = $this->transport->send(
			'POST',
			$this->baseUrl.self::SESSION_PATH,
			['Content-Type' => 'application/json', 'Accept' => 'application/json'],
			['accessToken' => $this->apiToken, 'source' => 'integriq']
		);
		$decoded = json_decode($answer['body'], true);
		if ($answer['status'] !== 200 || is_array($decoded) === false || is_string(($decoded['token'] ?? null)) === false) {
			throw new AccountingSourceException(reason: 'login-failed', message: 'e-Boekhouden refused the session login ('.$answer['status'].').');
		}

		$this->sessionToken = $decoded['token'];
		// Renew a little before the stated expiry.
		$this->expiresAt = $this->now() + max(0, ((int) ($decoded['expiresIn'] ?? 0)) - 30);
	}//end ensureSession()

	/**
	 * The headers of an authenticated call.
	 *
	 * @return array<string,string>
	 */
	private function authHeaders(): array {
		return ['Authorization' => 'Bearer '.(string) $this->sessionToken, 'Accept' => 'application/json'];
	}//end authHeaders()

	/**
	 * Sleep for the rate-limit window.
	 *
	 * @param int $seconds Seconds to wait.
	 *
	 * @return void
	 */
	private function pause(int $seconds): void {
		if ($this->sleep !== null) {
			($this->sleep)($seconds);
			return;
		}

		sleep($seconds);
	}//end pause()

	/**
	 * The current unix time.
	 *
	 * @return int
	 */
	private function now(): int {
		if ($this->clock !== null) {
			return (int) ($this->clock)();
		}

		return time();
	}//end now()
}//end class

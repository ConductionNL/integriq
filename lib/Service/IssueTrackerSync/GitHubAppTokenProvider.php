<?php

/**
 * Mints GitHub App installation tokens for the issue-tracker sync.
 *
 * @category Service
 * @package  OCA\Integriq\Service\IssueTrackerSync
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

namespace OCA\Integriq\Service\IssueTrackerSync;

use GuzzleHttp\ClientInterface;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * REQ-ITS-002: the sync authenticates as a GitHub App installation, never with a personal
 * token. A short-lived RS256 JWT signed with the App's private key is exchanged at
 * `POST /app/installations/{id}/access_tokens` for an installation token. The token lives in
 * this object's memory until shortly before it expires; it is never stored or logged.
 *
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
 */
final class GitHubAppTokenProvider {
	/**
	 * Personal-token prefixes GitHub issues (classic, fine-grained, OAuth, user-to-server).
	 */
	private const PERSONAL_TOKEN_PREFIXES = ['ghp_', 'github_pat_', 'gho_', 'ghu_'];

	/**
	 * Seconds before expiry at which a cached installation token is renewed.
	 */
	private const RENEW_MARGIN = 120;

	/**
	 * The current installation token, memory only.
	 *
	 * @var string|null
	 */
	private ?string $token = null;

	/**
	 * Unix time the current token expires.
	 *
	 * @var integer
	 */
	private int $expiresAt = 0;

	/**
	 * The GitHub App id.
	 *
	 * @var string
	 */
	private readonly string $appId;

	/**
	 * The installation id.
	 *
	 * @var string
	 */
	private readonly string $installationId;

	/**
	 * The App's private key, PEM.
	 *
	 * @var string
	 */
	private readonly string $privateKeyPem;

	/**
	 * The clock, injectable for tests.
	 *
	 * @var callable(): int
	 */
	private $clock;

	/**
	 * Constructor.
	 *
	 * @param ClientInterface $http       The HTTP client.
	 * @param array<string, string> $credential appId and installationId (numbers) and privateKeyPem (PEM, from the credential broker).
	 * @param string          $apiBase        The API origin.
	 * @param callable|null   $clock          Returns the current Unix time.
	 *
	 * @throws InvalidArgumentException When the credential is not a GitHub App credential.
	 */
	public function __construct(
		private readonly ClientInterface $http,
		array $credential,
		private readonly string $apiBase='https://api.github.com',
		?callable $clock=null,
	) {
		$this->appId          = (string) ($credential['appId'] ?? '');
		$this->installationId = (string) ($credential['installationId'] ?? '');
		$this->privateKeyPem  = (string) ($credential['privateKeyPem'] ?? '');
		self::assertAppCredential(appId: $this->appId, installationId: $this->installationId, privateKeyPem: $this->privateKeyPem);
		$this->clock = $clock ?? static fn (): int => time();
	}//end __construct()

	/**
	 * Refuse anything that is not a GitHub App credential, a personal access token above all.
	 *
	 * @param string $appId          The App id.
	 * @param string $installationId The installation id.
	 * @param string $privateKeyPem  The private key.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException With the reason, never with the credential value.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
	 */
	public static function assertAppCredential(string $appId, string $installationId, string $privateKeyPem): void {
		$key = trim($privateKeyPem);
		foreach (self::PERSONAL_TOKEN_PREFIXES as $prefix) {
			if (str_starts_with($key, $prefix) === true) {
				throw new InvalidArgumentException('The issue-tracker sync needs a GitHub App installation; a personal access token is not accepted.');
			}
		}

		if (preg_match('/^\d+$/', $appId) !== 1 || preg_match('/^\d+$/', $installationId) !== 1) {
			throw new InvalidArgumentException('The issue-tracker sync needs a GitHub App id and installation id (numbers).');
		}

		if (openssl_pkey_get_private($key) === false) {
			throw new InvalidArgumentException('The issue-tracker sync needs the GitHub App private key (PEM).');
		}
	}//end assertAppCredential()

	/**
	 * The installation token, minted when there is none or it is about to expire.
	 *
	 * @return string
	 *
	 * @throws RuntimeException When GitHub does not return a token.
	 */
	public function __invoke(): string {
		$now = ($this->clock)();
		if ($this->token !== null && $now < ($this->expiresAt - self::RENEW_MARGIN)) {
			return $this->token;
		}

		$response = $this->http->request(
			'POST',
			rtrim($this->apiBase, '/').'/app/installations/'.$this->installationId.'/access_tokens',
			[
				'headers'     => [
					'Authorization'        => 'Bearer '.$this->appJwt(now: $now),
					'Accept'               => 'application/vnd.github+json',
					'X-GitHub-Api-Version' => '2022-11-28',
				],
				'http_errors' => false,
			]
		);
		if ($response->getStatusCode() !== 201) {
			throw new RuntimeException('GitHub refused the installation token request (HTTP '.$response->getStatusCode().').');
		}

		try {
			$data = json_decode((string) $response->getBody(), true, 8, JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			throw new RuntimeException('GitHub answered the installation token request with invalid JSON.');
		}

		if (is_array($data) === false || is_string($data['token'] ?? null) === false) {
			throw new RuntimeException('GitHub answered the installation token request without a token.');
		}

		$expires = strtotime((string) ($data['expires_at'] ?? ''));
		$this->token     = $data['token'];
		$this->expiresAt = $now + 3600;
		if ($expires !== false) {
			$this->expiresAt = $expires;
		}

		return $this->token;
	}//end __invoke()

	/**
	 * The App's JWT: RS256, issued 60 s in the past against clock drift, valid 9 minutes.
	 *
	 * @param int $now The current Unix time.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
	 */
	public function appJwt(int $now): string {
		$header  = self::b64(json: ['alg' => 'RS256', 'typ' => 'JWT']);
		$payload = self::b64(json: ['iat' => $now - 60, 'exp' => $now + 540, 'iss' => $this->appId]);
		$input   = $header.'.'.$payload;
		$sig     = '';
		if (openssl_sign($input, $sig, trim($this->privateKeyPem), OPENSSL_ALGO_SHA256) === false) {
			throw new RuntimeException('Could not sign the GitHub App JWT.');
		}

		return $input.'.'.rtrim(strtr(base64_encode($sig), '+/', '-_'), '=');
	}//end appJwt()

	/**
	 * Base64url of a JSON value.
	 *
	 * @param array<string, int|string> $json The value.
	 *
	 * @return string
	 */
	private static function b64(array $json): string {
		return rtrim(strtr(base64_encode((string) json_encode($json)), '+/', '-_'), '=');
	}//end b64()
}//end class

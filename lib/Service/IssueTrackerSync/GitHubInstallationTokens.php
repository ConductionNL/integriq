<?php

/**
 * Mints GitHub App installation tokens for every consumer of a GitHub App connection.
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
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * REQ-ITS-002: the sync authenticates as a GitHub App installation, never with a personal
 * token. A short-lived RS256 JWT signed with the App's private key is exchanged at
 * `POST /app/installations/{id}/access_tokens` for an installation token. The token lives in
 * this object's memory until shortly before it expires; it is never stored or logged.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-a-github-app-connection-is-one-shared-credential-req-gha-001
 */
final class GitHubInstallationTokens {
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
		self::assertAppCredential(
			credential: ['appId' => $this->appId, 'installationId' => $this->installationId, 'privateKeyPem' => $this->privateKeyPem]
		);
		$this->clock = $clock ?? static fn (): int => time();
	}//end __construct()

	/**
	 * Refuse anything that is not a GitHub App credential, a personal access token above all.
	 *
	 * @param array{appId: string, installationId: string, privateKeyPem: string} $credential The App id, installation id and private key.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException With the reason, never with the credential value.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
	 */
	public static function assertAppCredential(array $credential): void {
		$key = trim($credential['privateKeyPem']);
		self::refusePersonalToken(key: $key);
		if (preg_match('/^\d+$/', $credential['appId']) !== 1 || preg_match('/^\d+$/', $credential['installationId']) !== 1) {
			throw new InvalidArgumentException('The issue-tracker sync needs a GitHub App id and installation id (numbers).');
		}

		if (openssl_pkey_get_private($key) === false) {
			throw new InvalidArgumentException('The issue-tracker sync needs the GitHub App private key (PEM).');
		}
	}//end assertAppCredential()

	/**
	 * Refuse a personal access token, without echoing it.
	 *
	 * @param string $key The value given as the private key.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the value is a personal access token.
	 */
	private static function refusePersonalToken(string $key): void {
		foreach (self::PERSONAL_TOKEN_PREFIXES as $prefix) {
			if (str_starts_with($key, $prefix) === true) {
				throw new InvalidArgumentException('The issue-tracker sync needs a GitHub App installation; a personal access token is not accepted.');
			}
		}
	}//end refusePersonalToken()

	/**
	 * The installation token, minted when there is none or it is about to expire.
	 *
	 * @return string
	 *
	 * @throws RuntimeException When GitHub does not return a token.
	 */
	public function __invoke(): string {
		$now = ($this->clock)();
		if ($this->token === null || $now >= ($this->expiresAt - self::RENEW_MARGIN)) {
			$this->mint(now: $now);
		}

		return (string) $this->token;
	}//end __invoke()

	/**
	 * Mint a new installation token and keep it in memory.
	 *
	 * @param int $now The current Unix time.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When GitHub refuses or answers without a token.
	 */
	private function mint(int $now): void {
		$response = $this->tokenRequest(now: $now);
		if ($response->getStatusCode() !== 201) {
			throw new RuntimeException('GitHub refused the installation token request (HTTP '.$response->getStatusCode().').');
		}

		$data            = self::tokenAnswer(body: (string) $response->getBody());
		$expires         = strtotime((string) ($data['expires_at'] ?? ''));
		$this->token     = $data['token'];
		$this->expiresAt = ($now + 3600);
		if ($expires !== false) {
			$this->expiresAt = $expires;
		}
	}//end mint()

	/**
	 * POST the token request, signed with a fresh App JWT.
	 *
	 * @param int $now The current Unix time.
	 *
	 * @return ResponseInterface
	 */
	private function tokenRequest(int $now): ResponseInterface {
		return $this->http->request(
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
	}//end tokenRequest()

	/**
	 * Decode GitHub's token answer.
	 *
	 * @param string $body The response body.
	 *
	 * @return array{token: string, expires_at?: mixed}
	 *
	 * @throws RuntimeException When the body is not JSON or carries no token.
	 */
	private static function tokenAnswer(string $body): array {
		try {
			$data = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			throw new RuntimeException('GitHub answered the installation token request with invalid JSON.');
		}

		if (is_array($data) === false || is_string($data['token'] ?? null) === false) {
			throw new RuntimeException('GitHub answered the installation token request without a token.');
		}

		return $data;
	}//end tokenAnswer()

	/**
	 * The App's JWT: RS256, issued 60 s in the past against clock drift, valid 9 minutes.
	 *
	 * @param int $now The current Unix time.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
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

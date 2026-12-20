<?php

/**
 * The connection test of a GitHub App connection: who the App is, what it may do, which repositories it sees.
 *
 * @category Service
 * @package  OCA\Integriq\Service\GitHubApp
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

namespace OCA\Integriq\Service\GitHubApp;

use GuzzleHttp\ClientInterface;
use JsonException;
use Throwable;

/**
 * Three read-only calls: `GET /app` and `GET /app/installations/{id}` with the App's JWT, then
 * `GET /installation/repositories` with an installation token, which proves the key, the App id
 * and the installation id belong together. The answer names the granted permissions, the webhook
 * events, the repositories and, per consumer, what is missing (REQ-GHA-002, REQ-GHA-003). It never
 * carries the key, the token or the webhook secret; a failure names the step that failed.
 *
 * @spec openspec/changes/github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
 */
final class GitHubAppConnectionCheck {
	/**
	 * Repositories asked for in one page; more are counted, not listed.
	 */
	private const PAGE = 100;

	/**
	 * Constructor.
	 *
	 * @param GitHubAppCredentialReader $credentials The broker read of the App credential.
	 * @param GitHubAppPermissions      $permissions What each consumer needs.
	 */
	public function __construct(
		private readonly GitHubAppCredentialReader $credentials,
		private readonly GitHubAppPermissions $permissions=new GitHubAppPermissions(),
	) {
	}//end __construct()

	/**
	 * Test the connection held by a broker credential.
	 *
	 * @param string          $credentialId The broker credential id of the connection.
	 * @param ClientInterface $http         The HTTP client.
	 * @param string          $apiBase      The API origin.
	 *
	 * @return array<string, mixed> `ok`, and either `app`, `account`, `permissions`, `events`, `repositories`,
	 *         `repositoryCount`, `webhookSecret` and `warnings`, or `step` and `message`.
	 *
	 * @spec openspec/changes/github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
	 */
	public function check(string $credentialId, ClientInterface $http, string $apiBase='https://api.github.com'): array {
		try {
			$credential = $this->credentials->read(credentialId: $credentialId);
			$tokens     = new GitHubAppTokenProvider(http: $http, credential: $credential, apiBase: $apiBase);
		} catch (Throwable $failure) {
			return self::failed(step: 'credential', message: $failure->getMessage());
		}

		return $this->probe(
			tokens: $tokens,
			http: $http,
			base: rtrim($apiBase, '/'),
			installationId: $credential['installationId'],
			hasSecret: ($credential['webhookSecret'] ?? '') !== ''
		);
	}//end check()

	/**
	 * Run the three calls in order and stop at the first that fails.
	 *
	 * @param GitHubAppTokenProvider $tokens         The token provider.
	 * @param ClientInterface        $http           The HTTP client.
	 * @param string                 $base           The API origin without a trailing slash.
	 * @param string                 $installationId The installation id.
	 * @param bool                   $hasSecret      Whether a webhook secret is held.
	 *
	 * @return array<string, mixed>
	 */
	private function probe(GitHubAppTokenProvider $tokens, ClientInterface $http, string $base, string $installationId, bool $hasSecret): array {
		try {
			$jwt          = 'Bearer '.$tokens->appJwt(now: time());
			$app          = self::get(http: $http, url: $base.'/app', auth: $jwt, step: 'app');
			$installation = self::get(http: $http, url: $base.'/app/installations/'.$installationId, auth: $jwt, step: 'installation');
			$repoUrl      = $base.'/installation/repositories?per_page='.self::PAGE;
			$repos        = self::get(http: $http, url: $repoUrl, auth: 'Bearer '.$tokens(), step: 'repositories');
		} catch (Throwable $failure) {
			$step = 'token';
			if ($failure instanceof GitHubAppCallFailed) {
				$step = $failure->step;
			}

			return self::failed(step: $step, message: $failure->getMessage());
		}

		return $this->report(app: $app, installation: $installation, repos: $repos, hasSecret: $hasSecret);
	}//end probe()

	/**
	 * The successful answer.
	 *
	 * @param array<string, mixed> $app          The `GET /app` answer.
	 * @param array<string, mixed> $installation The `GET /app/installations/{id}` answer.
	 * @param array<string, mixed> $repos        The `GET /installation/repositories` answer.
	 * @param bool                 $hasSecret    Whether a webhook secret is held.
	 *
	 * @return array<string, mixed>
	 */
	private function report(array $app, array $installation, array $repos, bool $hasSecret): array {
		$permissions = self::objectOf(value: $installation['permissions'] ?? []);
		$events      = array_values(self::objectOf(value: $installation['events'] ?? []));
		$names       = [];
		foreach (self::objectOf(value: $repos['repositories'] ?? []) as $repo) {
			if (is_array($repo) === true && is_string($repo['full_name'] ?? null) === true) {
				$names[] = $repo['full_name'];
			}
		}

		return [
			'ok'              => true,
			'app'             => ['slug' => (string) ($app['slug'] ?? ''), 'name' => (string) ($app['name'] ?? '')],
			'account'         => (string) ($installation['account']['login'] ?? ''),
			'permissions'     => $permissions,
			'events'          => $events,
			'repositories'    => $names,
			'repositoryCount' => (int) ($repos['total_count'] ?? count($names)),
			'webhookSecret'   => $hasSecret,
			'warnings'        => $this->permissions->warnings(granted: $permissions, events: $events),
		];
	}//end report()

	/**
	 * A decoded JSON array or object, or an empty array for anything else.
	 *
	 * @param mixed $value The decoded value.
	 *
	 * @return array<mixed>
	 */
	private static function objectOf(mixed $value): array {
		if (is_array($value) === true) {
			return $value;
		}

		return [];
	}//end objectOf()

	/**
	 * One GET, decoded; any answer but 200 is a failure of that step.
	 *
	 * @param ClientInterface $http The HTTP client.
	 * @param string          $url  The URL.
	 * @param string          $auth The Authorization header value.
	 * @param string          $step The step name for the error.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws GitHubAppCallFailed When GitHub does not answer 200 with a JSON object.
	 */
	private static function get(ClientInterface $http, string $url, string $auth, string $step): array {
		$response = $http->request(
			'GET',
			$url,
			[
				'headers'     => [
					'Authorization'        => $auth,
					'Accept'               => 'application/vnd.github+json',
					'X-GitHub-Api-Version' => '2022-11-28',
				],
				'http_errors' => false,
			]
		);
		if ($response->getStatusCode() !== 200) {
			throw new GitHubAppCallFailed(step: $step, message: 'GitHub answered HTTP '.$response->getStatusCode().' at step '.$step.'.');
		}

		try {
			$data = json_decode((string) $response->getBody(), true, 64, JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			throw new GitHubAppCallFailed(step: $step, message: 'GitHub answered invalid JSON at step '.$step.'.');
		}

		if (is_array($data) === false) {
			throw new GitHubAppCallFailed(step: $step, message: 'GitHub answered without an object at step '.$step.'.');
		}

		return $data;
	}//end get()

	/**
	 * A failed test.
	 *
	 * @param string $step    The step that failed: credential, app, installation, token or repositories.
	 * @param string $message Why, without any secret.
	 *
	 * @return array{ok: false, step: string, message: string}
	 */
	private static function failed(string $step, string $message): array {
		return ['ok' => false, 'step' => $step, 'message' => $message];
	}//end failed()
}//end class

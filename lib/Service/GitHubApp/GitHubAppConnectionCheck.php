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
use Throwable;

/**
 * Three read-only calls: `GET /app` and `GET /app/installations/{id}` with the App's JWT, then
 * `GET /installation/repositories` with an installation token, which proves the key, the App id
 * and the installation id belong together. The answer names the granted permissions, the webhook
 * events, the repositories and, per consumer, what is missing (REQ-GHA-002, REQ-GHA-003). It never
 * carries the key, the token or the webhook secret; a failure names the step that failed.
 *
 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
 */
final class GitHubAppConnectionCheck {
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
	 *
	 * @return array<string, mixed> `ok`, and either `app`, `account`, `permissions`, `events`, `repositories`,
	 *         `repositoryCount`, `webhookSecret` and `warnings`, or `step` and `message`.
	 *
	 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
	 */
	public function check(string $credentialId, ClientInterface $http): array {
		try {
			$credential = $this->credentials->read(credentialId: $credentialId);
			$api        = new GitHubAppApi(http: $http, tokens: new GitHubAppTokenProvider(http: $http, credential: $credential));
		} catch (Throwable $failure) {
			return self::failed(step: 'credential', message: $failure->getMessage());
		}

		try {
			$answers = self::answers(api: $api, installationId: $credential['installationId']);
		} catch (GitHubAppCallFailed $failure) {
			return self::failed(step: $failure->step, message: $failure->getMessage());
		}

		return $this->report(answers: $answers, hasSecret: ($credential['webhookSecret'] ?? '') !== '');
	}//end check()

	/**
	 * Run the three calls in order and stop at the first that fails.
	 *
	 * @param GitHubAppApi $api            The calls.
	 * @param string       $installationId The installation id.
	 *
	 * @return array{app: array<string, mixed>, installation: array<string, mixed>, repositories: array<string, mixed>}
	 *
	 * @throws GitHubAppCallFailed Naming the step that failed.
	 */
	private static function answers(GitHubAppApi $api, string $installationId): array {
		$answers = [];
		foreach (self::steps(api: $api, installationId: $installationId) as $step => $call) {
			try {
				$answers[$step] = $call();
			} catch (Throwable $failure) {
				throw new GitHubAppCallFailed(step: $step, message: $failure->getMessage());
			}
		}

		return $answers;
	}//end answers()

	/**
	 * The three calls, in order, by step name.
	 *
	 * @param GitHubAppApi $api            The calls.
	 * @param string       $installationId The installation id.
	 *
	 * @return array<string, callable(): array<string, mixed>>
	 */
	private static function steps(GitHubAppApi $api, string $installationId): array {
		return [
			'app'          => static fn (): array => $api->asApp(path: '/app'),
			'installation' => static fn (): array => $api->asApp(path: '/app/installations/'.$installationId),
			'repositories' => static fn (): array => $api->asInstallation(path: '/installation/repositories?per_page=100'),
		];
	}//end steps()

	/**
	 * The successful answer.
	 *
	 * @param array<string, array<string, mixed>> $answers   The three answers, by step.
	 * @param bool                                $hasSecret Whether a webhook secret is held.
	 *
	 * @return array<string, mixed>
	 */
	private function report(array $answers, bool $hasSecret): array {
		$permissions = self::objectOf(value: $answers['installation']['permissions'] ?? []);
		$events      = array_values(self::objectOf(value: $answers['installation']['events'] ?? []));

		return [
			'ok'              => true,
			'app'             => self::appOf(app: $answers['app']),
			'account'         => (string) ($answers['installation']['account']['login'] ?? ''),
			'permissions'     => $permissions,
			'events'          => $events,
			'repositories'    => self::repositoryNames(repos: $answers['repositories']),
			'repositoryCount' => (int) ($answers['repositories']['total_count'] ?? 0),
			'webhookSecret'   => $hasSecret,
			'warnings'        => $this->permissions->warnings(granted: $permissions, events: $events),
		];
	}//end report()

	/**
	 * The App's slug and name.
	 *
	 * @param array<string, mixed> $app The `GET /app` answer.
	 *
	 * @return array{slug: string, name: string}
	 */
	private static function appOf(array $app): array {
		return ['slug' => (string) ($app['slug'] ?? ''), 'name' => (string) ($app['name'] ?? '')];
	}//end appOf()

	/**
	 * The full names of the listed repositories.
	 *
	 * @param array<string, mixed> $repos The `GET /installation/repositories` answer.
	 *
	 * @return list<string>
	 */
	private static function repositoryNames(array $repos): array {
		$names = [];
		foreach (self::objectOf(value: $repos['repositories'] ?? []) as $repo) {
			if (is_array($repo) === true && is_string($repo['full_name'] ?? null) === true) {
				$names[] = $repo['full_name'];
			}
		}

		return $names;
	}//end repositoryNames()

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
	 * A failed test.
	 *
	 * @param string $step    The step that failed: credential, app, installation or repositories.
	 * @param string $message Why, without any secret.
	 *
	 * @return array{ok: false, step: string, message: string}
	 */
	private static function failed(string $step, string $message): array {
		return ['ok' => false, 'step' => $step, 'message' => $message];
	}//end failed()
}//end class

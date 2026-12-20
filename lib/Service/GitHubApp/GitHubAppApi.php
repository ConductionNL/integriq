<?php

/**
 * Read-only GitHub calls of a GitHub App connection, as the App or as its installation.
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
use RuntimeException;

/**
 * A GET signed with the App's JWT (`asApp`) or with an installation token (`asInstallation`).
 * Any answer but 200 with a JSON object is an error that names the status, never a secret.
 *
 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
 */
final class GitHubAppApi {
	/**
	 * The GitHub API origin.
	 */
	private const BASE = 'https://api.github.com';

	/**
	 * Constructor.
	 *
	 * @param ClientInterface        $http   The HTTP client.
	 * @param GitHubAppTokenProvider $tokens The App JWT and installation tokens.
	 */
	public function __construct(
		private readonly ClientInterface $http,
		private readonly GitHubAppTokenProvider $tokens,
	) {
	}//end __construct()

	/**
	 * GET a path as the App (JWT).
	 *
	 * @param string $path The API path.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
	 */
	public function asApp(string $path): array {
		return $this->send(path: $path, auth: 'Bearer '.$this->tokens->appJwt(now: time()));
	}//end asApp()

	/**
	 * GET a path as the installation (installation token).
	 *
	 * @param string $path The API path.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
	 */
	public function asInstallation(string $path): array {
		return $this->send(path: $path, auth: 'Bearer '.($this->tokens)());
	}//end asInstallation()

	/**
	 * One GET; anything but 200 is an error.
	 *
	 * @param string $path The API path.
	 * @param string $auth The Authorization header value.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws RuntimeException When GitHub does not answer 200.
	 */
	private function send(string $path, string $auth): array {
		$response = $this->http->request(
			'GET',
			self::BASE.$path,
			[
				'headers'     => ['Authorization' => $auth, 'Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28'],
				'http_errors' => false,
			]
		);
		if ($response->getStatusCode() !== 200) {
			throw new RuntimeException('GitHub answered HTTP '.$response->getStatusCode().'.');
		}

		return self::decode(body: (string) $response->getBody());
	}//end send()

	/**
	 * Decode a JSON object.
	 *
	 * @param string $body The response body.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws RuntimeException When the body is not a JSON object.
	 */
	private static function decode(string $body): array {
		try {
			$data = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			throw new RuntimeException('GitHub answered invalid JSON.');
		}

		if (is_array($data) === false) {
			throw new RuntimeException('GitHub answered without an object.');
		}

		return $data;
	}//end decode()
}//end class

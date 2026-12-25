<?php

/**
 * Checks and reads GitHub's answer to an App manifest conversion.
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
use RuntimeException;

/**
 * Pure functions over the code GitHub hands back and the App its conversion answers with.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
 */
final class GitHubAppConversion {
	/**
	 * The headers GitHub's conversion endpoint expects.
	 */
	private const CONVERSION_HEADERS = ['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28'];

	/**
	 * POST the manifest code to GitHub's conversion endpoint.
	 *
	 * @param ClientInterface $http The HTTP client.
	 * @param string          $code The code.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws RuntimeException When GitHub does not answer 201 with an object.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public static function fetch(ClientInterface $http, string $code): array {
		$response = $http->request(
			'POST',
			'https://api.github.com/app-manifests/'.rawurlencode($code).'/conversions',
			['headers' => self::CONVERSION_HEADERS, 'http_errors' => false]
		);
		if ($response->getStatusCode() !== 201) {
			throw new RuntimeException(
				message: 'GitHub refused the App conversion (HTTP '.$response->getStatusCode().'). A code works once and for an hour: start again.'
			);
		}

		return self::conversionObject(body: (string) $response->getBody());
	}//end fetch()

	/**
	 * The message when GitHub created the App but integriq could not store it: name the App and the way back.
	 *
	 * @param string $slug   The App's slug on GitHub.
	 * @param string $reason Why storing failed (never a secret).
	 *
	 * @return string
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public static function recovery(string $slug, string $reason): string {
		return 'GitHub created the App "'.$slug.'", but integriq could not store it: '.$reason
			.' To recover, open https://github.com/settings/apps/'.$slug.' (or the organisation\'s App settings),'
			.' generate a private key and set a webhook secret,'
			.' install the App, then connect it under "I already have an App". Or delete the App on GitHub and start again.';
	}//end recovery()

	/**
	 * The code GitHub handed back, when it has the shape of one.
	 *
	 * @param mixed $code The code.
	 *
	 * @return string
	 *
	 * @throws RuntimeException When the code is missing or malformed.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public static function code(mixed $code): string {
		if (is_string($code) === false || preg_match('/^[A-Za-z0-9_-]{1,100}$/', $code) !== 1) {
			throw new RuntimeException(message: 'GitHub sent no usable code back. Start again with Create GitHub App.');
		}

		return $code;
	}//end code()

	/**
	 * GitHub's conversion answer, once it carries an App id, a slug and a key.
	 *
	 * @param array<string, mixed> $app The conversion answer.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws RuntimeException When the id, slug or key is missing.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public static function convertedApp(array $app): array {
		$app['slug'] = (string) ($app['slug'] ?? '');
		$idUsable    = (is_int($app['id'] ?? null) === true || is_string($app['id'] ?? null) === true);
		if ($idUsable === false || preg_match('/^[a-z0-9-]+$/', $app['slug']) !== 1 || is_string($app['pem'] ?? null) === false) {
			throw new RuntimeException(message: 'GitHub answered the conversion without an App id, slug or key.');
		}

		return $app;
	}//end convertedApp()

	/**
	 * The connection JSON for a converted App: id, key and whichever secrets GitHub sent along.
	 *
	 * @param array<string, mixed> $app The checked conversion answer.
	 *
	 * @return array<string, string>
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public static function appSecret(array $app): array {
		$secret = ['appId' => (string) $app['id'], 'installationId' => '', 'privateKeyPem' => $app['pem']];
		foreach (['webhookSecret' => 'webhook_secret', 'clientSecret' => 'client_secret', 'clientId' => 'client_id'] as $field => $answer) {
			if (is_string($app[$answer] ?? null) === true && $app[$answer] !== '') {
				$secret[$field] = $app[$answer];
			}
		}

		return $secret;
	}//end appSecret()

	/**
	 * The public facts of a converted App, before it is installed.
	 *
	 * @param array<string, mixed> $app          The checked conversion answer.
	 * @param string               $credentialId The minted credential.
	 *
	 * @return array<string, string>
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public static function appFacts(array $app, string $credentialId): array {
		return [
			'credentialId'   => $credentialId,
			'appId'          => (string) $app['id'],
			'slug'           => $app['slug'],
			'name'           => (string) ($app['name'] ?? $app['slug']),
			'owner'          => (string) ($app['owner']['login'] ?? ''),
			'ownerType'      => (string) ($app['owner']['type'] ?? ''),
			'installationId' => '',
		];
	}//end appFacts()

	/**
	 * The conversion answer's body as an object.
	 *
	 * @param string $body The response body.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws RuntimeException When the body is not a JSON object.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public static function conversionObject(string $body): array {
		$data = json_decode($body, true);
		if (is_array($data) === false) {
			throw new RuntimeException(message: 'GitHub answered the conversion without an object.');
		}

		return $data;
	}//end conversionObject()
}//end class

<?php

/**
 * Reads a GitHub App connection from OpenRegister's credential broker.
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

use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\BrokeredCallServiceInterface;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Throwable;

/**
 * A GitHub App connection is an inject-only broker secret holding a JSON object with `appId`,
 * `installationId`, `privateKeyPem` and, optionally, `webhookSecret`. Every consumer (the
 * issue-tracker sync first) names the connection by its credential id and never holds a token of
 * its own (REQ-GHA-001). The value is handed to the token provider and never
 * logged; an error names the problem, never the secret (REQ-ITS-002).
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-a-github-app-connection-is-one-shared-credential-req-gha-001
 */
final class GitHubAppCredentialReader {
	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container The server container, to reach the optional broker.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
	) {
	}//end __construct()

	/**
	 * Read and decode the credential. Every background job (poll, write-back, case publish) reads the App
	 * through here: this is the seam that switches to OpenRegister's sessionless system-operation resolve
	 * once lane or-sessionless-inject-resolve lands; today it resolves as the current session.
	 *
	 * @param string $credentialId The broker credential id.
	 *
	 * @return array{appId: string, installationId: string, privateKeyPem: string, webhookSecret?: string}
	 *
	 * @throws RuntimeException When the broker is missing, refuses, or the secret is not an App credential.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
	 */
	public function read(string $credentialId): array {
		try {
			$broker = $this->container->get(BrokeredCallService::BROKER_CLASS);
			$secret = $broker->resolveInjectable($credentialId, BrokeredCallServiceInterface::APP_ID);
		} catch (Throwable $exception) {
			throw new RuntimeException(message: 'The GitHub App credential could not be read ('.$exception::class.').');
		}

		if (is_string($secret) === false) {
			throw new RuntimeException(message: 'The GitHub App credential is a host-locked proxy credential; use an inject-only credential.');
		}

		return self::decode(secret: $secret);
	}//end read()

	/**
	 * Decode the stored JSON.
	 *
	 * @param string $secret The stored value.
	 *
	 * @return array{appId: string, installationId: string, privateKeyPem: string, webhookSecret?: string}
	 *
	 * @throws RuntimeException When a field is missing.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
	 */
	public static function decode(string $secret): array {
		$decoded = json_decode($secret, true);
		if (is_array($decoded) === false) {
			throw new RuntimeException(message: 'The GitHub App credential must hold a JSON object with appId, installationId and privateKeyPem.');
		}

		$credential = [
			'appId' => self::field(decoded: $decoded, name: 'appId'),
			'installationId' => self::field(decoded: $decoded, name: 'installationId'),
			'privateKeyPem' => self::field(decoded: $decoded, name: 'privateKeyPem'),
		];
		if (is_string($decoded['webhookSecret'] ?? null) === true && $decoded['webhookSecret'] !== '') {
			$credential['webhookSecret'] = $decoded['webhookSecret'];
		}

		return $credential;
	}//end decode()

	/**
	 * One field of the credential, as a non-empty string; a numeric id is accepted as a number.
	 *
	 * @param array<mixed> $decoded The decoded credential.
	 * @param string       $name    The field.
	 *
	 * @return string
	 *
	 * @throws RuntimeException When the field is missing or empty.
	 */
	private static function field(array $decoded, string $name): string {
		$value = ($decoded[$name] ?? null);
		if (is_int($value) === true) {
			$value = (string) $value;
		}

		if (is_string($value) === false || $value === '') {
			throw new RuntimeException(message: 'The GitHub App credential has no '.$name.'.');
		}

		return $value;
	}//end field()
}//end class

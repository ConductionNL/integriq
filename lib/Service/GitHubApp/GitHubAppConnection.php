<?php

/**
 * The entry point other parts of integriq use for a GitHub App connection.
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

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use RuntimeException;

/**
 * Tests the connection a broker credential id names (REQ-GHA-002). The admin endpoint calls this
 * class only, so the token, call and permission classes stay inside the GitHubApp service.
 *
 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
 */
final class GitHubAppConnection {
	/**
	 * Constructor.
	 *
	 * @param GitHubAppConnectionCheck $check      The connection test.
	 * @param GitHubAppDisconnect|null $disconnect Removes the connection; the container always gives one.
	 */
	public function __construct(
		private readonly GitHubAppConnectionCheck $check,
		private readonly ?GitHubAppDisconnect $disconnect=null,
	) {
	}//end __construct()

	/**
	 * Test the connection.
	 *
	 * @param string               $credentialId The broker credential id of the connection.
	 * @param ClientInterface|null $http         The HTTP client; null for a new Guzzle client.
	 *
	 * @return array<string, mixed> The answer of GitHubAppConnectionCheck::check.
	 *
	 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
	 */
	public function test(string $credentialId, ?ClientInterface $http=null): array {
		return $this->check->check(credentialId: $credentialId, http: ($http ?? new Client(['timeout' => 30])));
	}//end test()

	/**
	 * Disconnect the App (REQ-GHA-010).
	 *
	 * @return array{disconnected: bool, credentialRemoved: bool, brokerMessage: string, appSettingsUrl: string}
	 *
	 * @throws RuntimeException When no disconnect service was given.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010
	 */
	public function disconnect(): array {
		if ($this->disconnect === null) {
			throw new RuntimeException(message: 'The GitHub App cannot be disconnected here.');
		}

		return $this->disconnect->disconnect();
	}//end disconnect()
}//end class

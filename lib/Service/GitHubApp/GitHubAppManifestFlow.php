<?php

/**
 * The entry point of the one-click GitHub App creation for integriq's controllers.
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

/**
 * Keeps controllers to one small dependency: the work happens in GitHubAppManifestSteps.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
 */
final class GitHubAppManifestFlow {
	/**
	 * Constructor.
	 *
	 * @param GitHubAppManifestSteps $steps The creation flow's steps.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function __construct(
		private readonly GitHubAppManifestSteps $steps,
	) {
	}//end __construct()

	/**
	 * The connection's public facts (never a secret).
	 *
	 * @return array<string, string>
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function facts(): array {
		return $this->steps->facts();
	}//end facts()

	/**
	 * The default App name.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	public function defaultName(): string {
		return $this->steps->defaultName();
	}//end defaultName()

	/**
	 * Whether GitHub can reach this instance's webhook URL.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	public function webhookPublic(): bool {
		return $this->steps->webhookPublic();
	}//end webhookPublic()

	/**
	 * Start a creation: the manifest and where to post it.
	 *
	 * @param string               $userId The administrator.
	 * @param array<string, mixed> $form   The start form: ownerType, organization and name.
	 *
	 * @return array{action: string, manifest: string, webhookActive: bool}
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	public function start(string $userId, array $form): array {
		return $this->steps->start(userId: $userId, form: $form);
	}//end start()

	/**
	 * Exchange GitHub's code; answers where to send the browser next.
	 *
	 * @param string               $userId The administrator.
	 * @param array<string, mixed> $query  The callback query: code and state.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function convert(string $userId, array $query): string {
		return $this->steps->convert(userId: $userId, query: $query);
	}//end convert()

	/**
	 * Record the installation and run the connection test.
	 *
	 * @param string $userId         The administrator.
	 * @param mixed  $installationId The installation id from GitHub's setup redirect.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function install(string $userId, mixed $installationId): array {
		return $this->steps->install(userId: $userId, installationId: $installationId);
	}//end install()

	/**
	 * Store and test an App the administrator already has.
	 *
	 * @param string               $userId The administrator.
	 * @param array<string, mixed> $form   The manual form: appId, installationId, privateKeyPem and webhookSecret.
	 *
	 * @return array{credentialId: string, test: array<string, mixed>}
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-existing-app-is-connected-by-hand-req-gha-007
	 */
	public function manual(string $userId, array $form): array {
		return $this->steps->manual(userId: $userId, form: $form);
	}//end manual()
}//end class

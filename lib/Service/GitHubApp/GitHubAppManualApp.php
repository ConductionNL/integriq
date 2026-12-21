<?php

/**
 * An existing GitHub App an administrator connects by hand.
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
 * The fields of the manual fallback ("I already have an App").
 *
 * @SuppressWarnings(PHPMD.StaticAccess) GitHubAppOwner::text is a pure function over one form value.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-existing-app-is-connected-by-hand-req-gha-007
 */
final class GitHubAppManualApp {
	/**
	 * Constructor.
	 *
	 * @param string $appId          The App id.
	 * @param string $installationId The installation id.
	 * @param string $privateKeyPem  The uploaded private key.
	 * @param string $webhookSecret  The webhook secret, or ''.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-existing-app-is-connected-by-hand-req-gha-007
	 */
	public function __construct(
		public readonly string $appId,
		public readonly string $installationId,
		public readonly string $privateKeyPem,
		public readonly string $webhookSecret,
	) {
	}//end __construct()

	/**
	 * The App from the manual form.
	 *
	 * @param array<string, mixed> $form The form: appId, installationId, privateKeyPem and webhookSecret.
	 *
	 * @return self
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-existing-app-is-connected-by-hand-req-gha-007
	 */
	public static function fromForm(array $form): self {
		return new self(
			appId: GitHubAppOwner::text(value: ($form['appId'] ?? '')),
			installationId: GitHubAppOwner::text(value: ($form['installationId'] ?? '')),
			privateKeyPem: GitHubAppOwner::text(value: ($form['privateKeyPem'] ?? '')),
			webhookSecret: GitHubAppOwner::text(value: ($form['webhookSecret'] ?? ''))
		);
	}//end fromForm()

	/**
	 * The connection JSON the broker stores.
	 *
	 * @return array<string, string>
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-existing-app-is-connected-by-hand-req-gha-007
	 */
	public function secret(): array {
		$secret = ['appId' => $this->appId, 'installationId' => $this->installationId, 'privateKeyPem' => $this->privateKeyPem];
		if ($this->webhookSecret !== '') {
			$secret['webhookSecret'] = $this->webhookSecret;
		}

		return $secret;
	}//end secret()

	/**
	 * The connection's public facts once the App is stored (never a secret).
	 *
	 * @param string $credentialId The minted credential.
	 *
	 * @return array<string, string>
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-existing-app-is-connected-by-hand-req-gha-007
	 */
	public function facts(string $credentialId): array {
		return [
			'credentialId'   => $credentialId,
			'appId'          => $this->appId,
			'slug'           => '',
			'name'           => '',
			'owner'          => '',
			'installationId' => $this->installationId,
		];
	}//end facts()
}//end class

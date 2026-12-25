<?php

/**
 * Removes integriq's GitHub App connection: its facts, the sync's pointer to it and its broker credential.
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

use OCP\IConfig;
use RuntimeException;

/**
 * Disconnects the GitHub App (REQ-GHA-010). integriq's own values are always cleared, also when the broker
 * refuses to remove the credential, so a new App can be connected and wired afterwards. The App itself lives
 * on GitHub: the answer names its settings page so the administrator can delete or uninstall it there.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010
 */
final class GitHubAppDisconnect {
	/**
	 * The app config key of the issue sync settings (self::SYNC_KEY).
	 */
	private const SYNC_KEY = 'issue_tracker_sync';

	/**
	 * Constructor.
	 *
	 * @param GitHubAppConnectionFacts $facts  The connection's public facts.
	 * @param GitHubAppCredentialStore $store  The broker credential of the connection.
	 * @param IConfig                  $config The config holding issue_tracker_sync.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010
	 */
	public function __construct(
		private readonly GitHubAppConnectionFacts $facts,
		private readonly GitHubAppCredentialStore $store,
		private readonly IConfig $config,
	) {
	}//end __construct()

	/**
	 * Disconnect the App.
	 *
	 * @return array{disconnected: bool, credentialRemoved: bool, brokerMessage: string, appSettingsUrl: string}
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010
	 */
	public function disconnect(): array {
		$facts        = $this->facts->read();
		$credentialId = trim($facts['credentialId'] ?? '');
		$this->releaseSync(credentialId: $credentialId);
		$refusal = $this->forgetCredential(credentialId: $credentialId);
		$this->facts->forget();

		return [
			'disconnected'      => true,
			'credentialRemoved' => ($refusal === ''),
			'brokerMessage'     => $refusal,
			'appSettingsUrl'    => self::appSettingsUrl(facts: $facts),
		];
	}//end disconnect()

	/**
	 * Drop issue_tracker_sync.credentialId when it names this connection, so a new App gets wired.
	 *
	 * @param string $credentialId The connection's credential id.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010
	 */
	private function releaseSync(string $credentialId): void {
		$sync = json_decode((string) $this->config->getAppValue('integriq', self::SYNC_KEY, ''), true);
		if ($credentialId === '' || is_array($sync) === false || trim((string) ($sync['credentialId'] ?? '')) !== $credentialId) {
			return;
		}

		unset($sync['credentialId']);
		$this->config->setAppValue('integriq', self::SYNC_KEY, json_encode($sync, (JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)));
	}//end releaseSync()

	/**
	 * Remove the credential through the broker; answers why it could not, or ''.
	 *
	 * @param string $credentialId The connection's credential id.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010
	 */
	private function forgetCredential(string $credentialId): string {
		if ($credentialId === '') {
			return '';
		}

		try {
			$this->store->forget(credentialId: $credentialId);
		} catch (RuntimeException $exception) {
			return $exception->getMessage();
		}

		return '';
	}//end forgetCredential()

	/**
	 * The App's settings page on GitHub, where it is deleted; '' when integriq does not know its slug.
	 *
	 * @param array<string, string> $facts The connection's public facts.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010
	 */
	public static function appSettingsUrl(array $facts): string {
		$slug  = rawurlencode($facts['slug'] ?? '');
		$owner = rawurlencode($facts['owner'] ?? '');
		$pages = [
			'Organization' => 'https://github.com/organizations/'.$owner.'/settings/apps/'.$slug,
			'User'         => 'https://github.com/settings/apps/'.$slug,
		];
		if ($slug === '') {
			return '';
		}

		return ($pages[$facts['ownerType'] ?? ''] ?? 'https://github.com/apps/'.$slug);
	}//end appSettingsUrl()
}//end class

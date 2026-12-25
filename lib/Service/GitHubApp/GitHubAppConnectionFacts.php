<?php

/**
 * The public facts of the GitHub App connection, kept in app config.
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

/**
 * The App id, slug, name, owner, installation id and credential id of the connection: never a secret.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
 */
final class GitHubAppConnectionFacts {
	/**
	 * The app config key holding the connection's public facts.
	 */
	public const KEY = 'github_app_connection';

	/**
	 * Constructor.
	 *
	 * @param IConfig $config The config.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function __construct(
		private readonly IConfig $config,
	) {
	}//end __construct()

	/**
	 * The connection's public facts (never a secret).
	 *
	 * @return array<string, string>
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function read(): array {
		$facts = json_decode((string) $this->config->getAppValue('integriq', self::KEY, ''), true);
		if (is_array($facts) === false) {
			return [];
		}

		$strings = [];
		foreach ($facts as $key => $value) {
			$strings[(string) $key] = '';
			if (is_scalar($value) === true) {
				$strings[(string) $key] = (string) $value;
			}
		}

		return $strings;
	}//end read()

	/**
	 * Keep the public facts.
	 *
	 * @param array<string, string> $facts The facts.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function remember(array $facts): void {
		$this->config->setAppValue('integriq', self::KEY, json_encode($facts, JSON_THROW_ON_ERROR));
	}//end remember()

	/**
	 * Drop the public facts: integriq no longer knows the connection.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010
	 */
	public function forget(): void {
		$this->config->deleteAppValue('integriq', self::KEY);
	}//end forget()
}//end class

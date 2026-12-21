<?php

/**
 * The absolute integriq URLs a GitHub App manifest points at.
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
 * The instance homepage and the absolute integriq routes GitHub sends the browser and the webhook to.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
 */
final class GitHubAppManifestUrls {
	/**
	 * Constructor.
	 *
	 * @param string $homepage The instance URL.
	 * @param string $webhook  The absolute issue webhook URL.
	 * @param string $redirect The absolute manifest callback URL.
	 * @param string $setup    The absolute install callback URL.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	public function __construct(
		public readonly string $homepage,
		public readonly string $webhook,
		public readonly string $redirect,
		public readonly string $setup,
	) {
	}//end __construct()
}//end class

<?php

/**
 * One write of a GitHub App connection to the credential broker.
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

use SensitiveParameter;

/**
 * Who writes, which credential (a new label on mint, the id on rewrite) and the connection JSON.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
 */
final class GitHubAppCredentialWrite {
	/**
	 * Constructor.
	 *
	 * @param string               $userId The administrator.
	 * @param string               $target The credential name on a mint, the credential id on a rewrite.
	 * @param array<string, mixed> $secret The connection JSON.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function __construct(
		public readonly string $userId,
		public readonly string $target,
		#[SensitiveParameter] public readonly array $secret,
	) {
	}//end __construct()

	/**
	 * The connection JSON as the broker stores it.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function value(): string {
		return json_encode($this->secret, (JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
	}//end value()
}//end class

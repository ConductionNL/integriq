<?php

/**
 * Integriq WebhookTrust.
 *
 * Merges a submitted webhook signature trust with the stored one, so a blank secret keeps the stored secret and a broker credential is never dropped.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

/**
 * Merges a submitted webhook signature trust with the stored one, so a blank secret keeps the stored secret and a broker credential is never dropped.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
 */
final class WebhookTrust {

	/**
	 * The submitted trust, keeping the stored secret when none was sent and a broker credential a GitHub App named.
	 *
	 * @param array<string, mixed> $trust  The submitted trust.
	 * @param array<string, mixed> $stored The stored trust.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
	 */
	public function keptTrust(array $trust, array $stored): array {
		if ($trust['secret'] === '') {
			$trust['secret'] = (string)($stored['secret'] ?? '');
		}

		if ((string)($stored['credentialRef'] ?? '') !== '') {
			$trust['credentialRef'] = (string)$stored['credentialRef'];
		}

		return $trust;

	}//end keptTrust()

}//end class

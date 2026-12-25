<?php

/**
 * Integriq WebhookTrust.
 *
 * The trust settings of a webhook connection: what the settings page shows
 * of them, and which stored values a save keeps.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Intake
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

namespace OCA\Integriq\Service\Intake;

use OCA\Integriq\Service\WebhookSignatureServiceInterface;

/**
 * Describes and keeps the trust settings of a webhook connection.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
 */
final class WebhookTrust {

	/**
	 * The trust part of a webhook's state, without its secret.
	 *
	 * @param WebhookProfile $profile The webhook.
	 * @param mixed $trust The stored `authorizationConfiguration`.
	 *
	 * @return array{scheme: string, secretConfigured: bool, header: string, toleranceSeconds: int}
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
	 */
	public static function describe(WebhookProfile $profile, mixed $trust): array {
		if (is_array($trust) === false) {
			$trust = [];
		}

		return [
			'scheme' => (string)($trust['scheme'] ?? $profile->defaultScheme),
			'secretConfigured' => ((string)($trust['secret'] ?? '') !== '' || (string)($trust['credentialRef'] ?? '') !== ''),
			'header' => (string)($trust['header'] ?? $profile->defaultHeader),
			'toleranceSeconds' => (int)($trust['toleranceSeconds'] ?? WebhookSignatureServiceInterface::DEFAULT_TOLERANCE_SECONDS),
		];

	}//end describe()

	/**
	 * The submitted trust, keeping the stored secret when none was sent and a broker credential a GitHub App named.
	 *
	 * @param array<string, mixed> $trust The submitted trust.
	 * @param array<string, mixed> $stored The stored trust.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
	 */
	public static function kept(array $trust, array $stored): array {
		if ($trust['secret'] === '') {
			$trust['secret'] = (string)($stored['secret'] ?? '');
		}

		if ((string)($stored['credentialRef'] ?? '') !== '') {
			$trust['credentialRef'] = (string)$stored['credentialRef'];
		}

		return $trust;
	}//end kept()

}//end class

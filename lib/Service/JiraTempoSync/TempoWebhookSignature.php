<?php

/**
 * Verifies a Tempo Cloud webhook delivery.
 *
 * @category Service
 * @package  OCA\Integriq\Service\JiraTempoSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\JiraTempoSync;

use SensitiveParameter;

/**
 * Tempo Cloud v4 signs every delivery of a webhook subscription with the
 * subscription's `sharedSecret`: `Tempo-Signature` is the hex HMAC-SHA256 of the
 * raw body followed by the `Tempo-Timestamp` header. A delivery without a valid
 * signature is refused before it is read.
 *
 * Each subscription (one per event) has its own secret, so the stored value is
 * a JSON object, event => secret (`TempoSecretWriter`); a delivery verifies when
 * it is signed under any of them. A plain string is taken as the one secret.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
 */
final class TempoWebhookSignature {
	/**
	 * Constructor.
	 *
	 * @param string $secret The stored secret, resolved from the credential broker.
	 */
	public function __construct(
		#[SensitiveParameter]
		private readonly string $secret,
	) {
	}//end __construct()

	/**
	 * Whether a delivery's signature matches its raw body and timestamp.
	 *
	 * @param string                $body    The raw request body.
	 * @param array<string, string> $headers `Tempo-Timestamp` and `Tempo-Signature`, '' when absent.
	 *
	 * @return bool True only for a valid signature under the secret.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
	 */
	public function verify(string $body, array $headers): bool {
		$timestamp = trim($headers['Tempo-Timestamp'] ?? '');
		$signature = strtolower(trim($headers['Tempo-Signature'] ?? ''));
		if ($timestamp === '' || $signature === '') {
			return false;
		}

		foreach ($this->secrets() as $secret) {
			if (hash_equals(hash_hmac('sha256', $body.$timestamp, $secret), $signature) === true) {
				return true;
			}
		}

		return false;
	}//end verify()

	/**
	 * The secrets in the stored value, empty ones left out.
	 *
	 * @return list<string> The secrets.
	 */
	private function secrets(): array {
		$decoded = json_decode($this->secret, true);
		if (is_array($decoded) === false) {
			$decoded = [$this->secret];
		}

		return array_values(array_filter($decoded, static fn (mixed $secret): bool => is_string($secret) === true && $secret !== ''));
	}//end secrets()
}//end class

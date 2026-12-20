<?php

/**
 * Verifies the signature of a Jira Cloud webhook delivery.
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
 * A Jira Cloud admin webhook registered with a secret signs each delivery
 * with HMAC-SHA256 over the raw body, sent as `X-Hub-Signature: sha256=<hex>`.
 * A delivery without a valid signature is refused before it is read.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
 */
final class JiraWebhookSignature {
	/**
	 * The only signing method Jira uses.
	 */
	private const METHOD = 'sha256';

	/**
	 * Constructor.
	 *
	 * @param string $secret The webhook secret, resolved from the credential broker.
	 */
	public function __construct(
		#[SensitiveParameter]
		private readonly string $secret,
	) {
	}//end __construct()

	/**
	 * Whether a delivery's signature header matches its raw body.
	 *
	 * @param string $body   The raw request body.
	 * @param string $header The `X-Hub-Signature` header, '' when absent.
	 *
	 * @return bool True only for a valid signature under the secret.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function verify(string $body, string $header): bool {
		$parts = explode('=', trim($header), 2);
		if ($this->secret === '' || count($parts) !== 2 || $parts[0] !== self::METHOD) {
			return false;
		}

		return hash_equals(hash_hmac(self::METHOD, $body, $this->secret), strtolower($parts[1]));
	}//end verify()
}//end class

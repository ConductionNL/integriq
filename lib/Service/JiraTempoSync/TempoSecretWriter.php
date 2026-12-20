<?php

/**
 * Writes the Tempo subscriptions' shared secrets into their broker credential.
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

/**
 * Tempo hands out a subscription's shared secret only in its create answer, so
 * integriq writes it over the inject-only broker credential the admin made for
 * it (setting `tempoWebhookSecret`). The stored value is a JSON object, event
 * => secret; it never reaches the app config or a log.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
 */
interface TempoSecretWriter {
	/**
	 * Write the secrets over the credential.
	 *
	 * @param string                $credentialId The broker credential id.
	 * @param array<string, string> $secrets      Event => shared secret.
	 *
	 * @return bool True when the broker took the write.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
	 */
	public function write(string $credentialId, array $secrets): bool;
}//end interface

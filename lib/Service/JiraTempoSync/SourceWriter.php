<?php

/**
 * Sends one configuration call to a seeded source.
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
 * The sync never writes Jira or Tempo data. Its only call that changes anything
 * on the source is its own webhook: registering it and removing it again
 * (REQ-JTS-008). The answer has the shape of {@see SourceReader::get()}.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
 */
interface SourceWriter {
	/**
	 * Send one call with a JSON body.
	 *
	 * @param string               $slug     The source slug (jira-cloud).
	 * @param string               $endpoint The path on the source.
	 * @param string               $method   POST or DELETE.
	 * @param array<string, mixed> $body     The JSON body; empty sends none.
	 *
	 * @return array{status: int, body: array<string, mixed>, retryAfter: int|null, error: string} The answer.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function send(string $slug, string $endpoint, string $method, array $body=[]): array;
}//end interface

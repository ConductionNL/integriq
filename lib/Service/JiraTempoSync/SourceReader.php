<?php

/**
 * One read from the Jira or Tempo source.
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
 * Reads a page from a seeded source by slug, never writing to it.
 *
 * The answer is `status` (0 when no call was made), the decoded `body`,
 * `retryAfter` in seconds when the source asked the caller to wait, and
 * `error` (empty on a 2xx).
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
interface SourceReader {
	/**
	 * GET one endpoint of a source.
	 *
	 * @param string               $slug     The source slug (jira-cloud, tempo-cloud).
	 * @param string               $endpoint The path on the source.
	 * @param array<string, mixed> $query    The query parameters.
	 *
	 * @return array{status: int, body: array<string, mixed>, retryAfter: int|null, error: string} The answer.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function get(string $slug, string $endpoint, array $query=[]): array;
}//end interface

<?php

/**
 * Writes one synced object, skipping it when nothing changed.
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
 * Upserts a payload under its `@self.id`.
 *
 * Returns `created`, `updated` or `unchanged`. An object whose stored fields
 * already equal the payload is not written, so a second run over the same data
 * changes nothing (REQ-JTS-004). A dry run reads and compares, and writes nothing.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
interface ObjectUpserter {
	/**
	 * Upsert one payload.
	 *
	 * @param array<string, mixed> $target  `register` and `schema` (slugs) and `dryRun` (compare only; absent counts
	 *                                      as a dry run).
	 * @param array<string, mixed> $payload The payload, with `@self.id`.
	 *
	 * @return string `created`, `updated` or `unchanged`.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function upsert(array $target, array $payload): string;
}//end interface

<?php

/**
 * Lists the cases the Jira sync wrote.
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
 * Lists the cases of one case type, for the weekly reconcile.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
interface CaseIndex {
	/**
	 * Every case of a case type, each with its `id` and stored fields.
	 *
	 * @param string $register The register slug.
	 * @param string $schema   The schema slug.
	 * @param string $caseType The case type uuid.
	 *
	 * @return list<array<string, mixed>> The cases.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function cases(string $register, string $schema, string $caseType): array;

	/**
	 * One stored case by its uuid.
	 *
	 * @param string $uuid The case uuid.
	 *
	 * @return array<string, mixed>|null The case with its `id`, or null when it is not stored.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function find(string $uuid): array|null;
}//end interface

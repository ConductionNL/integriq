<?php

/**
 * Lists the pipelinq pipelines of a title, for the CRM read.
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
 * Lists the pipelinq pipelines of one title, for the CRM read (`CrmPipelines`).
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
interface PipelineIndex {
	/**
	 * Every pipeline with this title, each with its `id`, `title` and `stages`.
	 *
	 * @param string $register The register slug.
	 * @param string $schema   The schema slug.
	 * @param string $title    The pipeline title.
	 *
	 * @return list<array<string, mixed>> The pipelines.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function pipelines(string $register, string $schema, string $title): array;
}//end interface

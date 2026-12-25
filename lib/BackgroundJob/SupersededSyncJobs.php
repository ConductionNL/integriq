<?php

/**
 * The background jobs whose work a configuration package's flows took over.
 *
 * @category BackgroundJob
 * @package  OCA\Integriq\BackgroundJob
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\BackgroundJob;

/**
 * Lists the jobs that no longer run because flows do their work; RemoveSupersededSyncJobs removes
 * their scheduled rows on upgrade. Kept beside the jobs, so the list and the classes go together.
 *
 * @spec openspec/changes/integrations-as-flow-configuration/specs/issue-tracker-sync/spec.md#requirement-the-old-github-issue-sync-runs-no-more-req-its-021
 */
final class SupersededSyncJobs {
	/**
	 * The superseded job classes: the GitHub issue poll and write-back, replaced by the
	 * github-issues package.
	 *
	 * @var list<class-string<\OCP\BackgroundJob\IJob>>
	 */
	public const CLASSES = [
		IssueTrackerPollJob::class,
		IssueWriteBackJob::class,
	];
}//end class

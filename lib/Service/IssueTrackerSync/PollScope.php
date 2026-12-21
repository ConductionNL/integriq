<?php

/**
 * The tracker, the configuration and the time of one polling run.
 *
 * @category Service
 * @package  OCA\Integriq\Service\IssueTrackerSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\IssueTrackerSync;

/**
 * Carries the adapter, the configuration and the run's time of a poll together.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
 */
final class PollScope {
	/**
	 * Constructor.
	 *
	 * @param IssueTrackerAdapter $adapter The tracker.
	 * @param IssueSyncConfig     $config  The configuration.
	 * @param integer             $now     The time of this run (Unix seconds).
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
	 */
	public function __construct(
		public readonly IssueTrackerAdapter $adapter,
		public readonly IssueSyncConfig $config,
		public readonly int $now,
	) {
	}//end __construct()
}//end class

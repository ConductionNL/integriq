<?php

/**
 * What the case mapper needs besides the issue: configuration, case type and current entries.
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
 * The context of one case write: the configuration (user map, adapter, property definitions), the
 * case type, and the case's current `properties` entries, which are kept beside the tracker's.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
 */
final class CaseContext {
	/**
	 * Constructor.
	 *
	 * @param IssueSyncConfig $config   The configuration.
	 * @param string          $caseType The case type id.
	 * @param mixed           $current  The case's current `properties`, if any.
	 */
	public function __construct(
		public readonly IssueSyncConfig $config,
		public readonly string $caseType,
		public readonly mixed $current=[],
	) {
	}//end __construct()
}//end class

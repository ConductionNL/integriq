<?php

/**
 * What one inbound tracker event did to its case.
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
 * The result of applying one inbound event: what happened, to which case, and the logins no user
 * maps. The run log of REQ-ITS-009 counts these.
 *
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
 */
final class InboundOutcome {
	public const CREATED      = 'created';
	public const UPDATED      = 'updated';
	public const OUT_OF_SCOPE = 'out-of-scope';
	public const SKIPPED      = 'skipped';
	public const PLANNED      = 'planned';
	public const NOTED        = 'noted';
	public const DUPLICATE    = 'duplicate';

	/**
	 * Constructor.
	 *
	 * @param string               $result   One of the constants.
	 * @param string               $reason   Why, for the log.
	 * @param string|null          $caseId   The case written, if any.
	 * @param array<string, mixed> $fields   The fields written or planned.
	 * @param list<string>         $unmapped Logins no user maps.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function __construct(
		public readonly string $result,
		public readonly string $reason='',
		public readonly ?string $caseId=null,
		public readonly array $fields=[],
		public readonly array $unmapped=[],
	) {
	}//end __construct()
}//end class

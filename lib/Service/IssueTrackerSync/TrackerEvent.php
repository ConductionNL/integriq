<?php

/**
 * One verified webhook delivery from an issue tracker, in tracker-neutral fields.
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
 * A webhook delivery after an adapter parsed it. The delivery id and the sender feed the loop
 * guards of REQ-ITS-007; the issue feeds REQ-ITS-003.
 *
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
 */
final class TrackerEvent {
	/**
	 * Constructor.
	 *
	 * @param string            $deliveryId The tracker's delivery id.
	 * @param string            $kind       issue, comment or label.
	 * @param string            $action     The tracker's action, such as opened, edited or created.
	 * @param string            $sender     The login that caused the event.
	 * @param TrackerIssue|null $issue      The issue, null for an event about a label definition.
	 * @param string|null       $comment    The comment text for a comment event, else null.
	 * @param string|null       $commentUrl The comment's web link for a comment event, else null.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
	 */
	public function __construct(
		public readonly string $deliveryId,
		public readonly string $kind,
		public readonly string $action,
		public readonly string $sender,
		public readonly ?TrackerIssue $issue,
		public readonly ?string $comment = null,
		public readonly ?string $commentUrl = null,
	) {
	}//end __construct()
}//end class

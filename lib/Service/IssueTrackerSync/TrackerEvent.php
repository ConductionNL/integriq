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
	 * The tracker's delivery id.
	 *
	 * @var string
	 */
	public readonly string $deliveryId;

	/**
	 * issue, comment or label.
	 *
	 * @var string
	 */
	public readonly string $kind;

	/**
	 * The tracker's action, such as opened, edited or created.
	 *
	 * @var string
	 */
	public readonly string $action;

	/**
	 * The login that caused the event.
	 *
	 * @var string
	 */
	public readonly string $sender;

	/**
	 * The issue, null for an event about a label definition.
	 *
	 * @var TrackerIssue|null
	 */
	public readonly ?TrackerIssue $issue;

	/**
	 * The comment text for a comment event, else null.
	 *
	 * @var string|null
	 */
	public readonly ?string $comment;

	/**
	 * The comment's web link for a comment event, else null.
	 *
	 * @var string|null
	 */
	public readonly ?string $commentUrl;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $values The fields, keyed by property name; a missing one takes its default.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
	 */
	public function __construct(array $values) {
		$this->deliveryId = (string) ($values['deliveryId'] ?? '');
		$this->kind = (string) ($values['kind'] ?? '');
		$this->action = (string) ($values['action'] ?? '');
		$this->sender = (string) ($values['sender'] ?? '');
		$issue = null;
		if (($values['issue'] ?? null) instanceof TrackerIssue === true) {
			$issue = $values['issue'];
		}

		$this->issue = $issue;
		$comment = null;
		if (is_string($values['comment'] ?? null) === true) {
			$comment = $values['comment'];
		}

		$this->comment = $comment;
		$commentUrl = null;
		if (is_string($values['commentUrl'] ?? null) === true) {
			$commentUrl = $values['commentUrl'];
		}

		$this->commentUrl = $commentUrl;
	}//end __construct()
}//end class

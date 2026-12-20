<?php

/**
 * Reads what a Jira webhook delivery is about.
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
 * A delivery names its event (`webhookEvent`) and carries the issue it is
 * about. The sync reads the issue again through the API, so only the issue
 * id and the kind of change are taken from the delivery, never its fields.
 * A deletion leads to the `removed-in-jira` status, never a hard delete.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
 */
final class JiraWebhookEvent {
	/**
	 * The event prefixes the sync handles, and what each means.
	 */
	private const KINDS = [
		'jira:issue_deleted' => 'issue-deleted',
		'jira:issue_'        => 'issue',
		'comment_'           => 'comment',
		'worklog_'           => 'worklog',
		'issuelink_'         => 'issue',
	];

	/**
	 * Constructor.
	 *
	 * Built empty to read a delivery with {@see read()}, or by that method with the event's values.
	 *
	 * @param string $kind    One of issue, issue-deleted, comment, worklog.
	 * @param string $issueId The Jira issue id, '' when the delivery names none.
	 */
	public function __construct(
		public readonly string $kind='',
		public readonly string $issueId='',
	) {
	}//end __construct()

	/**
	 * The event of a decoded delivery, or null for an event the sync ignores.
	 *
	 * @param array<string, mixed> $payload The decoded delivery body.
	 *
	 * @return self|null The event.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public static function fromPayload(array $payload): self|null {
		return (new self())->read(payload: $payload);
	}//end fromPayload()

	/**
	 * The event of a decoded delivery, or null for an event the sync ignores (the instance form of {@see fromPayload()}).
	 *
	 * @param array<string, mixed> $payload The decoded delivery body.
	 *
	 * @return self|null The event.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function read(array $payload): self|null {
		$kind = self::kindOf(event: (string) ($payload['webhookEvent'] ?? ''));
		if ($kind === null) {
			return null;
		}

		return new self(kind: $kind, issueId: self::issueIdOf(payload: $payload));
	}//end read()

	/**
	 * The kind an event name maps to, the first matching prefix winning.
	 *
	 * @param string $event The `webhookEvent` value.
	 *
	 * @return string|null The kind.
	 */
	private static function kindOf(string $event): string|null {
		foreach (self::KINDS as $prefix => $kind) {
			if (str_starts_with($event, $prefix) === true) {
				return $kind;
			}
		}

		return null;
	}//end kindOf()

	/**
	 * The issue id of a delivery: the issue's own, else a worklog's or a link's source.
	 *
	 * @param array<string, mixed> $payload The decoded delivery body.
	 *
	 * @return string The id, '' when none.
	 */
	private static function issueIdOf(array $payload): string {
		$candidates = [
			$payload['issue']['id'] ?? null,
			$payload['worklog']['issueId'] ?? null,
			$payload['issueLink']['sourceIssueId'] ?? null,
		];
		foreach ($candidates as $candidate) {
			if (is_scalar($candidate) === true && (string) $candidate !== '') {
				return (string) $candidate;
			}
		}

		return '';
	}//end issueIdOf()
}//end class

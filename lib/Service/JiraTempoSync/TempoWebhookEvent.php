<?php

/**
 * What a Tempo Cloud webhook delivery names.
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
 * Reads only the event id, the event type and the Tempo worklog id from a
 * Tempo delivery. The rest of the body is never used as data: the receiver
 * reads the worklog again through the API (or, for a deletion, marks its time
 * entry), as the Jira receiver does with an issue.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
 */
final class TempoWebhookEvent {
	/**
	 * The worklog events the sync reads, by Tempo's event type.
	 */
	public const WORKLOG_EVENTS = [
		'worklog.created' => 'worklog',
		'worklog.updated' => 'worklog',
		'worklog.deleted' => 'worklog-deleted',
	];

	/**
	 * Read a delivery.
	 *
	 * @param string $body The raw request body.
	 *
	 * @return array{eventId: string, kind: string, worklogId: string}|null The event, or null when the sync does not read it.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
	 */
	public function read(string $body): array|null {
		$decoded = json_decode($body, true);
		if (is_array($decoded) === false) {
			return null;
		}

		$event = [
			'eventId'   => (string) ($decoded['eventId'] ?? ''),
			'kind'      => (self::WORKLOG_EVENTS[(string) ($decoded['eventType'] ?? '')] ?? null),
			'worklogId' => (string) ($decoded['payload']['tempoWorklogId'] ?? ''),
		];

		if ($this->complete(event: $event) === false) {
			return null;
		}

		return $event;
	}//end read()

	/**
	 * Whether a decoded event names a known kind, a numeric worklog and a delivery id.
	 *
	 * @param array{eventId: string, kind: string|null, worklogId: string} $event The event fields.
	 *
	 * @return bool True when the sync reads it.
	 */
	private function complete(array $event): bool {
		return $event['kind'] !== null && ctype_digit($event['worklogId']) === true && $event['eventId'] !== '';
	}//end complete()
}//end class

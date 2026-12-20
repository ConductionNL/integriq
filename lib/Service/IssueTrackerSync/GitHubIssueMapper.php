<?php

/**
 * Maps GitHub issue and event payloads onto tracker-neutral issues and events.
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

use InvalidArgumentException;
use JsonException;

/**
 * Design D1 of issue-tracker-sync: only this class and the adapter know GitHub's payload shape.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
 */
final class GitHubIssueMapper {

	/**
	 * The issue fields taken as given from a REST row (TrackerIssue casts them), by tracker field.
	 */
	private const ROW_FIELDS = ['number' => 'number', 'url' => 'html_url', 'title' => 'title', 'body' => 'body', 'updatedAt' => 'updated_at'];

	/**
	 * GitHub event names to tracker-neutral kinds.
	 */
	private const KINDS = [
		'issues'        => 'issue',
		'issue_comment' => 'comment',
		'label'         => 'label',
	];

	/**
	 * Parse a webhook delivery, or null for an event the sync does not read.
	 *
	 * @param array<string, string> $headers The delivery's headers.
	 * @param string                $body    The raw body.
	 *
	 * @return TrackerEvent|null
	 *
	 * @throws InvalidArgumentException When the body is not a GitHub event object.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function parseEvent(array $headers, string $body): ?TrackerEvent {
		$headers = array_change_key_case(array: $headers, case: CASE_LOWER);
		$kind    = (self::KINDS[($headers['x-github-event'] ?? '')] ?? null);
		if ($kind === null) {
			return null;
		}

		$envelope = ['deliveryId' => (string) ($headers['x-github-delivery'] ?? ''), 'kind' => $kind];

		return $this->event(payload: $this->decode(body: $body), envelope: $envelope);
	}//end parseEvent()

	/**
	 * Decode a delivery body into an object.
	 *
	 * @param string $body The raw body.
	 *
	 * @return array<mixed> The payload.
	 *
	 * @throws InvalidArgumentException When the body is not a JSON object.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function decode(string $body): array {
		try {
			$payload = json_decode(json: $body, associative: true, flags: JSON_THROW_ON_ERROR);
		} catch (JsonException $e) {
			throw new InvalidArgumentException(message: 'The delivery body is not JSON.', previous: $e);
		}

		if (is_array(value: $payload) === false) {
			throw new InvalidArgumentException(message: 'The delivery body is not an object.');
		}

		return $payload;
	}//end decode()

	/**
	 * A parsed delivery as a tracker event.
	 *
	 * @param array<mixed>                               $payload  The decoded payload.
	 * @param array{deliveryId: string, kind: string}    $envelope The delivery id and the event kind.
	 *
	 * @return TrackerEvent The event.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
	 */
	public function event(array $payload, array $envelope): TrackerEvent {
		[$comment, $link] = $this->commentOf(kind: $envelope['kind'], payload: $payload);

		return new TrackerEvent(
			values: [
				'deliveryId' => $envelope['deliveryId'],
				'kind' => $envelope['kind'],
				'action' => (string) ($payload['action'] ?? ''),
				'sender' => (string) ($payload['sender']['login'] ?? ''),
				'issue' => $this->eventIssue(payload: $payload),
				'comment' => $comment,
				'commentUrl' => $link,
			]
		);
	}//end event()

	/**
	 * The issue an event is about, or null for an event about a label definition.
	 *
	 * @param array<mixed> $payload The event payload.
	 *
	 * @return TrackerIssue|null The issue.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	private function eventIssue(array $payload): ?TrackerIssue {
		$repository = (string) ($payload['repository']['full_name'] ?? '');
		if ($repository === '' || is_array(value: $payload['issue'] ?? null) === false) {
			return null;
		}

		return $this->toIssue(repository: $repository, row: $payload['issue']);
	}//end eventIssue()

	/**
	 * The comment text and link of a comment event.
	 *
	 * @param string       $kind    The event kind.
	 * @param array<mixed> $payload The event payload.
	 *
	 * @return array{0: string|null, 1: string|null} The text and the link, both null for another kind.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	private function commentOf(string $kind, array $payload): array {
		if ($kind !== 'comment' || is_array(value: $payload['comment'] ?? null) === false) {
			return [null, null];
		}

		return [(string) ($payload['comment']['body'] ?? ''), (string) ($payload['comment']['html_url'] ?? '')];
	}//end commentOf()

	/**
	 * One GitHub issue object as a tracker issue.
	 *
	 * @param string       $repository The repository, owner/name.
	 * @param array<mixed> $row        GitHub's issue object.
	 *
	 * @return TrackerIssue The issue.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function toIssue(string $repository, array $row): TrackerIssue {
		$values = [
			'repository' => $repository,
			'state' => (string) ($row['state'] ?? 'open'),
			'stateReason' => $this->optional(value: $row['state_reason'] ?? null),
			'labels' => $this->names(items: $row['labels'] ?? [], key: 'name'),
			'assignees' => $this->names(items: $row['assignees'] ?? [], key: 'login'),
			'milestone' => $this->optional(value: $row['milestone']['title'] ?? null),
		];
		foreach (self::ROW_FIELDS as $field => $key) {
			$values[$field] = ($row[$key] ?? null);
		}

		return new TrackerIssue(values: $values);
	}//end toIssue()

	/**
	 * A scalar as a string, or null when absent.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string|null The string, or null.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	private function optional(mixed $value): ?string {
		if ($value === null || is_scalar(value: $value) === false) {
			return null;
		}

		return (string) $value;
	}//end optional()

	/**
	 * The non-empty names in a list of strings or objects.
	 *
	 * @param mixed  $items The list.
	 * @param string $key   The name key in an object item.
	 *
	 * @return list<string> The names.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	private function names(mixed $items, string $key): array {
		$names = [];
		foreach ((array) $items as $item) {
			if (is_array(value: $item) === true) {
				$item = $item[$key] ?? '';
			}

			$name = (string) $item;
			if ($name !== '') {
				$names[] = $name;
			}
		}

		return $names;
	}//end names()
}//end class

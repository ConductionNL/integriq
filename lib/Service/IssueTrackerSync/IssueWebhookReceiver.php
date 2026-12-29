<?php

/**
 * The receiving side of the GitHub issue webhook: parse, apply and log one delivery.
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
use OCA\Integriq\Service\CodeActivity\CodeActivityRecorder;
use Psr\Log\LoggerInterface;

/**
 * Parses a verified GitHub delivery, applies it with the stored configuration and logs what it
 * did, so the controller only gates, runs as the consumer's account and answers.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
 */
final class IssueWebhookReceiver {
	/**
	 * Constructor.
	 *
	 * @param GitHubIssueMapper $mapper   Parses GitHub deliveries.
	 * @param InboundIssueSync  $sync     Applies an event to its case.
	 * @param IssueSyncSettings $settings The stored configuration.
	 * @param LoggerInterface   $logger   The logger.
	 * @param CodeActivityRecorder|null $activity Records push and pull request deliveries as code activity.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function __construct(
		private readonly GitHubIssueMapper $mapper,
		private readonly InboundIssueSync $sync,
		private readonly IssueSyncSettings $settings,
		private readonly LoggerInterface $logger,
		private readonly ?CodeActivityRecorder $activity=null,
	) {
	}//end __construct()

	/**
	 * Parse a verified delivery.
	 *
	 * @param array<string, string> $headers The X-GitHub-Event and X-GitHub-Delivery headers.
	 * @param string                $body    The raw body.
	 *
	 * @return TrackerEvent|null The event, or null for an event the sync does not read.
	 *
	 * @throws InvalidArgumentException When the body is not a GitHub event.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function parse(array $headers, string $body): ?TrackerEvent {
		return $this->mapper->parseEvent(headers: $headers, body: $body);
	}//end parse()

	/**
	 * Apply an event with the stored configuration and log the outcome.
	 *
	 * @param TrackerEvent $event The event.
	 *
	 * @return InboundOutcome
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function apply(TrackerEvent $event): InboundOutcome {
		$outcome = $this->sync->apply(event: $event, config: $this->settings->current());
		$this->logger->info(
			'[IssueTrackerSync] delivery '.$event->deliveryId.': '.$outcome->result,
			['reason' => $outcome->reason, 'case' => $outcome->caseId, 'unmappedLogins' => $outcome->unmapped]
		);

		return $outcome;
	}//end apply()

	/**
	 * The answer to one delivery: 400 for a body that is not a GitHub event, 200 `code-activity`
	 * for a push or pull request delivery (recorded as code activity), 200 `skipped` for another
	 * event type the sync does not handle, else the outcome of applying it through `$deliver`.
	 *
	 * @param array{headers: array<string, string>, body: string} $delivery The delivery's headers and raw body.
	 * @param callable(callable(): InboundOutcome): mixed         $deliver  Runs the apply step under the gate's delivery accounting.
	 *
	 * @return array{status: int, data: array<string, mixed>} The HTTP status and the JSON body.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function answer(array $delivery, callable $deliver): array {
		try {
			$event = $this->parse(headers: $delivery['headers'], body: $delivery['body']);
		} catch (InvalidArgumentException) {
			return ['status' => 400, 'data' => ['error' => 'not a GitHub event']];
		}

		if ($event === null && $this->activity !== null && CodeActivityRecorder::handles(headers: $delivery['headers']) === true) {
			$count = $this->activity->record(config: $this->settings->current(), headers: $delivery['headers'], body: $delivery['body']);

			return ['status' => 200, 'data' => ['result' => 'code-activity', 'recorded' => $count]];
		}

		if ($event === null) {
			return ['status' => 200, 'data' => ['result' => InboundOutcome::SKIPPED, 'reason' => 'event not synced']];
		}

		$outcome = $deliver(fn (): InboundOutcome => $this->apply(event: $event));

		return ['status' => 200, 'data' => ['result' => $outcome->result, 'reason' => $outcome->reason]];
	}//end answer()
}//end class

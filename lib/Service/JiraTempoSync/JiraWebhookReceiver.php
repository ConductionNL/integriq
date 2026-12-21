<?php

/**
 * Handles one Jira Cloud webhook delivery.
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

use OCA\Integriq\Service\SessionlessCredentials;
use Psr\Log\LoggerInterface;

/**
 * The receiving half of the event-driven Jira sync (task 3.4b).
 *
 * In this order, and nothing is read before the first two pass:
 * 1. the signature over the raw body, checked by OpenRegister against the
 *    broker-held secret (REQ-JTS-020);
 * 2. the delivery identifier, handled at most once;
 * 3. the event kind and the issue id, the only things taken from the body.
 *
 * Then the issue is read again through the Jira API (`id = <issueId>`), mapped
 * exactly as the polled sync maps it, and upserted. A deleted issue marks its
 * case `removed-in-jira` through the reconcile's payload; nothing is deleted.
 * A comment delivery also posts the issue's comments that have no note on
 * the case yet (CaseNotes::syncMissing, keyed on the note's message), so the
 * polled pass and the webhook never post one comment twice. The issue's Jira
 * watchers then follow the case (CaseFollowUps, REQ-JTS-015).
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
 */
final class JiraWebhookReceiver {
	/**
	 * Constructor.
	 *
	 * @param SyncSettings          $settings   The sync settings.
	 * @param SessionlessCredentials $credentials Checks the signature inside OpenRegister.
	 * @param JiraWebhookDeliveries $deliveries The delivery ids already handled.
	 * @param SourceReader          $reader     Reads Jira through the brokered source.
	 * @param ObjectUpserter        $upserter   Writes the case.
	 * @param JiraCaseRemoval       $removal    Marks the case of a deleted issue.
	 * @param CaseFollowUps         $followUps  Posts the comments without a note and makes the watchers follow.
	 * @param LoggerInterface       $logger     Logs outcomes, never values.
	 * @param JiraIssueCases        $cases      Maps the re-read issue to its case.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function __construct(
		private readonly SyncSettings $settings,
		private readonly SessionlessCredentials $credentials,
		private readonly JiraWebhookDeliveries $deliveries,
		private readonly SourceReader $reader,
		private readonly ObjectUpserter $upserter,
		private readonly JiraCaseRemoval $removal,
		private readonly CaseFollowUps $followUps,
		private readonly LoggerInterface $logger,
		private readonly JiraIssueCases $cases,
	) {
	}//end __construct()

	/**
	 * Handle one delivery.
	 *
	 * @param string                $body    The raw request body.
	 * @param array<string, string> $headers `X-Hub-Signature` and `X-Atlassian-Webhook-Identifier`.
	 *
	 * @return array{status: int, outcome: string} The HTTP status and a secret-free outcome.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function receive(string $body, array $headers): array {
		$answer = $this->answer(body: $body, headers: $headers);
		$this->logger->info('jira-tempo-sync.webhook', $answer);

		return $answer;
	}//end receive()

	/**
	 * The checks and the work, in order.
	 *
	 * @param string                $body    The raw request body.
	 * @param array<string, string> $headers The signature and delivery id headers.
	 *
	 * @return array{status: int, outcome: string} The HTTP status and the outcome.
	 */
	private function answer(string $body, array $headers): array {
		$settings = $this->settings->settings();
		$refusal  = $this->refusal(settings: $settings, delivery: ['body' => $body] + $headers);
		if ($refusal !== null) {
			return $refusal;
		}

		$event = $this->event(body: $body);
		if ($event === null) {
			return ['status' => 202, 'outcome' => 'ignored'];
		}

		if ($event['kind'] === 'issue-deleted') {
			return $this->removed(settings: $settings, issueId: $event['issueId']);
		}

		return $this->reread(settings: $settings, event: $event);
	}//end answer()

	/**
	 * Refuse a delivery while the sync is off, when its signature does not hold,
	 * when it has no delivery id, or when that id was handled before.
	 *
	 * @param array<string, mixed>  $settings The sync settings.
	 * @param array<string, string> $delivery The raw `body` and the headers.
	 *
	 * @return array{status: int, outcome: string}|null The refusal, null when the delivery passes.
	 */
	private function refusal(array $settings, array $delivery): array|null {
		if ($settings['enabled'] !== true) {
			return ['status' => 404, 'outcome' => 'disabled'];
		}

		$check = ['scheme' => 'jira', 'body' => $delivery['body']];
		$check['headers'] = ['X-Hub-Signature' => (string) ($delivery['X-Hub-Signature'] ?? '')];
		if ($this->credentials->verifyWebhook(credentialId: (string) $settings['webhookSecret'], delivery: $check) === false) {
			return ['status' => 401, 'outcome' => 'refused'];
		}

		return $this->firstDelivery(deliveryId: (string) ($delivery['X-Atlassian-Webhook-Identifier'] ?? ''));
	}//end refusal()

	/**
	 * Refuse a delivery without an id, or one whose id was handled before.
	 *
	 * @param string $deliveryId The `X-Atlassian-Webhook-Identifier` header.
	 *
	 * @return array{status: int, outcome: string}|null The refusal, null for a first delivery.
	 */
	private function firstDelivery(string $deliveryId): array|null {
		if (trim($deliveryId) === '') {
			return ['status' => 400, 'outcome' => 'no-delivery-id'];
		}

		if ($this->deliveries->firstTime(deliveryId: $deliveryId) === false) {
			return ['status' => 200, 'outcome' => 'repeat'];
		}

		return null;
	}//end firstDelivery()

	/**
	 * The event of a signed body, when it names a numeric issue id.
	 *
	 * @param string $body The raw request body.
	 *
	 * @return array{kind: string, issueId: string}|null The event's kind and issue id, null to ignore the delivery.
	 */
	private function event(string $body): array|null {
		$payload = json_decode($body, true);
		if (is_array($payload) === false) {
			return null;
		}

		$event = (new JiraWebhookEvent())->read(payload: $payload);
		if ($event === null || preg_match('/^[0-9]+$/', $event->issueId) !== 1) {
			return null;
		}

		return ['kind' => $event->kind, 'issueId' => $event->issueId];
	}//end event()

	/**
	 * Read the issue again through the API, upsert its case and follow up.
	 *
	 * @param array<string, mixed>  $settings The sync settings.
	 * @param array<string, string> $event    The delivered event's kind and issue id.
	 *
	 * @return array{status: int, outcome: string} The HTTP status and the outcome.
	 */
	private function reread(array $settings, array $event): array {
		$found = $this->visible(settings: $settings, issueId: $event['issueId']);
		if (isset($found['answer']) === true) {
			return $found['answer'];
		}

		$written = $this->writeCase(settings: $settings, issue: $found['issue']);
		if ($written['answer']['status'] !== 200) {
			return $written['answer'];
		}

		$delivered = ['issue' => $found['issue'], 'case' => $written['case'], 'comments' => ($event['kind'] === 'comment')];
		if ($this->followUp(settings: $settings, delivered: $delivered) === false) {
			return ['status' => 200, 'outcome' => 'notes-failed'];
		}

		return $written['answer'];
	}//end reread()

	/**
	 * Read the issue, when it is visible, in scope and not restricted.
	 *
	 * @param array<string, mixed> $settings The sync settings.
	 * @param string               $issueId  The numeric issue id.
	 *
	 * @return array{answer?: array{status: int, outcome: string}, issue?: array<string, mixed>} The issue, or the answer.
	 */
	private function visible(array $settings, string $issueId): array {
		$read = (new JiraIssuePager(reader: $this->reader, maxPages: 1))->fetch(jql: 'id = ' . $issueId, options: ['expand' => 'changelog']);
		if ($read->complete === false) {
			return ['answer' => ['status' => 503, 'outcome' => 'jira-unreadable']];
		}

		$issue = ($read->items[0] ?? null);
		if (is_array($issue) === false) {
			return ['answer' => ['status' => 202, 'outcome' => 'not-visible']];
		}

		$outcome = $this->outOfReach(settings: $settings, issue: $issue);
		if ($outcome !== null) {
			return ['answer' => ['status' => 202, 'outcome' => $outcome]];
		}

		return ['issue' => $issue];
	}//end visible()

	/**
	 * Why the sync leaves a visible issue alone: its project is not synced, or it is restricted.
	 *
	 * @param array<string, mixed> $settings The sync settings.
	 * @param array<string, mixed> $issue    The issue.
	 *
	 * @return string|null `out-of-scope` or `restricted`, null to sync it.
	 */
	private function outOfReach(array $settings, array $issue): string|null {
		$key = (string) ($issue['key'] ?? '');
		if (in_array(substr($key, 0, (int) strrpos($key, '-')), (array) $settings['projects'], true) === false) {
			return 'out-of-scope';
		}

		if ($this->cases->writable(issues: [$issue])['restricted'] > 0) {
			$this->logger->info('jira-tempo-sync.webhook.restricted', ['restricted' => 1]);
			return 'restricted';
		}

		return null;
	}//end outOfReach()

	/**
	 * Upsert the issue's case, its result first; a failed result write drops `case.result`.
	 *
	 * @param array<string, mixed> $settings The sync settings.
	 * @param array<string, mixed> $issue    The issue.
	 *
	 * @return array{answer: array{status: int, outcome: string}, case: array<string, mixed>} The case write's answer and the case.
	 */
	private function writeCase(array $settings, array $issue): array {
		$writer = new TargetWrite(upserter: $this->upserter, logger: $this->logger, event: 'jira-tempo-sync.webhook.write.failed');
		$dryRun = ['dryRun' => ($settings['dryRun'] !== false)];
		$pair   = $this->cases->cases(read: ['reader' => $this->reader, 'issues' => [$issue]], settings: $settings)[0];
		$case   = $pair['case'];
		if ($pair['result'] !== null && $writer->write(target: $dryRun + (array) $settings['results'], payload: $pair['result']) === 'failed') {
			unset($case['result']);
		}

		$change = $writer->write(target: $dryRun + (array) $settings['cases'], payload: $case);
		$status = (['failed' => 500][$change] ?? 200);

		return ['answer' => ['status' => $status, 'outcome' => $change], 'case' => $case];
	}//end writeCase()

	/**
	 * Post the comments without a note (for a comment delivery) and make the watchers follow.
	 *
	 * @param array<string, mixed>                                                            $settings  The sync settings.
	 * @param array{issue: array<string, mixed>, case: array<string, mixed>, comments: bool} $delivered The issue, its case, whether comments changed.
	 *
	 * @return bool False when a note failed.
	 */
	private function followUp(array $settings, array $delivered): bool {
		$followUp = $this->followUps->pass(reader: $this->reader, settings: $settings);
		$followUp->delivered(delivery: $delivered);
		$failed = $followUp->counts()['notes']['failed'];
		if ($failed > 0) {
			$this->logger->warning('jira-tempo-sync.webhook.notes.failed', ['failed' => $failed]);
			return false;
		}

		return true;
	}//end followUp()

	/**
	 * Mark the case of a deleted issue `removed-in-jira`.
	 *
	 * @param array<string, mixed> $settings The sync settings.
	 * @param string               $issueId  The numeric issue id.
	 *
	 * @return array{status: int, outcome: string} The HTTP status and the outcome.
	 */
	private function removed(array $settings, string $issueId): array {
		$target  = ['dryRun' => ($settings['dryRun'] !== false)] + (array) $settings['cases'];
		$outcome = $this->removal->mark(target: $target, issueId: $issueId);
		$status  = ['unknown-case' => 202, 'failed' => 500][$outcome] ?? 200;

		return ['status' => $status, 'outcome' => $outcome];
	}//end removed()
}//end class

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

use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The receiving half of the event-driven Jira sync (task 3.4b).
 *
 * In this order, and nothing is read before the first two pass:
 * 1. the signature over the raw body, under the broker-held secret;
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
	 * @param JiraWebhookSecret     $secrets    The broker-held webhook secret.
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
		private readonly JiraWebhookSecret $secrets,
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
	 * @param string $body       The raw request body.
	 * @param string $signature  The `X-Hub-Signature` header.
	 * @param string $deliveryId The `X-Atlassian-Webhook-Identifier` header.
	 *
	 * @return array{status: int, outcome: string} The HTTP status and a secret-free outcome.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function receive(string $body, string $signature, string $deliveryId): array {
		$answer = $this->answer(body: $body, signature: $signature, deliveryId: $deliveryId);
		$this->logger->info('jira-tempo-sync.webhook', $answer);

		return $answer;
	}//end receive()

	/**
	 * The checks and the work, in order.
	 *
	 * @param string $body       The raw request body.
	 * @param string $signature  The signature header.
	 * @param string $deliveryId The delivery id header.
	 *
	 * @return array{status: int, outcome: string} The HTTP status and the outcome.
	 */
	private function answer(string $body, string $signature, string $deliveryId): array {
		$settings = $this->settings->settings();
		if ($settings['enabled'] !== true) {
			return ['status' => 404, 'outcome' => 'disabled'];
		}

		$secret = $this->secrets->secret(credentialId: (string) $settings['webhookSecret']);
		if ((new JiraWebhookSignature(secret: $secret))->verify(body: $body, header: $signature) === false) {
			return ['status' => 401, 'outcome' => 'refused'];
		}

		if (trim($deliveryId) === '') {
			return ['status' => 400, 'outcome' => 'no-delivery-id'];
		}

		if ($this->deliveries->firstTime(deliveryId: $deliveryId) === false) {
			return ['status' => 200, 'outcome' => 'repeat'];
		}

		$payload = json_decode($body, true);
		$event   = null;
		if (is_array($payload) === true) {
			$event = (new JiraWebhookEvent())->read(payload: $payload);
		}

		if ($event === null || preg_match('/^[0-9]+$/', $event->issueId) !== 1) {
			return ['status' => 202, 'outcome' => 'ignored'];
		}

		$dryRun = ($settings['dryRun'] !== false);
		if ($event->kind === 'issue-deleted') {
			return $this->removed(settings: $settings, issueId: $event->issueId, dryRun: $dryRun);
		}

		return $this->reread(settings: $settings, issueId: $event->issueId, dryRun: $dryRun, comments: ($event->kind === 'comment'));
	}//end answer()

	/**
	 * Read the issue again through the API and upsert its case.
	 *
	 * @param array<string, mixed> $settings The sync settings.
	 * @param string               $issueId  The numeric issue id.
	 * @param bool                 $dryRun   Count only.
	 * @param bool                 $comments Also post the comments without a note.
	 *
	 * @return array{status: int, outcome: string} The HTTP status and the outcome.
	 */
	private function reread(array $settings, string $issueId, bool $dryRun, bool $comments): array {
		$read = (new JiraIssuePager(reader: $this->reader, maxPages: 1))->fetch(jql: 'id = ' . $issueId, fields: [], cursor: null, expand: 'changelog');
		if ($read->complete === false) {
			return ['status' => 503, 'outcome' => 'jira-unreadable'];
		}

		$issue = ($read->items[0] ?? null);
		if (is_array($issue) === false) {
			return ['status' => 202, 'outcome' => 'not-visible'];
		}

		$key = (string) ($issue['key'] ?? '');
		if (in_array(substr($key, 0, (int) strrpos($key, '-')), (array) $settings['projects'], true) === false) {
			return ['status' => 202, 'outcome' => 'out-of-scope'];
		}

		if ($this->cases->writable(issues: [$issue])['restricted'] > 0) {
			$this->logger->info('jira-tempo-sync.webhook.restricted', ['restricted' => 1]);
			return ['status' => 202, 'outcome' => 'restricted'];
		}

		$pair = $this->cases->cases(reader: $this->reader, issues: [$issue], settings: $settings)[0];
		$case = $pair['case'];
		if ($pair['result'] !== null && $this->write(target: (array) $settings['results'], payload: $pair['result'], dryRun: $dryRun)['status'] !== 200) {
			unset($case['result']);
		}

		$answer = $this->write(target: (array) $settings['cases'], payload: $case, dryRun: $dryRun);
		if ($answer['status'] !== 200) {
			return $answer;
		}

		$followUp = $this->followUps->pass(reader: $this->reader, settings: $settings);
		$followUp->delivered(issue: $issue, case: $case, comments: $comments);
		$failed = $followUp->counts()['notes']['failed'];
		if ($failed > 0) {
			$this->logger->warning('jira-tempo-sync.webhook.notes.failed', ['failed' => $failed]);
			return ['status' => 200, 'outcome' => 'notes-failed'];
		}

		return $answer;
	}//end reread()

	/**
	 * Mark the case of a deleted issue `removed-in-jira`.
	 *
	 * @param array<string, mixed> $settings The sync settings.
	 * @param string               $issueId  The numeric issue id.
	 * @param bool                 $dryRun   Count only.
	 *
	 * @return array{status: int, outcome: string} The HTTP status and the outcome.
	 */
	private function removed(array $settings, string $issueId, bool $dryRun): array {
		$outcome = $this->removal->mark(target: (array) $settings['cases'], issueId: $issueId, dryRun: $dryRun);
		$status  = ['unknown-case' => 202, 'failed' => 500][$outcome] ?? 200;

		return ['status' => $status, 'outcome' => $outcome];
	}//end removed()

	/**
	 * Upsert one case.
	 *
	 * @param array<string, mixed> $target  The register and schema.
	 * @param array<string, mixed> $payload The case.
	 * @param bool                 $dryRun  Count only.
	 *
	 * @return array{status: int, outcome: string} 200 with created / updated / unchanged, or 500 failed.
	 */
	private function write(array $target, array $payload, bool $dryRun): array {
		try {
			$change = $this->upserter->upsert(
				register: (string) ($target['register'] ?? ''),
				schema: (string) ($target['schema'] ?? ''),
				payload: $payload,
				dryRun: $dryRun
			);
		} catch (Throwable $e) {
			$this->logger->warning('jira-tempo-sync.webhook.write.failed', ['exception' => get_class($e)]);
			return ['status' => 500, 'outcome' => 'failed'];
		}

		return ['status' => 200, 'outcome' => $change];
	}//end write()
}//end class

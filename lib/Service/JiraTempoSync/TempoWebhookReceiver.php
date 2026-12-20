<?php

/**
 * Receives one Tempo Cloud webhook delivery.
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
 * The receiving half of the event-driven Tempo sync (task 3.4d-2).
 *
 * In this order, and nothing is read from Tempo before the first two pass:
 * 1. the signature over the raw body and `Tempo-Timestamp`, under the
 *    broker-held shared secret (setting `tempoWebhookSecret`);
 * 2. the event: worklog events only, the worklog id and the event id the only
 *    things taken from the body, each event id handled at most once.
 * Then the worklog is read again (`GET /4/worklogs/{id}`) and mapped and
 * upserted exactly as the polled pass does: its time entries, and the leave of
 * that person's year. A deleted worklog is left to the weekly reconcile, which
 * marks its time entries `removed-in-tempo`; nothing is deleted.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
 */
final class TempoWebhookReceiver {
	/**
	 * Constructor.
	 *
	 * @param SyncSettings          $settings   The sync settings.
	 * @param JiraWebhookSecret     $secrets    Resolves the shared secret from the broker.
	 * @param JiraWebhookDeliveries $deliveries Remembers handled event ids.
	 * @param SourceReader          $reader     Reads Tempo and Jira.
	 * @param ObjectUpserter        $upserter   Writes the time entries and leave.
	 * @param LoggerInterface       $logger     Logs outcomes, never values.
	 */
	public function __construct(
		private readonly SyncSettings $settings,
		private readonly JiraWebhookSecret $secrets,
		private readonly JiraWebhookDeliveries $deliveries,
		private readonly SourceReader $reader,
		private readonly ObjectUpserter $upserter,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Handle one delivery.
	 *
	 * @param string                $body    The raw request body.
	 * @param array<string, string> $headers `Tempo-Timestamp` and `Tempo-Signature`.
	 *
	 * @return array{status: int, outcome: string} The answer, secret-free.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
	 */
	public function receive(string $body, array $headers): array {
		$answer = $this->answer(body: $body, headers: $headers);
		$this->logger->info('jira-tempo-sync.tempo-webhook', $answer);

		return $answer;
	}//end receive()

	/**
	 * The checks and the work, in order.
	 *
	 * @param string                $body    The raw request body.
	 * @param array<string, string> $headers The signature headers.
	 *
	 * @return array{status: int, outcome: string} The answer.
	 */
	private function answer(string $body, array $headers): array {
		$settings = $this->settings->settings();
		if ($settings['enabled'] !== true) {
			return ['status' => 404, 'outcome' => 'disabled'];
		}

		$secret = $this->secrets->secret(credentialId: (string) ($settings['tempoWebhookSecret'] ?? ''));
		if ((new TempoWebhookSignature(secret: $secret))->verify(body: $body, headers: $headers) === false) {
			return ['status' => 401, 'outcome' => 'refused'];
		}

		$event = (new TempoWebhookEvent())->read(body: $body);
		if ($event === null) {
			return ['status' => 202, 'outcome' => 'ignored'];
		}

		if ($this->deliveries->firstTime(deliveryId: 'tempo:'.$event['eventId']) === false) {
			return ['status' => 200, 'outcome' => 'repeat'];
		}

		if ($event['kind'] === 'worklog-deleted') {
			return ['status' => 202, 'outcome' => 'reconcile'];
		}

		return $this->reread(settings: $settings, worklogId: $event['worklogId']);
	}//end answer()

	/**
	 * Read the worklog again and upsert its time entries and the leave of its year.
	 *
	 * @param array<string, mixed> $settings  The settings.
	 * @param string               $worklogId The Tempo worklog id.
	 *
	 * @return array{status: int, outcome: string} The answer.
	 */
	private function reread(array $settings, string $worklogId): array {
		$answer = $this->reader->get(slug: TempoWorklogPager::SOURCE, endpoint: '/4/worklogs/'.$worklogId, query: []);
		if ($answer['status'] === 404) {
			return ['status' => 202, 'outcome' => 'not-visible'];
		}

		if ($answer['error'] !== '' || is_array($answer['body']) === false) {
			return ['status' => 503, 'outcome' => 'tempo-unreadable'];
		}

		$dryRun  = ($settings['dryRun'] !== false);
		$entries = ((new WorklogEntries(reader: $this->reader))->map(worklogs: [$answer['body']], issueKeys: [])[0] ?? null);
		if ($entries === null) {
			return ['status' => 202, 'outcome' => 'unmappable'];
		}

		$outcome = $this->writeAll(target: (array) $settings['timeEntries'], payloads: $entries, dryRun: $dryRun);
		$leave   = (new LeaveSync(pager: new TempoWorklogPager(reader: $this->reader), upserter: $this->upserter))->sync(
			changed: [$answer['body']],
			options: ['target' => (array) $settings['leaveRequests'], 'userMap' => (array) $settings['userMap'], 'dryRun' => $dryRun]
		);
		if ($outcome === 'failed' || $leave['complete'] !== true || $leave['failed'] > 0) {
			return ['status' => 500, 'outcome' => 'failed'];
		}

		return ['status' => 200, 'outcome' => $outcome];
	}//end reread()

	/**
	 * Upsert the time entries of one worklog.
	 *
	 * @param array<string, mixed>       $target   `{register, schema}`.
	 * @param list<array<string, mixed>> $payloads The entries.
	 * @param bool                       $dryRun   Compare only.
	 *
	 * @return string `failed` when one failed, else the last change (`unchanged` for none).
	 */
	private function writeAll(array $target, array $payloads, bool $dryRun): string {
		$outcome = 'unchanged';
		foreach ($payloads as $payload) {
			try {
				$change = $this->upserter->upsert(
					register: (string) ($target['register'] ?? ''),
					schema: (string) ($target['schema'] ?? ''),
					payload: $payload,
					dryRun: $dryRun
				);
			} catch (Throwable $e) {
				$this->logger->warning('jira-tempo-sync.tempo-webhook.write.failed', ['exception' => get_class($e)]);
				return 'failed';
			}

			if ($change !== 'unchanged') {
				$outcome = $change;
			}
		}

		return $outcome;
	}//end writeAll()
}//end class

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

use OCA\Integriq\Service\SessionlessCredentials;
use Psr\Log\LoggerInterface;

/**
 * The receiving half of the event-driven Tempo sync (task 3.4d-2).
 *
 * In this order, and nothing is read from Tempo before the first two pass:
 * 1. the signature over the raw body and `Tempo-Timestamp`, checked by
 *    OpenRegister against the broker-held shared secret (setting
 *    `tempoWebhookSecret`, REQ-JTS-020);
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
	 * @param JiraWebhookDeliveries $deliveries Remembers handled event ids.
	 * @param SessionlessCredentials $credentials Checks the signature inside OpenRegister.
	 * @param SourceReader          $reader     Reads Tempo and Jira.
	 * @param ObjectUpserter        $upserter   Writes the time entries and leave.
	 * @param LoggerInterface       $logger     Logs outcomes, never values.
	 */
	public function __construct(
		private readonly SyncSettings $settings,
		private readonly JiraWebhookDeliveries $deliveries,
		private readonly SessionlessCredentials $credentials,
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
		$refusal  = $this->refusal(settings: $settings, delivery: ['body' => $body, 'headers' => $headers]);
		if ($refusal !== null) {
			return $refusal;
		}

		$event = $this->event(body: $body);
		if (isset($event['answer']) === true) {
			return $event['answer'];
		}

		return $this->reread(settings: $settings, worklogId: $event['worklogId']);
	}//end answer()

	/**
	 * Refuse a delivery while the sync is off or when its signature does not hold.
	 *
	 * @param array<string, mixed>                                 $settings The settings.
	 * @param array{body: string, headers: array<string, string>} $delivery The raw body and the signature headers.
	 *
	 * @return array{status: int, outcome: string}|null The refusal, null when the delivery passes.
	 */
	private function refusal(array $settings, array $delivery): array|null {
		if ($settings['enabled'] !== true) {
			return ['status' => 404, 'outcome' => 'disabled'];
		}

		$check = ['scheme' => 'tempo', 'body' => $delivery['body'], 'headers' => $delivery['headers']];
		if ($this->credentials->verifyWebhook(credentialId: (string) ($settings['tempoWebhookSecret'] ?? ''), delivery: $check) === false) {
			return ['status' => 401, 'outcome' => 'refused'];
		}

		return null;
	}//end refusal()

	/**
	 * The worklog event of a signed body, each event id at most once.
	 *
	 * @param string $body The raw request body.
	 *
	 * @return array{answer?: array{status: int, outcome: string}, worklogId?: string} The worklog id to read, or the answer.
	 */
	private function event(string $body): array {
		$event = (new TempoWebhookEvent())->read(body: $body);
		if ($event === null) {
			return ['answer' => ['status' => 202, 'outcome' => 'ignored']];
		}

		if ($this->deliveries->firstTime(deliveryId: 'tempo:'.$event['eventId']) === false) {
			return ['answer' => ['status' => 200, 'outcome' => 'repeat']];
		}

		if ($event['kind'] === 'worklog-deleted') {
			return ['answer' => ['status' => 202, 'outcome' => 'reconcile']];
		}

		return ['worklogId' => $event['worklogId']];
	}//end event()

	/**
	 * Read the worklog again and upsert its time entries and the leave of its year.
	 *
	 * @param array<string, mixed> $settings  The settings.
	 * @param string               $worklogId The Tempo worklog id.
	 *
	 * @return array{status: int, outcome: string} The answer.
	 */
	private function reread(array $settings, string $worklogId): array {
		$read = $this->worklog(worklogId: $worklogId);
		if (isset($read['answer']) === true) {
			return $read['answer'];
		}

		$outcome = $this->writeAll(target: ['dryRun' => ($settings['dryRun'] !== false)] + (array) $settings['timeEntries'], payloads: $read['entries']);
		$leaveOk = $this->leave(settings: $settings, worklog: $read['worklog']);
		if ($outcome === 'failed' || $leaveOk === false) {
			return ['status' => 500, 'outcome' => 'failed'];
		}

		return ['status' => 200, 'outcome' => $outcome];
	}//end reread()

	/**
	 * Upsert the leave of the worklog's person and year, as the polled pass does.
	 *
	 * @param array<string, mixed> $settings The settings.
	 * @param array<string, mixed> $worklog  The re-read worklog.
	 *
	 * @return bool Whether the leave read every page and no write failed.
	 */
	private function leave(array $settings, array $worklog): bool {
		$leave = (new LeaveSync(pager: new TempoWorklogPager(reader: $this->reader), upserter: $this->upserter))->sync(
			changed: [$worklog],
			options: ['target' => (array) $settings['leaveRequests'], 'userMap' => (array) $settings['userMap'], 'dryRun' => ($settings['dryRun'] !== false)]
		);

		return $leave['complete'] === true && $leave['failed'] === 0;
	}//end leave()

	/**
	 * Read one worklog and map it to its time entries.
	 *
	 * @param string $worklogId The Tempo worklog id.
	 *
	 * @return array<string, mixed> `{worklog, entries}` (the re-read worklog and its time entries), or `{answer}`.
	 */
	private function worklog(string $worklogId): array {
		$answer = $this->reader->get(slug: TempoWorklogPager::SOURCE, request: ['endpoint' => '/4/worklogs/'.$worklogId, 'query' => []]);
		if ($answer['status'] === 404) {
			return ['answer' => ['status' => 202, 'outcome' => 'not-visible']];
		}

		if ($answer['error'] !== '' || is_array($answer['body']) === false) {
			return ['answer' => ['status' => 503, 'outcome' => 'tempo-unreadable']];
		}

		$entries = ((new WorklogEntries(reader: $this->reader))->map(worklogs: [$answer['body']], issueKeys: [])[0] ?? null);
		if ($entries === null) {
			return ['answer' => ['status' => 202, 'outcome' => 'unmappable']];
		}

		return ['worklog' => $answer['body'], 'entries' => $entries];
	}//end worklog()

	/**
	 * Upsert the time entries of one worklog.
	 *
	 * @param array<string, mixed>       $target   `{register, schema, dryRun}`.
	 * @param list<array<string, mixed>> $payloads The entries.
	 *
	 * @return string `failed` when one failed, else the last change (`unchanged` for none).
	 */
	private function writeAll(array $target, array $payloads): string {
		$writer  = new TargetWrite(upserter: $this->upserter, logger: $this->logger, event: 'jira-tempo-sync.tempo-webhook.write.failed');
		$outcome = 'unchanged';
		foreach ($payloads as $payload) {
			$change = $writer->write(target: $target, payload: $payload);
			if ($change === 'failed') {
				return 'failed';
			}

			if ($change !== 'unchanged') {
				$outcome = $change;
			}
		}

		return $outcome;
	}//end writeAll()
}//end class

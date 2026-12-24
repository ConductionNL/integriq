<?php

/**
 * Integriq CallReplayService.
 *
 * Replaying re-sends something that already happened; firing by hand sends
 * something that has not. They share a permission and a record shape and
 * differ in one field, and to the receiver they are the same request, which
 * is deliberate: a receiver that behaves differently for a hand-fired
 * delivery is a receiver we cannot test.
 *
 * A dry run shows the request that would be sent and sends nothing, which is
 * what an administrator uses when the failure was a bad payload rather than a
 * downtime. A call that exhausts its configured retries lands in the
 * dead-letter list rather than disappearing.
 *
 * @category Outbound
 * @package  OCA\Integriq\Outbound\Call
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/specs/outbound-call-log/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Outbound\Call;

use DateTimeImmutable;
use OCA\Integriq\Exception\CallDispatchException;
use OCA\Integriq\Outbound\MessageRecorder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use Throwable;

/**
 * Replays failed calls, fires new ones by hand, and dry runs both.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 *
 * @spec openspec/specs/outbound-call-log/spec.md#requirement-a-failed-call-is-replayed-from-the-screen-singly-and-in-bulk-req-ocd-002
 */
class CallReplayService implements CallReplayServiceInterface {

	/**
	 * The schema an exhausted call is dead-lettered into.
	 *
	 * @var string
	 */
	public const SCHEMA_DEAD_LETTER = 'sync_item_dead_letter';

	/**
	 * Constructor.
	 *
	 * @param CallRecorder $recorder Reads the call and appends the attempt.
	 * @param CallDispatcherInterface $dispatcher Sends through the original dispatch path.
	 * @param MappingVersionService $mappingVersions Offers and resolves the mapping version.
	 * @param ORObjectService $objectService Writes the dead-letter entry.
	 */
	public function __construct(
		private readonly CallRecorder $recorder,
		private readonly CallDispatcherInterface $dispatcher,
		private readonly MappingVersionService $mappingVersions,
		private readonly ORObjectService $objectService,
	) {

	}//end __construct()

	/**
	 * What a replay would run under, before anybody chooses.
	 *
	 * @param string $uuid The call record uuid.
	 *
	 * @return array{request:array<string,mixed>,versions:array<string,mixed>} The request that
	 *         would be sent, and the mapping versions on offer.
	 *
	 * @spec openspec/specs/outbound-call-log/spec.md#requirement-captured-bodies-age-out-and-the-record-stays-req-ocd-009
	 */
	public function preview(string $uuid): array {
		$record = $this->recorder->read($uuid);

		// The preview shows what the call log shows. The replay request a
		// failure keeps is for the replay itself, behind the replay
		// permission, never for a reader (REQ-OCD-009).
		$request = $this->bagOf(value: ($record['request'] ?? null));

		return [
			'request' => $request,
			'versions' => $this->mappingVersions->choices(
				(string)($record['mapping'] ?? ''),
				(string)($record['mappingVersion'] ?? '')
			),
		];

	}//end preview()

	/**
	 * Replay one failed call.
	 *
	 * @param string $uuid The call record uuid.
	 * @param string $actorUid Who replayed it.
	 * @param array<string,mixed> $options `dryRun` and `mappingVersion`.
	 *
	 * @return array<string,mixed> What happened, per item.
	 *
	 * @spec openspec/changes/call-log-replay-is-a-new-row/specs/outbound-call-log/spec.md#requirement-a-failed-call-is-replayed-from-the-screen-singly-and-in-bulk-req-ocd-002
	 */
	public function replay(string $uuid, string $actorUid, array $options = []): array {
		$record = $this->recorder->read($uuid);
		$dryRun = (($options['dryRun'] ?? false) === true);
		$wantedVersion = ($options['mappingVersion'] ?? null);
		if ($wantedVersion !== null) {
			$wantedVersion = (string)$wantedVersion;
		}

		$resolved = $this->mappingVersions->resolve(
			(string)($record['mapping'] ?? ''),
			(string)($record['mappingVersion'] ?? ''),
			$wantedVersion
		);

		$request = $this->requestOf(record: $record);

		if ($this->requestIsKept(record: $record, request: $request) === false) {
			// The bodies aged out or were never kept (REQ-OCD-009): sending what is left would be a bare
			// request the partner takes for a new call, and it would be recorded as a replay.
			return [
				'call' => $uuid,
				'kind' => CallRecorder::KIND_REPLAYED,
				'succeeded' => false,
				'sent' => false,
				'mappingVersion' => $resolved['version'],
				'detail' => 'The request is no longer kept, so this call cannot be replayed.',
			];
		}

		if ($dryRun === true) {
			// A dry run writes nothing at all: no call, no attempt, no record.
			// An administrator uses it to look at a payload, and looking must
			// not change what they are looking at.
			return [
				'call' => $uuid,
				'kind' => CallRecorder::KIND_DRY_RUN,
				'succeeded' => true,
				'sent' => false,
				'mappingVersion' => $resolved['version'],
				'request' => $request,
				'detail' => 'Dry run: this is the request that would be sent. Nothing was sent.',
			];
		}

		return $this->send(
			uuid: $uuid,
			actorUid: $actorUid,
			target: (string)($record['target'] ?? ''),
			request: $request,
			mappingVersion: $resolved['version']
		);

	}//end replay()

	/**
	 * Send a replay and record it as a row of its own, dead-lettering the call once
	 * it fails and has no attempts left.
	 *
	 * The call log is append-only: a replay is a row linked by replayOf, and the
	 * dead-letter entry is written first so that row is born carrying it. A dispatch
	 * that never reached the partner is recorded the same way, with status 0.
	 *
	 * @param string              $uuid           The call being replayed.
	 * @param string              $actorUid       Who replayed it.
	 * @param string              $target         Where the call goes.
	 * @param array<string,mixed> $request        The request to send.
	 * @param string              $mappingVersion The mapping version the replay runs under.
	 *
	 * @return array<string,mixed> What happened.
	 *
	 * @spec openspec/changes/call-log-replay-is-a-new-row/specs/outbound-call-log/spec.md#requirement-a-failed-call-is-replayed-from-the-screen-singly-and-in-bulk-req-ocd-002
	 */
	private function send(string $uuid, string $actorUid, string $target, array $request, string $mappingVersion): array {
		$sent = true;
		$response = [];
		try {
			$response = $this->dispatcher->dispatch($target, $request);
			$statusCode = (int)$response['statusCode'];
			$detail = (string)$response['detail'];
		} catch (CallDispatchException $exception) {
			$sent = false;
			$statusCode = 0;
			$detail = $exception->getMessage();
		}

		$succeeded = ($statusCode >= 200 && $statusCode < 300);
		$deadLetterRef = '';
		if ($succeeded === false) {
			$deadLetterRef = $this->deadLetterIfExhausted(uuid: $uuid, error: $detail);
		}

		$attempt = [
			'by' => $actorUid,
			'request' => $request,
			'statusCode' => $statusCode,
			'detail' => $detail,
			'mappingVersion' => $mappingVersion,
			'deadLetterRef' => $deadLetterRef,
		];
		if ($sent === true) {
			$attempt['response'] = $response;
		}

		$replay = $this->recorder->recordReplay($uuid, $attempt);

		$outcome = [
			'call' => $uuid,
			'replay' => (string)$replay->getUuid(),
			'kind' => CallRecorder::KIND_REPLAYED,
			'succeeded' => $succeeded,
			'sent' => $sent,
			'mappingVersion' => $mappingVersion,
			'detail' => $detail,
		];
		if ($sent === true) {
			$outcome['statusCode'] = $statusCode;
		}

		return $outcome;

	}//end send()

	/**
	 * Replay several calls, reporting each.
	 *
	 * @param array<int,string> $uuids The call record uuids.
	 * @param string $actorUid Who replayed them.
	 * @param array<string,mixed> $options `dryRun` and `mappingVersion`.
	 *
	 * @return array{succeeded:int,failed:int,items:array<int,array<string,mixed>>} The outcomes.
	 */
	public function replayAll(array $uuids, string $actorUid, array $options = []): array {
		$items = [];
		$succeeded = 0;
		$failed = 0;
		foreach ($uuids as $uuid) {
			try {
				$outcome = $this->replay(uuid: (string)$uuid, actorUid: $actorUid, options: $options);
			} catch (Throwable $exception) {
				$outcome = [
					'call' => (string)$uuid,
					'succeeded' => false,
					'sent' => false,
					'detail' => $exception->getMessage(),
				];
			}

			$items[] = $outcome;
			if (($outcome['succeeded'] ?? false) === true) {
				$succeeded++;
				continue;
			}

			$failed++;
		}

		return ['succeeded' => $succeeded, 'failed' => $failed, 'items' => $items];

	}//end replayAll()

	/**
	 * Fire a call by hand, for something that has not happened yet.
	 *
	 * @param string $target The source, endpoint or subscription to call.
	 * @param array<string,mixed> $request The request to send.
	 * @param string $actorUid Who fired it.
	 * @param bool $dryRun Whether to show the request instead of sending it.
	 *
	 * @return array<string,mixed> What happened.
	 */
	public function fire(string $target, array $request, string $actorUid, bool $dryRun = false): array {
		if ($dryRun === true) {
			return [
				'kind' => CallRecorder::KIND_DRY_RUN,
				'succeeded' => true,
				'sent' => false,
				'request' => $request,
				'detail' => 'Dry run: this is the request that would be sent. Nothing was sent.',
			];
		}

		try {
			$response = $this->dispatcher->dispatch($target, $request);
		} catch (CallDispatchException $exception) {
			$record = $this->recorder->record(
				[
					'target' => $target,
					'request' => $request,
					'statusCode' => 0,
					'statusMessage' => $exception->getMessage(),
					'kind' => CallRecorder::KIND_HAND_FIRED,
					'firedBy' => $actorUid,
				]
			);

			return [
				'call' => (string)$record->getUuid(),
				'kind' => CallRecorder::KIND_HAND_FIRED,
				'succeeded' => false,
				'sent' => false,
				'detail' => $exception->getMessage(),
			];
		}

		$record = $this->recorder->record(
			[
				'target' => $target,
				'request' => $request,
				'response' => $response,
				'statusCode' => (int)$response['statusCode'],
				'statusMessage' => (string)$response['detail'],
				'durationMs' => (int)$response['durationMs'],
				'kind' => CallRecorder::KIND_HAND_FIRED,
				'firedBy' => $actorUid,
			]
		);

		return [
			'call' => (string)$record->getUuid(),
			'kind' => CallRecorder::KIND_HAND_FIRED,
			'succeeded' => ((int)$response['statusCode'] >= 200 && (int)$response['statusCode'] < 300),
			'sent' => true,
			'statusCode' => (int)$response['statusCode'],
			'detail' => (string)$response['detail'],
		];

	}//end fire()

	/**
	 * What a dead-letter entry says went wrong.
	 *
	 * @param string $error What the last attempt failed with.
	 *
	 * @return string The error, or the policy's own wording when the attempt said nothing.
	 *
	 * @spec openspec/changes/call-log-replay-is-a-new-row/specs/outbound-call-log/spec.md#requirement-the-retry-schedule-is-configuration-per-connection-req-ocd-004
	 */
	private static function deadLetterError(string $error): string {
		if ($error === '') {
			return 'The call exhausted its retry policy.';
		}

		return $error;
	}//end deadLetterError()

	/**
	 * The rows that replayed a call.
	 *
	 * @param string $uuid The uuid of the call.
	 *
	 * @return list<array<string,mixed>> The replays' rows.
	 *
	 * @spec openspec/changes/call-log-replay-is-a-new-row/specs/outbound-call-log/spec.md#requirement-the-retry-schedule-is-configuration-per-connection-req-ocd-004
	 */
	private function replaysOf(string $uuid): array {
		$result = $this->objectService->findAll(
			config: ['filters' => ['register' => MessageRecorder::REGISTER, 'schema' => CallRecorder::SCHEMA, 'replayOf' => $uuid]],
			_rbac: false,
			_multitenancy: false
		);

		$replays = [];
		foreach (($result['results'] ?? $result) as $entity) {
			$row = $entity;
			if ($entity instanceof ObjectEntity) {
				$row = $entity->getObject();
			}

			// The filter is checked, not trusted: an ignored filter would hand back every call.
			if (is_array($row) === true && (string)($row['replayOf'] ?? '') === $uuid) {
				$replays[] = $row;
			}
		}

		return $replays;

	}//end replaysOf()

	/**
	 * Dead-letter a call that has used up its configured attempts.
	 *
	 * The call stays replayable: a dead letter is where a failure waits for a
	 * human, not where it goes to be forgotten. Called before the failed replay's
	 * row is written: the call log is append-only, so that row is born carrying
	 * the dead-letter entry rather than being marked afterwards.
	 *
	 * @param string $uuid  The call record uuid.
	 * @param string $error What the attempt being recorded failed with.
	 *
	 * @return string The dead-letter entry's uuid, or '' when the call is not dead-lettered by this attempt.
	 *
	 * @spec openspec/changes/call-log-replay-is-a-new-row/specs/outbound-call-log/spec.md#requirement-the-retry-schedule-is-configuration-per-connection-req-ocd-004
	 */
	private function deadLetterIfExhausted(string $uuid, string $error): string {
		$record = $this->recorder->read($uuid);
		$replays = $this->replaysOf(uuid: $uuid);
		foreach (array_merge([$record], $replays) as $row) {
			if (($row['deadLettered'] ?? false) === true) {
				return '';
			}
		}

		$policy = ($record['retryPolicy'] ?? []);
		$maxAttempts = 1;
		if (is_array($policy) === true) {
			$maxAttempts = (int)($policy['maxAttempts'] ?? 1);
		}

		if ($maxAttempts < 1) {
			$maxAttempts = 1;
		}

		// The call's own attempts, every replay's row, and the attempt being recorded now.
		$attempts = count($record['attempts']) + count($replays) + 1;
		if ($attempts < $maxAttempts) {
			return '';
		}

		$entry = $this->objectService->saveObject(
			object: [
				'synchronization' => '',
				'originId' => $uuid,
				'phase' => 'outbound-call',
				'payload' => $this->requestOf(record: $record),
				'error' => self::deadLetterError(error: $error),
				'status' => 'failed',
				'retryCount' => $attempts,
				'attempts' => [
					[
						'at' => (new DateTimeImmutable())->format('c'),
						'error' => $error,
					],
				],
			],
			register: MessageRecorder::REGISTER,
			schema: self::SCHEMA_DEAD_LETTER,
		);

		if ($entry instanceof ObjectEntity) {
			return (string)$entry->getUuid();
		}

		return '';

	}//end deadLetterIfExhausted()

	/**
	 * The request a replay sends, narrowed to an array.
	 *
	 * A failed call keeps the request it sent as `replayRequest`, because the
	 * stored `request` carries no body outside an investigation window
	 * (REQ-OCD-009). The stored `request` is the fallback for records written
	 * before that.
	 *
	 * @param array<string,mixed> $record The stored call record.
	 *
	 * @return array<string,mixed> The request, or an empty array.
	 *
	 * @spec openspec/specs/outbound-call-log/spec.md#requirement-captured-bodies-age-out-and-the-record-stays-req-ocd-009
	 */
	private function requestOf(array $record): array {
		$replayRequest = $this->bagOf(value: ($record['replayRequest'] ?? null));
		if ($replayRequest !== []) {
			return $replayRequest;
		}

		return $this->bagOf(value: ($record['request'] ?? null));
	}//end requestOf()

	/**
	 * Whether the record still holds the request it would replay.
	 *
	 * A call that kept `replayRequest` can always be replayed. Without one, a
	 * GET or HEAD has nothing to lose, but any other method needs the body it
	 * sent: the record is refused when its bodies were stripped (`bodyExpiredAt`),
	 * were withheld or never captured (`bodyCaptured: false`), or, for a record
	 * that predates `bodyCaptured`, when the stored request holds no body.
	 *
	 * @param array<string,mixed> $record The stored call record.
	 * @param array<string,mixed> $request The request `requestOf()` chose.
	 *
	 * @return bool True when the request can be replayed as it was sent.
	 *
	 * @spec openspec/specs/outbound-call-log/spec.md#requirement-captured-bodies-age-out-and-the-record-stays-req-ocd-009
	 */
	private function requestIsKept(array $record, array $request): bool {
		if ($this->bagOf(value: ($record['replayRequest'] ?? null)) !== []) {
			return true;
		}

		if ($request === []) {
			return false;
		}

		$method = strtoupper((string)($request['method'] ?? 'POST'));
		if ($method === 'GET' || $method === 'HEAD') {
			return true;
		}

		$captured = ($record['bodyCaptured'] ?? null);
		$hasBody = (isset($request['body']) === true || isset($request['json']) === true);

		return (
			empty($record['bodyExpiredAt']) === true
			&& $captured !== false
			&& ($captured === true || $hasBody === true)
		);
	}//end requestIsKept()

	/**
	 * A stored bag narrowed to an array.
	 *
	 * A record is whatever was stored, so the value may be anything, and the
	 * coding standard allows neither `?:` nor a ternary to narrow it inline.
	 *
	 * @param mixed $value The stored value.
	 *
	 * @return array<string,mixed> The value, or an empty array.
	 */
	private function bagOf(mixed $value): array {
		if (is_array($value) === true) {
			return $value;
		}

		return [];
	}//end bagOf()
}//end class

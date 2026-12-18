<?php

/**
 * Integriq CallRecorder.
 *
 * Makes one outbound call a thing an administrator can list, filter and act
 * on: the target, the trace id it belongs to, the request as sent, the
 * response as received, the status, the duration and the retry policy that
 * governed it. Recording the policy matters as much as configuring it; a call
 * that stopped after two attempts cannot be explained a month later, when the
 * policy has changed twice.
 *
 * Secrets are redacted before the write. A log that stores a bearer token is
 * a breach with a search box.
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
use OCA\Integriq\Outbound\BodyRedactor;
use OCA\Integriq\Outbound\MessageRecorder;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Service\Security\SecretRedactorInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use Throwable;

/**
 * Writes and updates outbound call records.
 *
 * `call_log` is admin-only in the register, so every read and write here runs
 * with `_rbac: false`: the callers gate access (CallLogController with the
 * call-log permissions), and the engine records calls for whoever triggered them.
 *
 * @spec openspec/specs/outbound-call-log/spec.md#requirement-every-outbound-call-is-a-record-with-its-request-and-its-response-req-ocd-001
 * @spec openspec/specs/outbound-call-log/spec.md#requirement-call-records-are-readable-only-by-admins-and-through-integriqs-own-endpoints-req-ocd-012
 */
class CallRecorder implements CallRecorderInterface {

	/**
	 * The schema one call record is stored under.
	 *
	 * @var string
	 */
	public const SCHEMA = 'call_log';

	/**
	 * The event triggered this call.
	 *
	 * @var string
	 */
	public const KIND_TRIGGERED = 'triggered';

	/**
	 * An administrator replayed a call that had already happened.
	 *
	 * @var string
	 */
	public const KIND_REPLAYED = 'replayed';

	/**
	 * An administrator sent one that had not.
	 *
	 * @var string
	 */
	public const KIND_HAND_FIRED = 'hand-fired';

	/**
	 * Nothing was sent; the request that would be sent was shown.
	 *
	 * @var string
	 */
	public const KIND_DRY_RUN = 'dry-run';

	/**
	 * What the register accepts in the `source` relation.
	 *
	 * @var string
	 */
	private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

	/**
	 * Constructor.
	 *
	 * @param ORObjectService $objectService Persists the records.
	 * @param BodyRedactor $redactor Redacts before the write, never after.
	 * @param BodyCapturePolicy $bodyCapturePolicy Keeps bodies only inside a source's investigation window.
	 * @param SecretRedactorInterface $sensitiveFields The header-name and issued-token rules CallService's call log uses.
	 */
	public function __construct(
		private readonly ORObjectService $objectService,
		private readonly BodyRedactor $redactor,
		private readonly BodyCapturePolicy $bodyCapturePolicy,
		private readonly SecretRedactorInterface $sensitiveFields,
	) {

	}//end __construct()

	/**
	 * The record fields every call carries, before source, replay and body policy.
	 *
	 * @param array<string,mixed> $call The call.
	 *
	 * @return array<string,mixed> The base record.
	 */
	private function baseRecord(array $call): array {
		$now = (new DateTimeImmutable())->format('c');

		$record = array_merge($this->exchangeFields(call: $call), $this->outcomeFields(call: $call, now: $now));
		$record['attempts'] = [$this->firstAttempt(call: $call, at: $now)];

		return $record;
	}//end baseRecord()

	/**
	 * Where a call went and what it sent and got back.
	 *
	 * @param array<string,mixed> $call The call.
	 *
	 * @return array<string,mixed> The target, trace, direction, request and response fields.
	 */
	private function exchangeFields(array $call): array {
		return [
			'target' => (string)($call['target'] ?? ''),
			'traceId' => (string)($call['traceId'] ?? ''),
			'direction' => 'outbound',
			// The stored request is what a replay sends, so it keeps BodyRedactor's secret
			// rules only until the body policy has copied it to `replayRequest`.
			'request' => $this->redactor->redactContext($this->asArray(value: ($call['request'] ?? [])), personalData: false),
			'response' => $this->redactExchange(exchange: $this->asArray(value: ($call['response'] ?? []))),
		];
	}//end exchangeFields()

	/**
	 * How a call ended, who fired it and with which mapping.
	 *
	 * @param array<string,mixed> $call The call.
	 * @param string              $now  The ISO time the record is made.
	 *
	 * @return array<string,mixed> The status, timing, origin, mapping and dead-letter fields.
	 */
	private function outcomeFields(array $call, string $now): array {
		return [
			'statusCode' => (int)($call['statusCode'] ?? 0),
			'statusMessage' => (string)($call['statusMessage'] ?? ''),
			'durationMs' => (int)($call['durationMs'] ?? 0),
			'kind' => (string)($call['kind'] ?? self::KIND_TRIGGERED),
			'firedBy' => (string)($call['firedBy'] ?? ''),
			'retryPolicy' => $this->asArray(value: ($call['retryPolicy'] ?? [])),
			'mapping' => (string)($call['mapping'] ?? ''),
			'mappingVersion' => (string)($call['mappingVersion'] ?? ''),
			'deadLettered' => (($call['deadLetterRef'] ?? '') !== ''),
			'created' => $now,
		];
	}//end outcomeFields()

	/**
	 * The first attempt entry of a call.
	 *
	 * @param array<string,mixed> $call The call.
	 * @param string              $at   The ISO time the record was made.
	 *
	 * @return array<string,mixed> The attempt.
	 */
	private function firstAttempt(array $call, string $at): array {
		$statusCode = (int)($call['statusCode'] ?? 0);
		return [
			'at' => $at,
			'by' => (string)($call['firedBy'] ?? ''),
			'kind' => (string)($call['kind'] ?? self::KIND_TRIGGERED),
			'statusCode' => $statusCode,
			'outcome' => $this->outcomeOf(statusCode: $statusCode),
			'detail' => (string)($call['statusMessage'] ?? ''),
			'mappingVersion' => (string)($call['mappingVersion'] ?? ''),
		];
	}//end firstAttempt()

	/**
	 * Record one call.
	 *
	 * @param array<string,mixed> $call The call: `target`, `traceId`, `request`, `response`,
	 *                                  `statusCode`, `statusMessage`, `durationMs`, `kind`,
	 *                                  `firedBy`, `retryPolicy`, `mapping`, `mappingVersion`.
	 *
	 * @return ObjectEntity The record.
	 *
	 * @spec openspec/specs/outbound-call-log/spec.md#requirement-every-outbound-call-is-a-record-with-its-request-and-its-response-req-ocd-001
	 */
	public function record(array $call): ObjectEntity {
		$record = $this->baseRecord(call: $call);
		$source = $this->sourceRef(call: $call);
		if ($source !== null) {
			$record['source'] = $source;
		}

		// A replay's row names the call it replays, and the dead-letter entry it landed in.
		$record += array_filter(
			['replayOf' => (string)($call['replayOf'] ?? ''), 'deadLetterRef' => (string)($call['deadLetterRef'] ?? '')],
			static fn (string $value): bool => $value !== ''
		);

		// Bodies only inside the source's investigation window; a failure keeps
		// its request for a replay (REQ-OCD-001, REQ-OCD-009).
		$record = $this->bodyCapturePolicy->apply(
			record: $record,
			sourceData: $this->sourceData(uuid: $source),
			logBody: false,
			errorExpires: null
		);

		// Personal data is masked in what an administrator reads; `replayRequest`
		// keeps the values a replay sends, and is never listed (REQ-PDM-001).
		$record = $this->maskPersonalData(record: $record);

		return $this->objectService->saveObject(
			object: $record,
			options: RegisterSave::options(register: MessageRecorder::REGISTER, schema: self::SCHEMA),
			_rbac: false,
			_multitenancy: false
		);

	}//end record()

	/**
	 * Append an attempt to a call that already exists.
	 *
	 * The first attempt is never overwritten: what happened the first time is
	 * the reason somebody is looking.
	 *
	 * @param string $uuid The call record uuid.
	 * @param array<string,mixed> $attempt The attempt: `by`, `kind`, `statusCode`, `detail`,
	 *                                     `mappingVersion`, and optionally `request`/`response`.
	 *
	 * @return ObjectEntity The updated record.
	 *
	 * @spec openspec/specs/outbound-call-log/spec.md#requirement-captured-bodies-age-out-and-the-record-stays-req-ocd-009
	 */
	public function appendAttempt(string $uuid, array $attempt): ObjectEntity {
		$record = $this->read(uuid: $uuid);
		$statusCode = (int)($attempt['statusCode'] ?? 0);

		$outcome = $this->outcomeOf(statusCode: $statusCode);

		$record['attempts'][] = [
			'at' => (new DateTimeImmutable())->format('c'),
			'by' => (string)($attempt['by'] ?? ''),
			'kind' => (string)($attempt['kind'] ?? self::KIND_REPLAYED),
			'statusCode' => $statusCode,
			'outcome' => $outcome,
			'detail' => (string)($attempt['detail'] ?? ''),
			'mappingVersion' => (string)($attempt['mappingVersion'] ?? ($record['mappingVersion'] ?? '')),
		];

		if (isset($attempt['response']) === true) {
			$response = $this->redactExchange(exchange: $this->asArray(value: $attempt['response']));
			$sourceData = $this->sourceData(uuid: $this->sourceRef(call: $record));
			if ($this->bodyCapturePolicy->isOpen(sourceData: $sourceData, now: $this->bodyCapturePolicy->now()) === false) {
				unset($response['body']);
			}

			$record['response'] = $this->redactor->maskPersonalData(context: $response);
		}

		// A replay that succeeded no longer needs the request it replayed (REQ-OCD-009).
		if ($outcome === 'succeeded') {
			unset($record['replayRequest']);
		}

		$record['statusCode'] = $statusCode;
		$record['statusMessage'] = (string)($attempt['detail'] ?? $record['statusMessage'] ?? '');

		return $this->write(uuid: $uuid, record: $record);

	}//end appendAttempt()

	/**
	 * Record a replay of a call as a row of its own, linked to the call by `replayOf`.
	 *
	 * The call log is append-only: a replay never changes the row it replays, so the
	 * attempt that failed first stays exactly as it was. The replay's row is written the
	 * way a first call is (redacted, its body only inside the source's window), with the
	 * replay's attempt, response and status, the mapping version it ran under, who ran
	 * it, and, when it used up the call's retry policy, the dead-letter entry.
	 *
	 * @param string              $uuid    The uuid of the call that was replayed.
	 * @param array<string,mixed> $attempt The attempt: by, request, statusCode, detail, mappingVersion,
	 *                                     response, deadLetterRef.
	 *
	 * @return ObjectEntity The replay's row.
	 *
	 * @spec openspec/changes/archive/2026-11-30-call-log-replay-is-a-new-row/specs/outbound-call-log/spec.md#requirement-a-failed-call-is-replayed-from-the-screen-singly-and-in-bulk-req-ocd-002
	 */
	public function recordReplay(string $uuid, array $attempt): ObjectEntity {
		$original = $this->read(uuid: $uuid);

		return $this->record(
			call: [
				'replayOf' => $uuid,
				'kind' => self::KIND_REPLAYED,
				'firedBy' => ($attempt['by'] ?? ''),
				'target' => ($original['target'] ?? ''),
				'source' => ($original['source'] ?? null),
				'traceId' => ($original['traceId'] ?? ''),
				'request' => ($attempt['request'] ?? []),
				'response' => ($attempt['response'] ?? []),
				'statusCode' => ($attempt['statusCode'] ?? 0),
				'statusMessage' => ($attempt['detail'] ?? ''),
				'retryPolicy' => ($original['retryPolicy'] ?? []),
				'mapping' => ($original['mapping'] ?? ''),
				'mappingVersion' => ($attempt['mappingVersion'] ?? ''),
				'deadLetterRef' => ($attempt['deadLetterRef'] ?? ''),
			]
		);

	}//end recordReplay()

	/**
	 * Mark a call as having exhausted its retries.
	 *
	 * @param string $uuid The call record uuid.
	 * @param string $deadLetterRef The dead-letter entry it landed in.
	 *
	 * @return ObjectEntity The updated record.
	 */
	public function markDeadLettered(string $uuid, string $deadLetterRef = ''): ObjectEntity {
		$record = $this->read(uuid: $uuid);
		$record['deadLettered'] = true;
		$record['deadLetterRef'] = $deadLetterRef;

		return $this->write(uuid: $uuid, record: $record);

	}//end markDeadLettered()

	/**
	 * Read one call record.
	 *
	 * @param string $uuid The record uuid.
	 *
	 * @return array<string,mixed> The record.
	 *
	 * @throws DoesNotExistException When there is no such call.
	 */
	public function read(string $uuid): array {
		// Unscoped: read by the forward and hold queues and the replay as the system; a user read goes through readInOrganisation().
		return $this->readRecord(uuid: $uuid, multitenancy: false);

	}//end read()

	/**
	 * Read one call record of the caller's organisation, for a user request.
	 *
	 * Another organisation's call answers exactly as an unknown one.
	 *
	 * @param string $uuid The record uuid.
	 *
	 * @return array<string,mixed> The record.
	 *
	 * @throws DoesNotExistException When there is no such call in the caller's organisation.
	 *
	 * @spec openspec/changes/archive/2026-11-17-integriq-tenant-scoping/specs/tenant-scoping/spec.md#requirement-a-user-only-reaches-their-own-organisations-integriq-objects-req-ten-001
	 */
	public function readInOrganisation(string $uuid): array {
		return $this->readRecord(uuid: $uuid, multitenancy: true);

	}//end readInOrganisation()

	/**
	 * Read one call record, with or without the organisation filter.
	 *
	 * @param string $uuid         The record uuid.
	 * @param bool   $multitenancy Whether OpenRegister keeps the read to the caller's organisation.
	 *
	 * @return array<string,mixed> The record.
	 *
	 * @throws DoesNotExistException When there is no such call.
	 */
	private function readRecord(string $uuid, bool $multitenancy): array {
		$entity = $this->objectService->find(
			id: $uuid,
			options: new ObjectFindOptions(register: MessageRecorder::REGISTER, schema: self::SCHEMA),
			_rbac: false,
			_multitenancy: $multitenancy
		);

		if (($entity instanceof ObjectEntity) === false) {
			throw new DoesNotExistException('No call "' . $uuid . '".');
		}

		$record = $entity->getObject();
		if (is_array(($record['attempts'] ?? null)) === false) {
			$record['attempts'] = [];
		}

		return $record;

	}//end readRecord()

	/**
	 * The source relation for a call, when there is one.
	 *
	 * `source` on `call_log` is a uuid relation to a source object, so the
	 * register refuses anything else. A call's target is often not a source
	 * (a pre-check URL, a partner name), and writing it there made the
	 * register refuse the whole record, so the call that failed was never
	 * kept. The target stays in `target`; `source` is only set when the call
	 * names a source uuid, or when its target is one.
	 *
	 * @param array<string,mixed> $call The call as handed to record().
	 *
	 * @return string|null The source uuid, or null when the call has none.
	 *
	 * @spec openspec/specs/outbound-call-log/spec.md#requirement-every-outbound-call-is-a-record-with-its-request-and-its-response-req-ocd-001
	 */
	private function sourceRef(array $call): ?string {
		foreach ([($call['source'] ?? null), ($call['target'] ?? null)] as $candidate) {
			if (is_string($candidate) === true && preg_match(self::UUID_PATTERN, $candidate) === 1) {
				return $candidate;
			}
		}

		return null;

	}//end sourceRef()

	/**
	 * The source a call went to, for its investigation window.
	 *
	 * A source that cannot be read has no window, so no body is kept.
	 *
	 * @param string|null $uuid The source uuid, or null when the call has none.
	 *
	 * @return array<string,mixed> The source, or an empty array.
	 *
	 * @spec openspec/specs/outbound-call-log/spec.md#requirement-an-administrator-opens-a-bounded-investigation-window-per-source-req-ocd-008
	 */
	private function sourceData(?string $uuid): array {
		if ($uuid === null) {
			return [];
		}

		try {
			$source = $this->objectService->find(
				id: $uuid,
				options: new ObjectFindOptions(register: MessageRecorder::REGISTER, schema: 'source'),
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable) {
			return [];
		}

		if (($source instanceof ObjectEntity) === false) {
			return [];
		}

		return $source->getObject();

	}//end sourceData()

	/**
	 * Whether a status code counts as a success.
	 *
	 * @param int $statusCode The status code.
	 *
	 * @return bool True for 2xx.
	 */
	private function isSuccess(int $statusCode): bool {
		return ($statusCode >= 200 && $statusCode < 300);

	}//end isSuccess()

	/**
	 * The attempt outcome a status code stands for.
	 *
	 * @param int $statusCode The HTTP status code.
	 *
	 * @return string `succeeded` for a 2xx code, `failed` otherwise.
	 */
	private function outcomeOf(int $statusCode): string {
		if ($this->isSuccess(statusCode: $statusCode) === true) {
			return 'succeeded';
		}

		return 'failed';

	}//end outcomeOf()

	/**
	 * Redact a response before it is stored: the BodyRedactor's rules, plus the
	 * rules CallService's call log applies (a session-, token- or cookie-named
	 * header, and the tokens an upstream issued in a JSON body). Never used for
	 * the stored request: a replay sends that request, and a masked session
	 * header or token would go out as the placeholder. Only the stored copy is
	 * redacted; the caller keeps what it got.
	 *
	 * @param array<string,mixed> $exchange The response.
	 *
	 * @return array<string,mixed> The redacted copy.
	 *
	 * @spec openspec/specs/outbound-call-log/spec.md#requirement-every-outbound-call-is-a-record-with-its-request-and-its-response-req-ocd-001
	 */
	private function redactExchange(array $exchange): array {
		if (is_string(($exchange['body'] ?? null)) === true) {
			$exchange['body'] = $this->sensitiveFields->redactIssuedTokensInJson(body: $exchange['body']);
		}

		$redacted = $this->redactor->redactContext($exchange);
		if (is_array(($redacted['headers'] ?? null)) === false) {
			return $redacted;
		}

		foreach ($redacted['headers'] as $name => $value) {
			if (is_string($name) === false || $this->sensitiveFields->isSensitiveHeaderName(name: $name) === false) {
				continue;
			}

			$redacted['headers'][$name] = BodyRedactor::PLACEHOLDER;
			if (is_array($value) === true) {
				$redacted['headers'][$name] = array_fill(0, count($value), BodyRedactor::PLACEHOLDER);
			}
		}

		return $redacted;

	}//end redactExchange()

	/**
	 * A record with the personal data in its stored request and response masked.
	 *
	 * @param array<string,mixed> $record The record.
	 *
	 * @return array<string,mixed> The masked record.
	 *
	 * @spec openspec/changes/archive/2026-11-20-call-log-personal-data-masking/specs/outbound-call-log/spec.md#requirement-personal-data-is-masked-before-a-body-is-logged-req-pdm-001
	 */
	private function maskPersonalData(array $record): array {
		foreach (['request', 'response'] as $bag) {
			if (is_array(($record[$bag] ?? null)) === true) {
				$record[$bag] = $this->redactor->maskPersonalData(context: $record[$bag]);
			}
		}

		return $record;

	}//end maskPersonalData()

	/**
	 * Coerce a request or response bag to an array.
	 *
	 * @param mixed $value The bag.
	 *
	 * @return array<string,mixed> The array.
	 */
	private function asArray(mixed $value): array {
		if (is_array($value) === true) {
			return $value;
		}

		if (is_string($value) === true && $value !== '') {
			return ['body' => $value];
		}

		return [];

	}//end asArray()

	/**
	 * Write a record back.
	 *
	 * @param string $uuid The record uuid.
	 * @param array<string,mixed> $record The payload.
	 *
	 * @return ObjectEntity The saved record.
	 */
	private function write(string $uuid, array $record): ObjectEntity {
		return $this->objectService->saveObject(
			object: $record,
			options: RegisterSave::options(register: MessageRecorder::REGISTER, schema: self::SCHEMA, uuid: $uuid),
			_rbac: false,
			_multitenancy: false
		);

	}//end write()

}//end class

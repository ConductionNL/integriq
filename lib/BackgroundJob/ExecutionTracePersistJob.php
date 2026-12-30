<?php

/**
 * Integriq execution-trace save job.
 *
 * Writes the execution_trace of a finished gateway call that
 * ExecutionTraceService::persistLater() queued, so the call answered without
 * waiting for the OpenRegister create (integriq#5842).
 *
 * @category BackgroundJob
 * @package  OCA\Integriq\BackgroundJob
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/gateway-trace-save-after-response/specs/execution-trace/spec.md#requirement-trace-persistence-as-one-execution_trace-object-per-execution-req-004
 */

declare(strict_types=1);

namespace OCA\Integriq\BackgroundJob;

use OCA\Integriq\Service\ExecutionTraceService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Saves one queued execution trace.
 *
 * @spec openspec/changes/gateway-trace-save-after-response/specs/execution-trace/spec.md#requirement-trace-persistence-as-one-execution_trace-object-per-execution-req-004
 */
class ExecutionTracePersistJob extends QueuedJob {

	/**
	 * Largest job argument, as JSON, that Nextcloud 32 stores. Later versions
	 * declare their own limit in {@see SERVER_ARGUMENT_LIMIT} (32000 in NC 35).
	 *
	 * @var integer
	 */
	public const ARGUMENT_LIMIT = 4000;

	/**
	 * The server constant holding the job-argument limit, where the server declares one.
	 *
	 * @var string
	 */
	private const SERVER_ARGUMENT_LIMIT = 'OC\\BackgroundJob\\JobList::MAX_ARGUMENT_JSON_LENGTH';

	/**
	 * Constructor.
	 *
	 * @param ITimeFactory          $time   Time factory for the job base class.
	 * @param ExecutionTraceService $traces Writes the trace and queues its export.
	 * @param LoggerInterface       $logger Logs a trace that could not be written.
	 */
	public function __construct(
		ITimeFactory $time,
		private readonly ExecutionTraceService $traces,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(time: $time);

	}//end __construct()

	/**
	 * Write the queued trace. A malformed argument is dropped; a failed write
	 * is logged and not retried, like a failed write in the request was.
	 *
	 * @param mixed $argument ['payload' => the execution_trace payload].
	 *
	 * @return void
	 *
	 * @spec openspec/changes/gateway-trace-save-after-response/specs/execution-trace/spec.md#requirement-trace-persistence-as-one-execution_trace-object-per-execution-req-004
	 */
	public function run(mixed $argument): void {
		$payload = self::payloadIn(argument: $argument);
		if ($payload === null) {
			$this->logger->warning('ExecutionTracePersistJob: dropped a queued trace without a traceId.');
			return;
		}

		try {
			$this->traces->persistQueued(payload: $payload);
		} catch (Throwable $exception) {
			$this->logger->warning(
				'ExecutionTracePersistJob: failed to persist execution_trace.',
				['traceId' => $payload['traceId'], 'exception' => $exception->getMessage()]
			);
		}

	}//end run()

	/**
	 * The trace payload in a job argument, or null when it has none or no traceId.
	 *
	 * @param mixed $argument The job argument.
	 *
	 * @return array<string, mixed>|null The payload.
	 */
	private static function payloadIn(mixed $argument): ?array {
		$payload = null;
		if (is_array($argument) === true && is_array($argument['payload'] ?? null) === true) {
			$payload = $argument['payload'];
		}

		if (is_string($payload['traceId'] ?? null) === false || $payload['traceId'] === '') {
			return null;
		}

		return $payload;

	}//end payloadIn()

	/**
	 * Whether a trace payload fits in this job's argument: the server's own
	 * limit where it declares one, else Nextcloud 32's 4000 characters.
	 *
	 * @param array<string, mixed> $payload The execution_trace payload.
	 *
	 * @return boolean True when the queued argument fits.
	 *
	 * @spec openspec/changes/gateway-trace-save-after-response/specs/execution-trace/spec.md#requirement-trace-persistence-as-one-execution_trace-object-per-execution-req-004
	 */
	public static function fits(array $payload): bool {
		$limit = self::ARGUMENT_LIMIT;
		if (defined(self::SERVER_ARGUMENT_LIMIT) === true && is_int(constant(self::SERVER_ARGUMENT_LIMIT)) === true) {
			$limit = constant(self::SERVER_ARGUMENT_LIMIT);
		}

		$json = json_encode(['payload' => $payload]);
		return $json !== false && strlen($json) <= $limit;

	}//end fits()
}//end class

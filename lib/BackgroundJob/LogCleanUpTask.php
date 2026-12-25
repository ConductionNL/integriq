<?php

/**
 * Integriq LogCleanUpTask.
 *
 * Background job task for cleaning up old logs in the Integriq
 * application. Removes expired call logs and job logs to maintain
 * database performance.
 *
 * @category Cron
 * @package  OCA\Integriq\BackgroundJob
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\BackgroundJob;

use DateTime;
use OCA\Integriq\Outbound\Call\BodyCapturePolicyInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\SavePolicy;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Background job task for cleaning up expired logs.
 *
 * Runs periodically to remove old call logs and job logs from the database
 * and prevent storage bloat.
 *
 * @psalm-api
 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
 * @SuppressWarnings(PHPMD.LongVariable)
 */
class LogCleanUpTask extends TimedJob {
	/**
	 * Constructor.
	 *
	 * Initializes the log cleanup task with required dependencies and
	 * configures the background job settings.
	 *
	 * Run every minute. @todo change to hour.
	 *
	 * Delay until low-load time.
	 *
	 * Only run one instance of this job at a time.
	 *
	 * @param ITimeFactory $time Time factory for job scheduling.
	 * @param OrObjectService $orObjectService OR object service for log operations.
	 * @param BodyCapturePolicyInterface $bodyCapturePolicy Strips call bodies past their expiry.
	 * @param LoggerInterface $logger Logs a record that could not be stripped or deleted.
	 */
	public function __construct(
		ITimeFactory $time,
		private readonly OrObjectService $orObjectService,
		private readonly BodyCapturePolicyInterface $bodyCapturePolicy,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(time: $time);

		$this->setInterval(seconds: 60);

		$this->setTimeSensitivity(sensitivity: IJob::TIME_INSENSITIVE);

		$this->setAllowParallelRuns(allow: true);

	}//end __construct()

	/**
	 * Delete expired objects for a given schema in the openconnector register.
	 *
	 * Finds all objects with a non-null `expires` field that is in the past,
	 * then deletes them one by one via OR ObjectService. These are integriq's
	 * own logs and the sweep runs under cron, where there is no session user:
	 * with RBAC on, the admin-only rules (`call_log`, `stuf_message`) hide every
	 * row and nothing would ever be deleted, so it reads and deletes with
	 * `_rbac: false`.
	 *
	 * @param string $schema The schema slug to clean up.
	 * @param array<string,string> $only Property values a row must have to be deleted, e.g. `['status' => 'retrying']`.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 * @spec openspec/specs/outbound-call-log/spec.md#requirement-captured-bodies-age-out-and-the-record-stays-req-ocd-009
	 */
	private function cleanupSchema(string $schema, array $only = []): void {
		$now = (new DateTime())->format('Y-m-d H:i:s');
		// System path: the cron clean-up expires the logs of every organisation.
		$matches = $this->orObjectService->findAll(
			config: [
				'filters' => [
					'register' => 'integriq',
					'schema' => $schema,
					'expires[lt]' => $now,
				] + $only,
			],
			_rbac: false,
			_multitenancy: false
		);

		$objects = $matches['results'] ?? $matches;
		foreach ($objects as $object) {
			// The filter is a hint to OpenRegister, not a guarantee: match the guard again before deleting.
			$data = $object->getObject();
			foreach ($only as $property => $value) {
				if (is_array($data) === false || ($data[$property] ?? null) !== $value) {
					continue 2;
				}
			}

			try {
				// System path: the cron clean-up expires the logs of every organisation.
				$this->orObjectService->deleteObject(new ObjectDeletion(uuid: $object->getUuid()), _rbac: false, _multitenancy: false);
			} catch (\Exception $e) {
				// Continue with remaining objects even if one deletion fails.
				$this->logger->warning(
					'LogCleanUpTask: could not delete expired {schema} record {uuid}: {error}',
					['schema' => $schema, 'uuid' => $object->getUuid(), 'error' => $e->getMessage()]
				);
			}
		}

	}//end cleanupSchema()

	/**
	 * Strip the bodies of every call record past its `bodyExpiresAt`, and keep the record.
	 *
	 * Removes the request and response bodies and `replayRequest`, sets
	 * `bodyCaptured` to false and `bodyExpiredAt` to now, and drops
	 * `bodyExpiresAt` so the record is not picked up again. The record itself
	 * stays until its own `expires`.
	 *
	 * @return int How many records were stripped.
	 *
	 * @spec openspec/specs/outbound-call-log/spec.md#requirement-captured-bodies-age-out-and-the-record-stays-req-ocd-009
	 */
	public function stripExpiredBodies(): int {
		$now = new DateTime();
		// System path: the cron clean-up expires the logs of every organisation.
		$matches = $this->orObjectService->findAll(
			config: [
				'filters' => [
					'register' => 'integriq',
					'schema' => 'call_log',
					'bodyExpiresAt[lt]' => $now->format('Y-m-d H:i:s'),
				],
			],
			_rbac: false,
			_multitenancy: false
		);

		$stripped = 0;
		foreach (($matches['results'] ?? $matches) as $object) {
			if ($this->stripOne(object: $object, now: $now) === true) {
				$stripped++;
			}
		}

		return $stripped;

	}//end stripExpiredBodies()

	/**
	 * Strip the bodies of one call record and write it back.
	 *
	 * @param object   $object The call record entity.
	 * @param DateTime $now    The clean-up moment.
	 *
	 * @return bool Whether the record was written.
	 */
	private function stripOne(object $object, DateTime $now): bool {
		$record = $object->getObject();
		$bags = $this->bodyCapturePolicy->strip(
			request: $this->bag(value: ($record['request'] ?? [])),
			response: $this->bag(value: ($record['response'] ?? []))
		);
		$record['request'] = $bags['request'];
		$record['response'] = $bags['response'];
		unset($record['replayRequest'], $record['bodyExpiresAt']);
		$record['bodyCaptured'] = false;
		$record['bodyExpiredAt'] = $now->format('c');

		try {
			// System path: the cron clean-up expires the logs of every organisation.
			$this->orObjectService->saveObject(
				object: $record,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(register: 'integriq', schema: 'call_log'),
					uuid: $object->getUuid(),
					policy: new SavePolicy(silent: true)
				),
				_rbac: false,
				_multitenancy: false
			);
			return true;
		} catch (\Exception $e) {
			// Continue with the remaining records even if one write fails.
			$this->logger->warning(
				'LogCleanUpTask: could not strip the bodies of call record {uuid}: {error}',
				['uuid' => $object->getUuid(), 'error' => $e->getMessage()]
			);
			return false;
		}

	}//end stripOne()

	/**
	 * A stored request or response narrowed to an array.
	 *
	 * @param mixed $value The stored value.
	 *
	 * @return array<string,mixed> The value, or an empty array.
	 */
	private function bag(mixed $value): array {
		if (is_array($value) === true) {
			return $value;
		}

		return [];

	}//end bag()

	/**
	 * Execute the log cleanup task.
	 *
	 * This method removes expired logs from all log schemas to maintain
	 * database performance and prevent storage bloat.
	 *
	 * Strip captured bodies past their expiry; the records stay (REQ-OCD-009).
	 *
	 * Clear expired call logs.
	 *
	 * Clear StUF-ZDS messages whose retry never concluded: they keep an envelope until
	 * `expires`. Only rows still `retrying`: a concluded row is an audit record, whatever its
	 * `expires` says.
	 *
	 * Clear expired job logs.
	 *
	 * Clear expired synchronization contract logs.
	 *
	 * Clear expired synchronization logs.
	 *
	 * @param mixed $argument Task arguments (not used in this implementation).
	 *
	 * @return void
	 *
	 * @psalm-param   mixed $argument
	 * @phpstan-param mixed $argument
	 *
	 * @spec openspec/specs/job-scheduling/spec.md
	 */
	public function run(mixed $argument): void {
		$this->stripExpiredBodies();

		$this->cleanupSchema(schema: 'call_log');

		$this->cleanupSchema(schema: 'stuf_message', only: ['status' => 'retrying']);

		$this->cleanupSchema(schema: 'job_log');

		$this->cleanupSchema(schema: 'synchronization_contract_log');

		$this->cleanupSchema(schema: 'synchronization_log');

	}//end run()
}//end class

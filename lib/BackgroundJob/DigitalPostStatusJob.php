<?php

/**
 * Asks the digital post providers what became of the letters they took.
 *
 * @category BackgroundJob
 * @package  OCA\Integriq\BackgroundJob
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

namespace OCA\Integriq\BackgroundJob;

use OCA\Integriq\Service\DigitalPost\DigitalPostAccountInterface;
use OCA\Integriq\Service\DigitalPost\DigitalPostResultInterface;
use OCA\Integriq\Service\DigitalPost\DigitalPostServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Only messages that are still on their way are polled: a delivered, read or
 * failed letter is finished, and asking about it again would be a call nobody
 * needs. A status change dispatches `DigitalPostDeliveredEvent`, so the app
 * that asked for the letter never has to poll integriq itself.
 *
 * @psalm-api
 *
 * @spec openspec/changes/berichtenbox-digital-post-adapter/specs/digital-post-adapter/spec.md#requirement-a-send-is-a-typed-command-with-a-tracked-message-req-dpa-002
 */
class DigitalPostStatusJob extends TimedJob {
	/**
	 * Poll interval in seconds (ten minutes).
	 *
	 * @var integer
	 */
	private const DEFAULT_INTERVAL = 600;

	/**
	 * Constructor.
	 *
	 * @param ITimeFactory $time Time factory for job scheduling.
	 * @param DigitalPostServiceInterface $service The digital post service.
	 * @param OrObjectService $objectService OpenRegister's object-service facade.
	 * @param LoggerInterface $logger Structured logger.
	 * @param DigitalPostAccountInterface $account The service account the poll reads and writes as.
	 */
	public function __construct(
		ITimeFactory $time,
		private readonly DigitalPostServiceInterface $service,
		private readonly OrObjectService $objectService,
		private readonly LoggerInterface $logger,
		private readonly DigitalPostAccountInterface $account,
	) {
		parent::__construct(time: $time);

		$this->setInterval(seconds: self::DEFAULT_INTERVAL);
		$this->setTimeSensitivity(sensitivity: IJob::TIME_INSENSITIVE);
		$this->setAllowParallelRuns(allow: false);
	}//end __construct()

	/**
	 * Poll every message that is still on its way.
	 *
	 * @param mixed $argument Job argument, unused.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/berichtenbox-digital-post-adapter/specs/digital-post-adapter/spec.md
	 */
	protected function run($argument): void {
		unset($argument);

		$this->poll();
	}//end run()

	/**
	 * Poll every open message as the digital post account.
	 *
	 * The job runs with nobody signed in, so the read and the status updates
	 * run as the service account. Without a usable account nothing is polled,
	 * and the administrators are told.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-10-07-digital-post-service-account-and-log-redaction/specs/digital-post-adapter/spec.md#requirement-digital-post-is-stored-as-its-service-account-req-dpa-007
	 */
	public function poll(): void {
		$this->account->runOrRefuse(
			what: 'status poll',
			operation: function (): void {
				$open = $this->openMessages();
				if ($open === []) {
					return;
				}

				$changed = $this->service->pollStatuses($open);
				if ($changed > 0) {
					$this->logger->info('digital-post.status.changed', ['count' => $changed]);
				}
			},
			refuse: static function (string $reason): void {
				// Logged and raised to the administrators already; nothing is polled.
				unset($reason);
			}
		);
	}//end poll()

	/**
	 * Messages that have left but have not finished.
	 *
	 * @return array<int,array<string,mixed>> The messages.
	 *
	 * @spec openspec/changes/berichtenbox-digital-post-adapter/specs/digital-post-adapter/spec.md
	 */
	public function openMessages(): array {
		try {
			$result = $this->objectService->findAll(
				config: [
					'filters' => [
						'register' => DigitalPostServiceInterface::REGISTER,
						'schema' => DigitalPostServiceInterface::SCHEMA,
					],
				]
			);
		} catch (Throwable $e) {
			$this->logger->warning('digital-post.status.read-failed', ['error' => $e->getMessage()]);

			return [];
		}

		$open = [];
		foreach (($result['results'] ?? $result) as $entity) {
			$data = $entity;
		if ($entity instanceof ObjectEntity === true) {
			$data = $entity->getObject();
		}
			if (is_array($data) === false) {
				continue;
			}

			// A finished letter is not polled again. The filter lives here
			// rather than in the query so a backend that ignores an unknown
			// filter cannot hand back every message and have it look like a
			// deliberate answer.
			if ((string)($data['status'] ?? '') !== DigitalPostResultInterface::STATUS_SENT) {
				continue;
			}

			$open[] = $data;
		}

		return $open;
	}//end openMessages()
}//end class

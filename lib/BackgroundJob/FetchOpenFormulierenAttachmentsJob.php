<?php

/**
 * Integriq FetchOpenFormulierenAttachmentsJob.
 *
 * Stores the attachments of one Open Formulieren submission on the object
 * its submit created, outside the webhook request.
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
 * @link https://conduction.nl
 *
 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#requirement-best-effort-attachment-handling-req-005
 */

declare(strict_types=1);

namespace OCA\Integriq\BackgroundJob;

use OCA\Integriq\Exception\DsoConnectionUnavailableException;
use OCA\Integriq\Service\OpenFormulieren\OpenFormulierenConnection;
use OCA\Integriq\Service\OpenFormulieren\SubmissionAttachmentFetcher;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * A QueuedJob: it runs once and removes itself.
 *
 * Cron runs it without a user. It acts as the account the submit ran as,
 * the Open Formulieren connection's account, through the connection's
 * runAs(); never as no user and never under runAsSystem(). Without a usable
 * account it writes nothing. Running it again is safe: a file the object
 * already has is skipped.
 *
 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#requirement-best-effort-attachment-handling-req-005
 */
class FetchOpenFormulierenAttachmentsJob extends QueuedJob {

	/**
	 * Constructor.
	 *
	 * @param ITimeFactory                $time       The time factory.
	 * @param SubmissionAttachmentFetcher $fetcher    Downloads and stores the attachments.
	 * @param OpenFormulierenConnection   $connection Resolves the account and runs as it.
	 * @param LoggerInterface             $logger     The logger.
	 */
	public function __construct(
		ITimeFactory $time,
		private readonly SubmissionAttachmentFetcher $fetcher,
		private readonly OpenFormulierenConnection $connection,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(time: $time);
	}//end __construct()

	/**
	 * Store the attachments this job was queued with.
	 *
	 * @param mixed $argument `['objectId', 'register', 'schema', 'actingUserId', 'attachments' => list]`.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#scenario-the-attachments-are-stored-on-the-created-case-after-the-answer
	 */
	protected function run($argument): void {
		$argument = (array)$argument;
		$objectId = (string)($argument['objectId'] ?? '');
		$refs = (array)($argument['attachments'] ?? []);
		if ($objectId === '' || $refs === []) {
			$this->logger->warning('[FetchOpenFormulierenAttachmentsJob] dropped: no objectId or no attachments in the argument');
			return;
		}

		$actingUserId = (string)($argument['actingUserId'] ?? '');
		try {
			$account = $this->connection->resolveAccount(userId: $actingUserId);
		} catch (DsoConnectionUnavailableException $exception) {
			$this->logger->error(
				'[FetchOpenFormulierenAttachmentsJob] attachments of object ' . $objectId . ' not stored: account "'
				. $actingUserId . '" is not usable (' . $exception->getReason() . ')',
				['object' => $objectId, 'account' => $actingUserId, 'reason' => $exception->getReason()]
			);

			return;
		}

		try {
			$this->connection->runAs(
				$account,
				fn (): array => $this->fetcher->storeOnto(
					objectId: $objectId,
					register: (string)($argument['register'] ?? ''),
					schema: (string)($argument['schema'] ?? ''),
					refs: $refs
				)
			);
		} catch (Throwable $exception) {
			// A job that throws must not take the cron worker down with it.
			$this->logger->error(
				'[FetchOpenFormulierenAttachmentsJob] attachments of object ' . $objectId . ' not stored: ' . $exception->getMessage(),
				['exception' => $exception]
			);
		}
	}//end run()
}//end class

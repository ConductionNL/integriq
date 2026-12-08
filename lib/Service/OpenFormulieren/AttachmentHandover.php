<?php

/**
 * Integriq AttachmentHandover.
 *
 * Queues the attachments of an Open Formulieren submission for the object
 * its submit created, so the webhook answers without waiting on downloads.
 *
 * @category Service
 * @package  OCA\Integriq\Service\OpenFormulieren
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

namespace OCA\Integriq\Service\OpenFormulieren;

use OCP\BackgroundJob\IJobList;
use OCP\IUser;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * One queued job per submission that carries attachments.
 *
 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#requirement-best-effort-attachment-handling-req-005
 */
class AttachmentHandover {

	/**
	 * Constructor.
	 *
	 * @param IJobList        $jobList The background job list.
	 * @param LoggerInterface $logger  Logs a queue failure; it never fails the submit.
	 */
	public function __construct(
		private readonly IJobList $jobList,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Queue the attachments for the object the submit created.
	 *
	 * Nothing is queued without refs, without a created object or without an
	 * account to act as. A failure to queue is logged and swallowed: the case
	 * exists, and the submit's answer stays OpenRegister's.
	 *
	 * @param array<string, mixed>     $answer  OpenRegister's submit answer: id and objects.
	 * @param array<int|string, mixed> $refs    The submission's `attachments`.
	 * @param IUser|null               $account The account the submit ran as.
	 *
	 * @return bool True when a job was queued.
	 *
	 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#scenario-the-attachments-are-stored-on-the-created-case-after-the-answer
	 */
	public function queue(array $answer, array $refs, ?IUser $account): bool {
		$refs = array_values(array_filter($refs, 'is_array'));
		$target = self::targetOf(answer: $answer);
		if ($refs === [] || $target === null || $account === null) {
			return false;
		}

		try {
			$this->jobList->add(
				FetchOpenFormulierenAttachmentsJob::class,
				$target + ['actingUserId' => $account->getUID(), 'attachments' => $refs]
			);
		} catch (Throwable $exception) {
			$this->logger->error(
				'[AttachmentHandover] attachments of object ' . $target['objectId'] . ' not queued: ' . $exception->getMessage(),
				['exception' => $exception]
			);

			return false;
		}

		return true;
	}//end queue()

	/**
	 * The first written object of the answer: id, register, schema.
	 *
	 * @param array<string, mixed> $answer OpenRegister's submit answer.
	 *
	 * @return array{objectId: string, register: string, schema: string}|null
	 *
	 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#scenario-the-attachments-are-stored-on-the-created-case-after-the-answer
	 */
	public static function targetOf(array $answer): ?array {
		$first = (array)(((array)($answer['objects'] ?? []))[0] ?? []);
		$objectId = (string)($first['id'] ?? ($answer['id'] ?? ''));
		$register = (string)($first['register'] ?? '');
		$schema = (string)($first['schema'] ?? '');
		if ($objectId === '' || $register === '' || $schema === '') {
			return null;
		}

		return ['objectId' => $objectId, 'register' => $register, 'schema' => $schema];
	}//end targetOf()
}//end class

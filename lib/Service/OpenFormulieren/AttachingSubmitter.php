<?php

/**
 * Integriq AttachingSubmitter.
 *
 * Reads an Open Formulieren webhook body, creates its case through the
 * destination submitter and hands the submission's attachments over to be
 * stored on that case afterwards.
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

use OCA\OpenRegister\Exception\FormSubmitRefusedException;
use OCP\IUserSession;

/**
 * The submit first, the attachments after it, never the other way round.
 *
 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#requirement-best-effort-attachment-handling-req-005
 */
class AttachingSubmitter {

	/**
	 * Constructor.
	 *
	 * @param DestinationSubmitterInterface $submitter   Creates the case in the inbound request.
	 * @param AttachmentHandover            $attachments Queues the attachments for the created case.
	 * @param IUserSession                  $userSession The account the submit runs as, inside the connection's runAs().
	 */
	public function __construct(
		private readonly DestinationSubmitterInterface $submitter,
		private readonly AttachmentHandover $attachments,
		private readonly IUserSession $userSession,
	) {
	}//end __construct()

	/**
	 * Create the case of one webhook body, then queue its attachments.
	 *
	 * The body's `form.slug`, `submission.uuid` and `values` go to the
	 * submitter, read leniently (a non-array reads as empty). A refusal is
	 * thrown before anything is queued; after a created case the body's
	 * `attachments` are queued, and the answer stays OpenRegister's.
	 *
	 * @param array<string, mixed> $body        The decoded webhook body.
	 * @param string               $payloadHash The sha256 of the raw body, for the audit log.
	 *
	 * @return array<string, mixed> OpenRegister's answer.
	 *
	 * @throws FormSubmitRefusedException As the submitter throws it.
	 *
	 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#scenario-the-attachments-are-stored-on-the-created-case-after-the-answer
	 */
	public function submit(array $body, string $payloadHash): array {
		$answer = $this->submitter->submit(
			formSlug: (string)(((array)($body['form'] ?? []))['slug'] ?? ''),
			submissionId: (string)(((array)($body['submission'] ?? []))['uuid'] ?? ''),
			values: (array)($body['values'] ?? []),
			payloadHash: $payloadHash
		);
		$this->attachments->queue(answer: $answer, refs: (array)($body['attachments'] ?? []), account: $this->userSession->getUser());

		return $answer;
	}//end submit()
}//end class

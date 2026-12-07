<?php

/**
 * Integriq OfficeIntakeController.
 *
 * Takes in the document the Word and Excel task pane sends
 * ({@see OfficeAddinController}). The document becomes an `office-document`
 * intake message and goes through the routing rules like any other channel's:
 * a rule on its title or application opens the case type it names, and a
 * document no rule matches is held in the intake queue with its file.
 * Sending needs the `intake.document` action.
 *
 * @category Controller
 * @package  OCA\Integriq\Controller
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
 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use OCA\Integriq\Exception\IntakeChannelException;
use OCA\Integriq\Intake\Adapter\OfficeDocumentAdapter;
use OCA\Integriq\Intake\IntakeRoutingServiceInterface;
use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Service\ActionAuthServiceInterface;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;

/**
 * Routes a document sent from Word or Excel as an intake message.
 *
 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
 */
class OfficeIntakeController extends Controller {

	/**
	 * The ADR-023 action a person needs to send a document to intake.
	 *
	 * @var string
	 */
	public const ACTION_SEND = 'intake.document';

	/**
	 * Constructor.
	 *
	 * @param IRequest                      $request     The request.
	 * @param IUserSession                  $userSession Who is sending.
	 * @param ActionAuthServiceInterface    $actionAuth  The ADR-023 action gate.
	 * @param OfficeDocumentAdapter         $adapter     Turns the sent document into an intake message.
	 * @param IntakeRoutingServiceInterface $routing     Routes it by the rules, or holds it.
	 * @param IL10N                         $l           Translations.
	 */
	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly ActionAuthServiceInterface $actionAuth,
		private readonly OfficeDocumentAdapter $adapter,
		private readonly IntakeRoutingServiceInterface $routing,
		private readonly IL10N $l,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);

	}//end __construct()

	/**
	 * Take in the document the pane sends and route it.
	 *
	 * Expects the document as `file`, with `title` and `host` (`word` or
	 * `excel`). The same person sending the same bytes again is the same
	 * message, so a second send answers the case the first one opened.
	 *
	 * @return JSONResponse 201 with the message's state, 400 for a bad upload,
	 *                      401 without a sign-in, 403 without the action.
	 *
	 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function send(): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => $this->l->t('Not authenticated')], Http::STATUS_UNAUTHORIZED);
		}

		if ($this->actionAuth->can(user: $user, action: self::ACTION_SEND) === false) {
			return new JSONResponse(
				['error' => $this->l->t('You may not send documents to intake. An administrator must grant you that in Integriq.')],
				Http::STATUS_FORBIDDEN
			);
		}

		$upload = $this->request->getUploadedFile('file');
		$raw = false;
		if (is_array($upload) === true && is_string(($upload['tmp_name'] ?? null)) === true) {
			$raw = file_get_contents($upload['tmp_name']);
		}

		if ($raw === false || $raw === '') {
			return new JSONResponse(
				['error' => $this->l->t('Attach the document as "file".')],
				Http::STATUS_BAD_REQUEST
			);
		}

		try {
			$message = $this->adapter->receive(payload: $this->payload(user: $user, upload: $upload, raw: $raw));
		} catch (IntakeChannelException) {
			return new JSONResponse(
				['error' => $this->l->t('Name the application the document comes from: word or excel.')],
				Http::STATUS_BAD_REQUEST
			);
		}

		$entity = $this->routing->route(message: $message);
		$stored = $entity->getObject();

		return new JSONResponse(
			[
				'id' => (string)$entity->getUuid(),
				'status' => (string)($stored['status'] ?? ''),
				'targetSchema' => (string)($stored['targetSchema'] ?? ''),
				'targetRef' => (string)($stored['targetRef'] ?? ''),
				'reason' => (string)($stored['reason'] ?? ''),
			],
			Http::STATUS_CREATED
		);

	}//end send()

	/**
	 * The channel payload for one sent document.
	 *
	 * @param IUser               $user   The sender.
	 * @param array<string,mixed> $upload The uploaded file.
	 * @param string              $raw    Its bytes.
	 *
	 * @return array<string,mixed> The payload the adapter reads.
	 */
	private function payload(IUser $user, array $upload, string $raw): array {
		return [
			'documentId' => hash('sha256', $user->getUID() . "\n" . $raw),
			'title' => trim((string)$this->request->getParam('title', '')),
			'host' => (string)$this->request->getParam('host', ''),
			'fileName' => (string)($upload['name'] ?? ''),
			'mime' => (string)($upload['type'] ?? ''),
			'contentBase64' => base64_encode($raw),
			'sender' => [
				'id' => $user->getUID(),
				'name' => $user->getDisplayName(),
				'address' => (string)$user->getEMailAddress(),
			],
		];

	}//end payload()
}//end class

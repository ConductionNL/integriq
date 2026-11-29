<?php

/**
 * The VNG Klantinteracties API, `klantcontacten` read half.
 *
 * The routes need a signed-in Nextcloud account (a session, or an app password
 * for a system). They are NOT public: the apps that answer read with that
 * account's own access checks, so the endpoint shows nobody more than the app
 * itself would.
 *
 * @category Controller
 * @package  OCA\Integriq\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 *
 * @spec openspec/changes/klantcontacten-served/specs/vng-klantinteracties-adapter/spec.md#requirement-klantcontacten-are-served-from-the-apps-that-hold-contact-moments-req-005
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use OCA\Integriq\Kernel\AppIdentity;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;

/**
 * Serves the klantcontacten.
 *
 * @spec openspec/changes/klantcontacten-served/specs/vng-klantinteracties-adapter/spec.md#requirement-klantcontacten-are-served-from-the-apps-that-hold-contact-moments-req-005
 */
class CustomerInteractionsApiController extends Controller {

	/**
	 * Constructor.
	 *
	 * @param IRequest                $request  The request.
	 * @param IURLGenerator           $urls     Builds the absolute URLs served here.
	 * @param IUserSession            $session  The signed-in account, handed to the answering apps.
	 * @param CustomerContactsListing $contacts The klantcontacten.
	 */
	public function __construct(
		IRequest $request,
		private readonly IURLGenerator $urls,
		private readonly IUserSession $session,
		private readonly CustomerContactsListing $contacts,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);

	}//end __construct()

	/**
	 * `GET /klantinteracties/api/v1/klantcontacten`.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/klantcontacten-served/specs/vng-klantinteracties-adapter/spec.md#requirement-klantcontacten-are-served-from-the-apps-that-hold-contact-moments-req-005
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function customerContacts(): JSONResponse {
		$asked = $this->request->getParam('page', '1');
		$page  = 1;
		if (is_scalar($asked) === true) {
			$page = (int)$asked;
		}

		return $this->answer(answer: $this->contacts->index(userId: $this->userId(), baseUrl: $this->baseUrl(), page: $page));
	}//end customerContacts()

	/**
	 * `GET /klantinteracties/api/v1/klantcontacten/{uuid}`.
	 *
	 * @param string $uuid The klantcontact.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/klantcontacten-served/specs/vng-klantinteracties-adapter/spec.md#requirement-klantcontacten-are-served-from-the-apps-that-hold-contact-moments-req-005
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function customerContact(string $uuid): JSONResponse {
		return $this->answer(answer: $this->contacts->show(userId: $this->userId(), baseUrl: $this->baseUrl(), uuid: $uuid));
	}//end customerContact()

	/**
	 * The handler's answer as a response.
	 *
	 * @param array{status: int, body: array<string, mixed>} $answer The answer.
	 *
	 * @return JSONResponse
	 */
	private function answer(array $answer): JSONResponse {
		return new JSONResponse($answer['body'], $answer['status']);
	}//end answer()

	/**
	 * The signed-in account's id, or an empty string (which no app answers).
	 *
	 * @return string
	 */
	private function userId(): string {
		$user = $this->session->getUser();
		if ($user === null) {
			return '';
		}

		return $user->getUID();
	}//end userId()

	/**
	 * The absolute URL of `/klantinteracties/api/v1`.
	 *
	 * @return string
	 */
	private function baseUrl(): string {
		$list = $this->urls->linkToRouteAbsolute(AppIdentity::APP_ID.'.customerInteractionsApi.customerContacts');

		return substr($list, 0, (strlen($list) - strlen('/klantcontacten')));
	}//end baseUrl()
}//end class

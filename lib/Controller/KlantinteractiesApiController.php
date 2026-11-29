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
use OCA\Integriq\Service\Klantinteracties\KlantcontactenEndpointHandler;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IURLGenerator;

/**
 * Serves the klantcontacten.
 *
 * @spec openspec/changes/klantcontacten-served/specs/vng-klantinteracties-adapter/spec.md#requirement-klantcontacten-are-served-from-the-apps-that-hold-contact-moments-req-005
 */
class KlantinteractiesApiController extends Controller {

	/**
	 * Constructor.
	 *
	 * @param IRequest                      $request  The request.
	 * @param IURLGenerator                 $urls     Builds the absolute URLs served here.
	 * @param KlantcontactenEndpointHandler $contacts The klantcontacten.
	 */
	public function __construct(
		IRequest $request,
		private readonly IURLGenerator $urls,
		private readonly KlantcontactenEndpointHandler $contacts,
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
	public function klantcontacten(): JSONResponse {
		$asked = $this->request->getParam('page', '1');
		$page  = 1;
		if (is_scalar($asked) === true) {
			$page = (int)$asked;
		}

		return $this->answer(answer: $this->contacts->index(baseUrl: $this->baseUrl(), page: $page));
	}//end klantcontacten()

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
	public function klantcontact(string $uuid): JSONResponse {
		return $this->answer(answer: $this->contacts->show(baseUrl: $this->baseUrl(), uuid: $uuid));
	}//end klantcontact()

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
	 * The absolute URL of `/klantinteracties/api/v1`.
	 *
	 * @return string
	 */
	private function baseUrl(): string {
		$list = $this->urls->linkToRouteAbsolute(AppIdentity::APP_ID.'.klantinteractiesApi.klantcontacten');

		return substr($list, 0, (strlen($list) - strlen('/klantcontacten')));
	}//end baseUrl()
}//end class

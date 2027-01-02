<?php

/**
 * Integriq PDOK Controller
 *
 * REST controller for the four PDOK Locatieserver proxy endpoints (suggest,
 * lookup, free-text, reverse). All endpoints require an authenticated NC
 * session; delegates to `PdokConnector` for caching, retry, breaker and
 * write-through.
 *
 * @category Controller
 * @package  OCA\Integriq\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git-id>
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use OCA\Integriq\Connectors\PdokConnectorInterface;
use OCA\Integriq\Service\ActionAuthServiceInterface;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * PDOK Locatieserver proxy controller.
 */
class PdokController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param string $appName App identifier ("integriq").
	 * @param IRequest $request Current request.
	 * @param PdokConnectorInterface $pdokConnector Connector providing PDOK access.
	 * @param IUserSession $userSession The user session.
	 * @param ActionAuthServiceInterface $actionAuth The action authorization service.
	 * @param IL10N $l The localization service.
	 */
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly PdokConnectorInterface $pdokConnector,
		private readonly IUserSession $userSession,
		private readonly ActionAuthServiceInterface $actionAuth,
		private readonly IL10N $l,
	) {
		parent::__construct(appName: $appName, request: $request);

	}//end __construct()

	/**
	 * Address autocomplete (PDOK Locatieserver `/suggest`).
	 *
	 * @param string $q Partial address text (min 1 char).
	 *
	 * @return JSONResponse Normalised suggestion documents or a 400 / 503 error envelope.
	 *
	 * @spec openspec/changes/archive/2026-05-31-add-pdok-adapter/tasks.md#OC-8
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function suggestAction(string $q = ''): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => $this->l->t('Not authenticated')], Http::STATUS_UNAUTHORIZED);
		}

		$this->actionAuth->requireAction(user: $user, action: 'pdok.suggest');

		if (trim($q) === '') {
			return $this->missingQuery();
		}

		return new JSONResponse($this->pdokConnector->suggest($q));
	}//end suggestAction()

	/**
	 * Look up a PDOK document by id.
	 *
	 * @param string $id PDOK identifier.
	 *
	 * @return JSONResponse Normalised lookup payload, or 400 / 404 / 503.
	 *
	 * @spec openspec/changes/archive/2026-05-31-add-pdok-adapter/tasks.md#OC-8
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function lookupAction(string $id = ''): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => $this->l->t('Not authenticated')], Http::STATUS_UNAUTHORIZED);
		}

		$this->actionAuth->requireAction(user: $user, action: 'pdok.lookup');

		if (trim($id) === '') {
			return $this->missingQuery();
		}

		$payload = $this->pdokConnector->lookup($id);
		return $this->singleAnswer(payload: $payload);
	}//end lookupAction()

	/**
	 * Free-text search.
	 *
	 * @param string $q Search query.
	 * @param int $rows Page size.
	 * @param int $start Page offset.
	 *
	 * @return JSONResponse Normalised results or 400 / 503.
	 *
	 * @spec openspec/changes/archive/2026-05-31-add-pdok-adapter/tasks.md#OC-8
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function freeAction(string $q = '', int $rows = 10, int $start = 0): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => $this->l->t('Not authenticated')], Http::STATUS_UNAUTHORIZED);
		}

		$this->actionAuth->requireAction(user: $user, action: 'pdok.free');

		if (trim($q) === '') {
			return $this->missingQuery();
		}

		return new JSONResponse($this->pdokConnector->free($q, $rows, $start));
	}//end freeAction()

	/**
	 * Reverse geocode coordinates.
	 *
	 * @param float|null $lat Latitude (WGS84).
	 * @param float|null $lng Longitude (WGS84).
	 *
	 * @return JSONResponse Normalised address or 400 / 503.
	 *
	 * @spec openspec/changes/archive/2026-05-31-add-pdok-adapter/tasks.md#OC-8
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function reverseAction(?float $lat = null, ?float $lng = null): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => $this->l->t('Not authenticated')], Http::STATUS_UNAUTHORIZED);
		}

		$this->actionAuth->requireAction(user: $user, action: 'pdok.reverse');

		if ($lat === null || $lng === null) {
			return new JSONResponse(
				['error' => 'missing_coordinates', 'message_key' => 'pdok.error.missing_coordinates'],
				Http::STATUS_BAD_REQUEST
			);
		}

		$payload = $this->pdokConnector->reverse($lat, $lng);
		return $this->singleAnswer(payload: $payload);
	}//end reverseAction()

	/**
	 * The 400 answer for a missing or blank query.
	 *
	 * @return JSONResponse
	 */
	private function missingQuery(): JSONResponse {
		return new JSONResponse(
			['error' => 'missing_query', 'message_key' => 'pdok.error.missing_query'],
			Http::STATUS_BAD_REQUEST
		);
	}//end missingQuery()

	/**
	 * The answer to a lookup that names one place: 503 when PDOK gave nothing
	 * and no stored copy, 404 when nothing was found, the payload otherwise;
	 * a stored copy given while PDOK was unreachable carries `X-Cache-Stale: true`.
	 *
	 * The connector marks an upstream failure (or an open circuit) with no
	 * cached copy as `stale: true` and no documents; an empty answer from a
	 * PDOK that did answer carries no `stale` flag and is a 404.
	 *
	 * @param array<string,mixed> $payload The normalised connector payload.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/pdok-adapter/spec.md#requirement-graceful-degradation
	 */
	private function singleAnswer(array $payload): JSONResponse {
		if ($payload['numFound'] === 0 && empty($payload['stale']) === false) {
			return new JSONResponse(['error' => 'pdok_unavailable', 'message_key' => 'pdok.unavailable'], Http::STATUS_SERVICE_UNAVAILABLE);
		}

		if ($payload['numFound'] === 0) {
			return new JSONResponse(
				['error' => 'not_found', 'message_key' => 'pdok.error.not_found'],
				Http::STATUS_NOT_FOUND
			);
		}

		return $this->flaggedWhenStale(payload: $payload);
	}//end singleAnswer()

	/**
	 * The payload as a 200, carrying `X-Cache-Stale: true` when it is a stored copy given while PDOK was unreachable.
	 *
	 * @param array<string,mixed> $payload The normalised connector payload.
	 *
	 * @return JSONResponse
	 */
	private function flaggedWhenStale(array $payload): JSONResponse {
		$response = new JSONResponse($payload);
		if (empty($payload['stale']) === false) {
			$response->addHeader(name: 'X-Cache-Stale', value: 'true');
		}

		return $response;
	}//end flaggedWhenStale()
}//end class

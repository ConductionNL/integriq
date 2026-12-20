<?php

/**
 * The VNG Objecten and Objecttypen APIs, over one token check.
 *
 * 🔴 EVERY ROUTE IS `#[PublicPage]` AND THAT IS THE POINT, not an oversight.
 * The standard's consumers are other suppliers' systems presenting
 * `Authorization: Token <key>`; they have no Nextcloud session, and the
 * requirement says so — "the request MUST NOT depend on a Nextcloud session".
 * So Nextcloud's own session guard is stood down and {@see ObjectenTokenService}
 * is the guard, resolved FIRST on every method, before any register is read.
 * A route here without that call is an unauthenticated read of a register.
 *
 * 🔴 AND CSRF IS OFF FOR THE SAME REASON. A server-to-server caller has no
 * CSRF token to send. That is safe only because the token check does not
 * depend on a cookie: a request authenticated by an `Authorization` header is
 * not a request a browser can be tricked into making on somebody's behalf.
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
 * @spec openspec/specs/objecten-api-facade/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use Closure;
use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Service\Objecten\ObjectEndpointHandlerInterface;
use OCA\Integriq\Service\Objecten\ObjectenTokenServiceInterface;
use OCA\Integriq\Service\Objecten\ObjecttypeEndpointHandlerInterface;
use OCA\Integriq\Service\Objecten\ObjectWriteHandlerInterface;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Serves both standards' read routes.
 *
 * @spec openspec/specs/objecten-api-facade/spec.md
 *
 * @SuppressWarnings(PHPMD.TooManyPublicMethods) Ten of the eleven are the VNG standard's own
 * routes. Splitting the controller to get under the threshold would put the one token check
 * in two places, which is the failure this class is arranged to prevent.
 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) refuse($objecttype, $writing) takes the flag
 * because a token carries read or read-and-write PER objecttype, so the same lookup answers
 * both questions. Two methods would be two chances to call the wrong one.
 */
class ObjectenApiController extends Controller {

	/**
	 * The path every route of this controller sits under.
	 *
	 * @var string
	 */
	private const API_PATH = '/api/v2';

	/**
	 * Constructor.
	 *
	 * @param IRequest                    $request The request.
	 * @param ObjectenTokenServiceInterface        $tokens  The one guard.
	 * @param ObjecttypeEndpointHandlerInterface   $types   The Objecttypen API.
	 * @param ObjectEndpointHandlerInterface       $objects The Objecten API read paths.
	 * @param ObjectWriteHandlerInterface          $writes  The Objecten API write paths.
	 */
	public function __construct(
		IRequest $request,
		private readonly ObjectenTokenServiceInterface $tokens,
		private readonly ObjecttypeEndpointHandlerInterface $types,
		private readonly ObjectEndpointHandlerInterface $objects,
		private readonly ObjectWriteHandlerInterface $writes,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * `GET /api/v2/objecttypes`.
	 *
	 * The list names no objecttype, so the token is checked for authentication
	 * only — and the list it returns is still every PUBLISHED objecttype, not
	 * every one this token may use. That is the standard's shape and the same
	 * enumeration property the 404/403 split has.
	 *
	 * @return JSONResponse The list.
	 *
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/objecten-api-facade/spec.md
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function objecttypes(): JSONResponse {
		$refusal = $this->refuse(objecttype: '');
		if ($refusal !== null) {
			return $refusal;
		}

		return $this->answer(answer: $this->types->index(baseUrl: $this->baseUrl()));
	}//end objecttypes()

	/**
	 * `GET /api/v2/objecttypes/{uuid}`.
	 *
	 * @param string $uuid The objecttype.
	 *
	 * @return JSONResponse The objecttype.
	 *
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/objecten-api-facade/spec.md
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function objecttype(string $uuid): JSONResponse {
		$refusal = $this->refuse(objecttype: $uuid);
		if ($refusal !== null) {
			return $refusal;
		}

		return $this->answer(answer: $this->types->show(uuid: $uuid, baseUrl: $this->baseUrl()));
	}//end objecttype()

	/**
	 * `GET /api/v2/objecttypes/{uuid}/versions/{version}`.
	 *
	 * @param string $uuid    The objecttype.
	 * @param string $version The version.
	 *
	 * @return JSONResponse The version.
	 *
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/objecten-api-facade/spec.md
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function objecttypeVersion(string $uuid, string $version): JSONResponse {
		$refusal = $this->refuse(objecttype: $uuid);
		if ($refusal !== null) {
			return $refusal;
		}

		return $this->answer(answer: $this->types->version(uuid: $uuid, version: $version, baseUrl: $this->baseUrl()));
	}//end objecttypeVersion()

	/**
	 * `GET /api/v2/objects`.
	 *
	 * @return JSONResponse The list.
	 *
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/objecten-api-facade/spec.md
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function objects(): JSONResponse {
		return $this->guarded(
			writing: false,
			call: fn (string $type, string $principal): array => $this->objects->index(
				query: $this->queryParameters(),
				baseUrl: $this->baseUrl(),
				principal: $principal
			)
		);
	}//end objects()

	/**
	 * `GET /api/v2/objects/{uuid}`.
	 *
	 * 🔑 THE TYPE IS A QUERY PARAMETER HERE, and required, because the token
	 * carries a permission PER OBJECTTYPE: without knowing which type the
	 * object is, the guard cannot be applied before the register is read — and
	 * reading first to find out is exactly the ordering the requirement
	 * forbids.
	 *
	 * @param string $uuid The object.
	 *
	 * @return JSONResponse The object.
	 *
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/objecten-api-facade/spec.md
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function object(string $uuid): JSONResponse {
		return $this->guarded(
			writing: false,
			call: fn (string $type, string $principal): array => $this->objects->show(
				type: $type,
				uuid: $uuid,
				baseUrl: $this->baseUrl(),
				principal: $principal
			)
		);
	}//end object()

	/**
	 * `POST /api/v2/objects/search`.
	 *
	 * @return JSONResponse The matches.
	 *
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/objecten-api-facade/spec.md
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function search(): JSONResponse {
		return $this->guarded(
			writing: false,
			call: fn (string $type, string $principal): array => $this->objects->search(
				type: $type,
				body: ['geometry' => (array)$this->request->getParam('geometry', [])],
				baseUrl: $this->baseUrl(),
				principal: $principal
			)
		);
	}//end search()

	/**
	 * `POST /api/v2/objects`.
	 *
	 * @return JSONResponse The created object.
	 *
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/objecten-api-facade/spec.md
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function createObject(): JSONResponse {
		return $this->guarded(
			writing: true,
			call: fn (string $type, string $principal): array => $this->writes->create(
				type: $type,
				body: ['record' => (array)$this->request->getParam('record', [])],
				principal: $principal,
				baseUrl: $this->baseUrl()
			)
		);
	}//end createObject()

	/**
	 * `PUT /api/v2/objects/{uuid}`.
	 *
	 * @param string $uuid The object.
	 *
	 * @return JSONResponse The replaced object.
	 *
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/objecten-api-facade/spec.md
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function replaceObject(string $uuid): JSONResponse {
		return $this->guarded(
			writing: true,
			call: fn (string $type, string $principal): array => $this->writes->replace(
				type: $type,
				uuid: $uuid,
				body: ['record' => (array)$this->request->getParam('record', [])],
				principal: $principal,
				baseUrl: $this->baseUrl()
			)
		);
	}//end replaceObject()

	/**
	 * `PATCH /api/v2/objects/{uuid}`.
	 *
	 * 🔴 IT READS THE CURRENT OBJECT FIRST, and that read happens AFTER the
	 * token check, not before it. A merge needs what is stored; fetching it to
	 * decide the merge before knowing whether the caller may touch the type
	 * would be the ordering the requirement forbids.
	 *
	 * @param string $uuid The object.
	 *
	 * @return JSONResponse The updated object.
	 *
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/objecten-api-facade/spec.md
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function updateObject(string $uuid): JSONResponse {
		return $this->guarded(
			writing: true,
			call: fn (string $type, string $principal): array => $this->mergeIntoCurrent(type: $type, uuid: $uuid, principal: $principal)
		);
	}//end updateObject()

	/**
	 * The partial update, merged into the stored object the principal can read.
	 *
	 * @param string $type      The objecttype.
	 * @param string $uuid      The object.
	 * @param string $principal The principal the read and the write run as.
	 *
	 * @return array The read's refusal, or the update's answer.
	 */
	private function mergeIntoCurrent(string $type, string $uuid, string $principal): array {
		$current = $this->objects->show(type: $type, uuid: $uuid, principal: $principal);
		if ($current['status'] !== 200) {
			return $current;
		}

		return $this->writes->update(
			type: $type,
			uuid: $uuid,
			body: ['record' => (array)$this->request->getParam('record', [])],
			current: (array)($current['body']['record']['data'] ?? []),
			principal: $principal,
			baseUrl: $this->baseUrl()
		);
	}//end mergeIntoCurrent()

	/**
	 * `DELETE /api/v2/objects/{uuid}`.
	 *
	 * The uuid is resolved under the objecttype the token was approved for,
	 * before the delete, for the same reason the replace and the partial update
	 * do it: the uuid comes from the caller and the token grants a permission
	 * per objecttype, so a uuid belonging to another type has to answer the
	 * read path's 404 rather than reach a delete that was never authorised for
	 * it. It also makes the two write shapes one shape — an endpoint that
	 * refuses differently from its siblings is the one somebody probes.
	 *
	 * @param string $uuid The object.
	 *
	 * @return JSONResponse Nothing, or a refusal.
	 *
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/objecten-api-facade/spec.md
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function deleteObject(string $uuid): JSONResponse {
		return $this->guarded(
			writing: true,
			call: fn (string $type, string $principal): array => $this->deleteReadable(type: $type, uuid: $uuid, principal: $principal)
		);
	}//end deleteObject()

	/**
	 * The delete, of an object the principal can read under this objecttype.
	 *
	 * @param string $type      The objecttype.
	 * @param string $uuid      The object.
	 * @param string $principal The principal the read and the delete run as.
	 *
	 * @return array The read's refusal, or the delete's answer.
	 */
	private function deleteReadable(string $type, string $uuid, string $principal): array {
		$current = $this->objects->show(type: $type, uuid: $uuid, principal: $principal);
		if ($current['status'] !== 200) {
			return $current;
		}

		return $this->writes->delete(type: $type, uuid: $uuid, principal: $principal);
	}//end deleteReadable()

	/**
	 * Answers a call for the request's objecttype, once the token check lets it through.
	 *
	 * The check runs before the call reads a register; the call gets the
	 * objecttype and the principal it runs as.
	 *
	 * @param bool    $writing Whether the request writes.
	 * @param Closure $call    fn (string $type, string $principal): array, the answer.
	 *
	 * @return JSONResponse The answer, or the refusal.
	 */
	private function guarded(bool $writing, Closure $call): JSONResponse {
		$type = $this->typeParam();

		$refusal = $this->refuse(objecttype: $type, writing: $writing);
		if ($refusal !== null) {
			return $refusal;
		}

		return $this->answer(answer: $call($type, $this->principalFor(objecttype: $type, writing: $writing)));
	}//end guarded()

	/**
	 * The principal this token's writes are attributed to.
	 *
	 * A read runs as the principal too (design D3), so OpenRegister's RBAC and
	 * multitenancy still decide what the token's holder sees.
	 *
	 * @param string $objecttype The objecttype, so the verdict is the same one.
	 * @param bool   $writing    Whether the request writes.
	 *
	 * @return string The principal.
	 */
	private function principalFor(string $objecttype, bool $writing = true): string {
		$verdict = $this->tokens->verdictFor(
			authorization: $this->request->getHeader('Authorization'),
			objecttype: $objecttype,
			writing: $writing
		);

		return (string)$verdict['principal'];
	}//end principalFor()

	/**
	 * The token check, run before anything reads a register.
	 *
	 * @param string $objecttype The objecttype, empty when the route names none.
	 * @param bool   $writing    Whether the request writes.
	 *
	 * @return JSONResponse|null A refusal, or null when the caller may proceed.
	 */
	private function refuse(string $objecttype, bool $writing = false): ?JSONResponse {
		$verdict = $this->tokens->verdictFor(
			authorization: $this->request->getHeader('Authorization'),
			objecttype: $objecttype,
			writing: $writing
		);

		if ($verdict['verdict'] === ObjectenTokenServiceInterface::ALLOWED) {
			return null;
		}

		// The verdict word is NOT returned. It distinguishes "no token" from
		// "unknown token", which is a fact about somebody else's key, and the
		// status already says everything the caller may act on.
		return new JSONResponse(
			[
				'type' => 'about:blank',
				'title' => 'Refused',
				'status' => $verdict['status'],
				'detail' => $this->detailFor(verdict: (string)$verdict['verdict']),
			],
			$verdict['status']
		);
	}//end refuse()

	/**
	 * The sentence a refused caller reads.
	 *
	 * @param string $verdict The verdict.
	 *
	 * @return string The detail.
	 */
	private function detailFor(string $verdict): string {
		return match ($verdict) {
			ObjectenTokenServiceInterface::NO_CREDENTIAL,
			ObjectenTokenServiceInterface::UNKNOWN_CREDENTIAL => 'This API is reached with an "Authorization: Token <key>" header.',
			ObjectenTokenServiceInterface::UNKNOWN_OBJECTTYPE => 'No such objecttype is published here.',
			ObjectenTokenServiceInterface::REFUSED_OBJECTTYPE => 'This token does not carry a permission for that objecttype.',
			ObjectenTokenServiceInterface::READ_ONLY => 'This token may read that objecttype but not write it.',
			default => 'Refused.',
		};
	}//end detailFor()

	/**
	 * One handler answer as a response.
	 *
	 * @param array{status: int, body: array<string, mixed>} $answer The answer.
	 *
	 * @return JSONResponse The response.
	 */
	private function answer(array $answer): JSONResponse {
		return new JSONResponse($answer['body'], $answer['status']);
	}//end answer()

	/**
	 * The query parameters a list route reads.
	 *
	 * @return array<string, mixed> The parameters.
	 */
	private function queryParameters(): array {
		$parameters = [];
		foreach (['type', 'data_attrs', 'date', 'registrationDate', 'ordering', 'page', 'pageSize'] as $name) {
			$value = $this->request->getParam($name, null);
			if ($value !== null) {
				$parameters[$name] = $value;
			}
		}

		if (array_key_exists('type', $parameters) === true) {
			$parameters['type'] = $this->typeParam();
		}

		return $parameters;
	}//end queryParameters()

	/**
	 * The objecttype uuid the request names, from a bare uuid or the standard's objecttype URL.
	 *
	 * Resolved once, here, so the token check, the permission lookup and the
	 * register read all see the same uuid: a URL that reached only one of them
	 * would be refused by the token check for a type the token does name.
	 *
	 * @return string The uuid.
	 */
	private function typeParam(): string {
		return $this->tokens->objecttypeFrom(reference: (string)$this->request->getParam('type', ''));
	}//end typeParam()

	/**
	 * The base a returned `url` is built from: the absolute `/api/v2` URL.
	 *
	 * The server host alone gave `localhost:8080/objects/<uuid>`, with no
	 * scheme and no route, which a counterparty cannot follow.
	 *
	 * @return string The base, without a trailing slash.
	 *
	 * @spec openspec/specs/objecten-api-facade/spec.md
	 */
	private function baseUrl(): string {
		// Every route of this controller sits under `/api/v2`; the request's own
		// path up to it carries the web root and `index.php` as the client used them.
		$uri = (string)$this->request->getRequestUri();
		$at = strpos($uri, self::API_PATH);
		$path = '';
		if ($at !== false) {
			$path = substr($uri, 0, ($at + strlen(self::API_PATH)));
		}

		return $this->request->getServerProtocol() . '://' . $this->request->getServerHost() . $path;
	}//end baseUrl()
}//end class

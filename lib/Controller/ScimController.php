<?php

/**
 * Integriq ScimController.
 *
 * The SCIM 2.0 endpoint an identity system calls to create, change and
 * deactivate accounts. It authenticates on its own credential rather than on a
 * Nextcloud session, so `#[PublicPage]` and `#[NoCSRFRequired]` are present and
 * the credential check IS the auth body of every route here, exactly as it is
 * for the inbound webhook endpoints. The check runs BEFORE any account is read,
 * and a rejection is logged.
 *
 * The credential is the app's existing consumer-backed API key store, resolved
 * by `OpenRegisterCredentialBridge::authorizeApiKey()` (OpenRegister's check). No new secret is introduced and
 * none is written into this package.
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
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use OCA\Integriq\Directory\ScimProtocol;
use OCA\Integriq\Directory\ScimProvisioningServiceInterface;
use OCA\Integriq\Exception\AuthenticationException;
use OCA\Integriq\Exception\DirectorySyncRefusalException;
use OCA\Integriq\Service\Consumer\ConsumerPrivilegeGate;
use OCA\Integriq\Service\Consumer\OpenRegisterCredentialBridgeInterface;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * SCIM 2.0 `Users` and `Groups`, gated by its own credential.
 *
 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
 */
class ScimController extends Controller {

	/**
	 * The SCIM 2.0 list-response schema urn.
	 *
	 * @var string
	 */
	private const LIST_SCHEMA = 'urn:ietf:params:scim:api:messages:2.0:ListResponse';

	/**
	 * The SCIM 2.0 error schema urn.
	 *
	 * @var string
	 */
	private const ERROR_SCHEMA = 'urn:ietf:params:scim:api:messages:2.0:Error';

	/**
	 * The consumer this request was answered as, resolved by authorize().
	 *
	 * Request-scoped: the controller is constructed per request, so this never
	 * carries an identity from one call into the next. Set by authorize(), which
	 * carries the REQ-DS-007 reference.
	 *
	 * @var string|null The consumer's uuid.
	 */
	private ?string $callingConsumer = null;

	/**
	 * The SCIM discovery documents and the request-query reader.
	 *
	 * @var ScimProtocol
	 */
	private readonly ScimProtocol $protocol;

	/**
	 * Constructor.
	 *
	 * @param string $appName The app id.
	 * @param IRequest $request The request.
	 * @param ScimProvisioningServiceInterface $provisioningService Applies the SCIM call.
	 * @param OpenRegisterCredentialBridgeInterface $authorizationService The existing inbound credential check.
	 * @param LoggerInterface $logger Logger for rejections.
	 * @param ConsumerPrivilegeGate $privilegeGate Requires the `scim` scope or an admin-acting consumer.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly ScimProvisioningServiceInterface $provisioningService,
		private readonly OpenRegisterCredentialBridgeInterface $authorizationService,
		private readonly LoggerInterface $logger,
		private readonly ConsumerPrivilegeGate $privilegeGate,
	) {
		parent::__construct(appName: $appName, request: $request);
		$this->protocol = new ScimProtocol(request: $request);

	}//end __construct()

	/**
	 * List SCIM users.
	 *
	 * @return JSONResponse A SCIM ListResponse, or 401 before anything is read.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function listUsers(): JSONResponse {
		$rejected = $this->authorize();
		if ($rejected !== null) {
			return $rejected;
		}

		$filter = $this->protocol->query()->filterValue(attribute: 'userName');
		$startIndex = $this->protocol->query()->requestedStartIndex();
		$count = $this->protocol->query()->requestedCount();
		if ($count === null) {
			return $this->invalidCount();
		}

		$resources = $this->provisioningService->listUsers(
			filterUserName: $filter,
			limit: $count,
			offset: ($startIndex - 1)
		);

		return $this->listResponse(
			resources: $resources,
			total: $this->provisioningService->countUsers(filterUserName: $filter),
			startIndex: $startIndex
		);

	}//end listUsers()

	/**
	 * Read one SCIM user.
	 *
	 * @param string $id The Nextcloud account id.
	 *
	 * @return JSONResponse The SCIM user resource, 404, or 401 before anything is read.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function getUser(string $id): JSONResponse {
		$rejected = $this->authorize();
		if ($rejected !== null) {
			return $rejected;
		}

		$resource = $this->provisioningService->getUser(userId: $id);
		if ($resource === null) {
			return $this->scimError(status: Http::STATUS_NOT_FOUND, detail: 'Resource not found');
		}

		return new JSONResponse($resource);

	}//end getUser()

	/**
	 * Create a SCIM user.
	 *
	 * @return JSONResponse The created SCIM user resource, or 401 before anything is read.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function createUser(): JSONResponse {
		$rejected = $this->authorize();
		if ($rejected !== null) {
			return $rejected;
		}

		try {
			$resource = $this->provisioningService->upsertUser(
				resource: $this->request->getParams(),
				consumerLabel: $this->consumerLabel()
			);
		} catch (DirectorySyncRefusalException $refusal) {
			return $this->refusedUserWrite(refusal: $refusal);
		}

		return new JSONResponse($resource, Http::STATUS_CREATED);

	}//end createUser()

	/**
	 * Replace or patch a SCIM user, including a deactivation.
	 *
	 * @param string $id The Nextcloud account id.
	 *
	 * @return JSONResponse The SCIM user resource, or 401 before anything is read.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function updateUser(string $id): JSONResponse {
		$rejected = $this->authorize();
		if ($rejected !== null) {
			return $rejected;
		}

		$body = $this->request->getParams();
		$resource = array_merge($this->protocol->query()->normalisePatch(body: $body), ['userName' => $id]);

		try {
			$updated = $this->provisioningService->upsertUser(
				resource: $resource,
				consumerLabel: $this->consumerLabel()
			);
		} catch (DirectorySyncRefusalException $refusal) {
			return $this->refusedUserWrite(refusal: $refusal);
		}

		return new JSONResponse($updated);

	}//end updateUser()

	/**
	 * Deprovision a SCIM user: disable the account, never delete it.
	 *
	 * @param string $id The Nextcloud account id.
	 *
	 * @return JSONResponse What the account still holds, or 401 before anything is read.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function deleteUser(string $id): JSONResponse {
		$rejected = $this->authorize();
		if ($rejected !== null) {
			return $rejected;
		}

		try {
			$openWork = $this->provisioningService->deactivateUser(
				userId: $id,
				consumerLabel: $this->consumerLabel()
			);
		} catch (DirectorySyncRefusalException $refusal) {
			return $this->refusedUserWrite(refusal: $refusal);
		}


		// 200 with the open-work report rather than 204: a deprovision that
		// leaves a live case list behind is exactly what the caller needs told.
		return new JSONResponse(['active' => false, 'openWork' => $openWork]);

	}//end deleteUser()

	/**
	 * List SCIM groups.
	 *
	 * @return JSONResponse A SCIM ListResponse, or 401 before anything is read.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function listGroups(): JSONResponse {
		$rejected = $this->authorize();
		if ($rejected !== null) {
			return $rejected;
		}

		$filter = $this->protocol->query()->filterValue(attribute: 'displayName');
		$startIndex = $this->protocol->query()->requestedStartIndex();
		$count = $this->protocol->query()->requestedCount();
		if ($count === null) {
			return $this->invalidCount();
		}

		$resources = $this->provisioningService->listGroups(
			filterDisplayName: $filter,
			limit: $count,
			offset: ($startIndex - 1)
		);

		return $this->listResponse(
			resources: $resources,
			total: $this->provisioningService->countGroups(filterDisplayName: $filter),
			startIndex: $startIndex
		);

	}//end listGroups()

	/**
	 * What this SCIM server supports (RFC 7644 §4, RFC 7643 §5; #2116).
	 *
	 * Answered to an authorized consumer only, like every other SCIM route.
	 *
	 * @return JSONResponse The ServiceProviderConfig, or 401 before anything is read.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function serviceProviderConfig(): JSONResponse {
		$rejected = $this->authorize();
		if ($rejected !== null) {
			return $rejected;
		}

		return new JSONResponse($this->protocol->discovery()->serviceProviderConfig(maxResults: $this->protocol->maxResults()));

	}//end serviceProviderConfig()

	/**
	 * The resource types this server serves (RFC 7644 §4, RFC 7643 §6; #2116).
	 *
	 * @return JSONResponse A ListResponse of ResourceTypes, or 401 before anything is read.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function resourceTypes(): JSONResponse {
		$rejected = $this->authorize();
		if ($rejected !== null) {
			return $rejected;
		}

		return $this->discoveryList(resources: $this->protocol->discovery()->resourceTypes());

	}//end resourceTypes()

	/**
	 * The attributes of the resources this server serves (RFC 7644 §4, RFC 7643 §7; #2116).
	 *
	 * @return JSONResponse A ListResponse of Schemas, or 401 before anything is read.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function schemas(): JSONResponse {
		$rejected = $this->authorize();
		if ($rejected !== null) {
			return $rejected;
		}

		return $this->discoveryList(resources: $this->protocol->discovery()->schemas());

	}//end schemas()

	/**
	 * A discovery list as a ListResponse holding every entry.
	 *
	 * @param array<int,array<string,mixed>> $resources The entries.
	 *
	 * @return JSONResponse The ListResponse.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	private function discoveryList(array $resources): JSONResponse {
		return new JSONResponse(
			[
				'schemas' => [self::LIST_SCHEMA],
				'totalResults' => count($resources),
				'itemsPerPage' => count($resources),
				'startIndex' => 1,
				'Resources' => $resources,
			]
		);

	}//end discoveryList()

	/**
	 * Set one SCIM group's membership.
	 *
	 * @param string $id The Nextcloud group id.
	 *
	 * @return JSONResponse The group resource, 404, or 401 before anything is read.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonRateLimit(limit: 600, period: 60)]
	public function updateGroup(string $id): JSONResponse {
		$rejected = $this->authorize();
		if ($rejected !== null) {
			return $rejected;
		}

		$members = (array)($this->request->getParam('members', []));

		try {
			$written = $this->provisioningService->setGroupMembers(
				groupId: $id,
				members: $members,
				consumerLabel: $this->consumerLabel()
			);
		} catch (DirectorySyncRefusalException $refusal) {
			// The message names what was refused, for the operator reading the log.
			// The body carries only what the refusal itself decided is safe to tell
			// a caller — see ScimProvisioningService::REFUSAL_DETAIL_*.
			$this->logger->warning(
				'[Scim] refused a group write for consumer ' . $this->consumerLabel() . ': ' . $refusal->getMessage()
			);

			return $this->scimError(
				status: Http::STATUS_FORBIDDEN,
				detail: (string)($refusal->getContext()['detail'] ?? 'This group cannot be managed over SCIM.')
			);
		}

		if ($written === false) {
			return $this->scimError(status: Http::STATUS_NOT_FOUND, detail: 'Resource not found');
		}

		$resources = $this->provisioningService->listGroups(filterDisplayName: $id);

		return new JSONResponse(($resources[0] ?? []));

	}//end updateGroup()

	/**
	 * Check the SCIM credential, answering 401 when it does not hold and 403
	 * when the consumer may not use SCIM.
	 *
	 * @return JSONResponse|null The rejection, or null when the call is authorised.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	private function authorize(): ?JSONResponse {
		$header = (string)$this->request->getHeader('Authorization');
		$presented = trim(preg_replace('/^Bearer\s+/i', '', $header) ?? '');

		if ($presented === '') {
			$this->logger->warning('[Scim] rejected a call with no credential');

			return $this->scimError(status: Http::STATUS_UNAUTHORIZED, detail: 'Unauthorized');
		}

		try {
			$this->authorizationService->authorizeApiKey(header: $presented, keys: []);
		} catch (AuthenticationException) {
			// Undifferentiated body: never say which check failed.
			$this->logger->warning('[Scim] rejected a call with an invalid credential');

			return $this->scimError(status: Http::STATUS_UNAUTHORIZED, detail: 'Unauthorized');
		}

		// REQ-DS-007: a SCIM call is answered as a NAMED consumer. Authentication
		// alone is not enough, because a call nobody can be held to is a call an
		// operator cannot investigate afterwards. `keys: []` above means the
		// rule-inline branch never matches, so a successful authorisation always
		// leaves a resolved consumer behind — the guard is a fail-closed backstop
		// against that invariant changing, not a path expected to be taken.
		$consumer = $this->authorizationService->getResolvedConsumer();
		if ($consumer === null) {
			$this->logger->warning('[Scim] rejected a call that authenticated without naming a consumer');

			return $this->scimError(status: Http::STATUS_UNAUTHORIZED, detail: 'Unauthorized');
		}

		// Any consumer key used to be enough. SCIM creates, lists, disables and
		// re-addresses accounts, so the consumer must be inside its own source
		// allow-list and hold the `scim` scope or act as an admin.
		if ($this->privilegeGate->mayUse(consumer: $consumer, scope: ConsumerPrivilegeGate::SCOPE_SCIM, request: $this->request) === false) {
			return $this->scimError(status: Http::STATUS_FORBIDDEN, detail: 'Forbidden');
		}

		$this->callingConsumer = (string)$consumer->getUuid();

		return null;

	}//end authorize()

	/**
	 * The consumer this call was answered as, for a log line.
	 *
	 * Never returned to the caller — attribution belongs in the log, where an
	 * operator can read it, and not in a response an attacker can probe.
	 *
	 * @return string The consumer's uuid, or `unknown` before authorize() has run.
	 *
	 * @spec openspec/changes/harden-scim-consumer-authorization/specs/directory-sync/spec.md#requirement-a-scim-call-is-answered-as-a-named-consumer-req-ds-007
	 */
	private function consumerLabel(): string {
		if ($this->callingConsumer === null) {
			return 'unknown';
		}

		return $this->callingConsumer;

	}//end consumerLabel()

	/**
	 * The 403 answer to a refused user write, logged.
	 *
	 * Same shape as the group route: the log names what was refused, the body
	 * carries only what the refusal decided is safe to tell a caller.
	 *
	 * @param DirectorySyncRefusalException $refusal The refusal.
	 *
	 * @return JSONResponse
	 */
	private function refusedUserWrite(DirectorySyncRefusalException $refusal): JSONResponse {
		$this->logger->warning(
			'[Scim] refused a user write for consumer ' . $this->consumerLabel() . ': ' . $refusal->getMessage()
		);

		return $this->scimError(
			status: Http::STATUS_FORBIDDEN,
			detail: (string)($refusal->getContext()['detail'] ?? 'This account cannot be managed over SCIM.')
		);

	}//end refusedUserWrite()

	/**
	 * Wrap one page of resources in a SCIM ListResponse.
	 *
	 * `totalResults` is every match of the query, not the page (RFC 7644
	 * Table 7), so `count=0` answers how many match and a client paging with
	 * `startIndex` knows when to stop (#2116).
	 *
	 * @param array<int,array<string,mixed>> $resources  The page.
	 * @param integer                        $total      How many resources match the query.
	 * @param integer                        $startIndex The 1-based index of the page's first resource.
	 *
	 * @return JSONResponse The ListResponse.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	private function listResponse(array $resources, int $total, int $startIndex): JSONResponse {
		return new JSONResponse(
			[
				'schemas' => [self::LIST_SCHEMA],
				'totalResults' => max($total, (($startIndex - 1) + count($resources))),
				'itemsPerPage' => count($resources),
				'startIndex' => $startIndex,
				'Resources' => array_map(fn (array $resource): array => $this->protocol->query()->selectAttributes(resource: $resource), $resources),
			]
		);

	}//end listResponse()

	/**
	 * The 400 a list route answers for a `count` that is no number (RFC 7644 §3.12).
	 *
	 * @return JSONResponse The SCIM error with scimType invalidValue.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	private function invalidCount(): JSONResponse {
		$response = $this->scimError(status: Http::STATUS_BAD_REQUEST, detail: 'count must be a number.');
		$response->setData(array_merge($response->getData(), ['scimType' => 'invalidValue']));

		return $response;

	}//end invalidCount()

	/**
	 * A SCIM error response.
	 *
	 * @param integer $status The HTTP status.
	 * @param string $detail The undifferentiated detail.
	 *
	 * @return JSONResponse The error.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	private function scimError(int $status, string $detail): JSONResponse {
		return new JSONResponse(
			['schemas' => [self::ERROR_SCHEMA], 'status' => (string)$status, 'detail' => $detail],
			$status
		);

	}//end scimError()
}//end class

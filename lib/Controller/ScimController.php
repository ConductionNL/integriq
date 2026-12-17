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

use OCA\Integriq\Directory\ScimDiscovery;
use OCA\Integriq\Directory\ScimProvisioningServiceInterface;
use OCA\Integriq\Exception\AuthenticationException;
use OCA\Integriq\Exception\DirectorySyncRefusalException;
use OCA\Integriq\Service\Consumer\ConsumerPrivilegeGate;
use OCA\Integriq\Service\Consumer\OpenRegisterCredentialBridgeInterface;
use OCA\OpenRegister\Db\ObjectEntity;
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
	 * The page size used when the caller names none, or names one we cannot read.
	 *
	 * @var integer
	 */
	private const DEFAULT_PAGE_SIZE = 100;

	/**
	 * The consumer this request was answered as, resolved by authorize().
	 *
	 * Request-scoped: the controller is constructed per request, so this never
	 * carries an identity from one call into the next. Set by authorize(), which
	 * carries the REQ-DS-007 reference.
	 *
	 * @var ObjectEntity|null
	 */
	private ?ObjectEntity $callingConsumer = null;

	/**
	 * The SCIM discovery documents (RFC 7644 §4).
	 *
	 * @var ScimDiscovery
	 */
	private readonly ScimDiscovery $discovery;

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
		$this->discovery = new ScimDiscovery();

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

		$filter = $this->filterValue(attribute: 'userName');
		$startIndex = $this->requestedStartIndex();
		$count = $this->requestedCount();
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
		$resource = array_merge($this->normalisePatch(body: $body), ['userName' => $id]);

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

		$filter = $this->filterValue(attribute: 'displayName');
		$startIndex = $this->requestedStartIndex();
		$count = $this->requestedCount();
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

		return new JSONResponse($this->discovery->serviceProviderConfig(maxResults: ScimDiscovery::MAX_RESULTS));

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

		return $this->discoveryList(resources: $this->discovery->resourceTypes());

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

		return $this->discoveryList(resources: $this->discovery->schemas());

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

		$this->callingConsumer = $consumer;

		return null;

	}//end authorize()

	/**
	 * The caller's `count`, validated rather than silently coerced.
	 *
	 * `(int)$request->getParam('count', 100)` looked safe and was not. NC's
	 * `getParam()` returns the default only when the key is ABSENT, so
	 * `?count=` present-but-empty yields `''`, and PHP maps `''`, `'abc'`,
	 * `'undefined'` and `'null'` all to `0`. Once the page-size clamp moved above
	 * the exact-filter branch, that `0` began short-circuiting the lookup an
	 * identity system runs before deciding whether to create an account — so a
	 * client emitting a blank or malformed `count` was told the account does not
	 * exist and would create a duplicate, with nothing logged and nothing thrown
	 * (integriq#2104 review 5276350047).
	 *
	 * An absent or blank value takes the default; any other non-numeric value
	 * answers null, which the list routes refuse with 400 `invalidValue` (#2116).
	 * `count=0` and `count=-1` stay deliberate caller choices, which RFC 7644
	 * §3.4.2.4 defines: a negative value SHALL be read as 0, and 0 returns no
	 * resources.
	 *
	 * Shared by both list routes so the pair cannot drift apart.
	 *
	 * @return integer|null The requested page size, the default when none was given, or null when unreadable.
	 *
	 * @spec openspec/changes/harden-scim-consumer-authorization/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	private function requestedCount(): ?int {
		$raw = $this->request->getParam('count');
		if ($raw === null || (is_string($raw) === true && trim($raw) === '')) {
			return self::DEFAULT_PAGE_SIZE;
		}

		// A value that is there and is no number is refused (RFC 7644 §3.12
		// invalidValue, #2116), so a client learns its request was malformed
		// instead of silently getting the default page.
		if (is_numeric($raw) === false) {
			return null;
		}

		return (int)$raw;

	}//end requestedCount()

	/**
	 * One resource cut to the caller's `attributes` or `excludedAttributes` (RFC 7644 §3.4.2.5, #2116).
	 *
	 * `attributes` keeps only the named attributes, `excludedAttributes` drops
	 * the named ones; `attributes` wins when both are sent. `id` and `schemas`
	 * are always returned. Names match case-insensitively, and a sub-attribute
	 * (`emails.value`) keeps or drops its whole top-level attribute.
	 *
	 * @param array<string,mixed> $resource The resource.
	 *
	 * @return array<string,mixed> The resource with only the selected attributes.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	private function selectAttributes(array $resource): array {
		$keep = $this->attributeList(param: 'attributes');
		$drop = $this->attributeList(param: 'excludedAttributes');
		if ($keep === [] && $drop === []) {
			return $resource;
		}

		$selected = [];
		foreach ($resource as $name => $value) {
			$key = strtolower((string)$name);
			if (in_array($key, ['id', 'schemas'], true) === true) {
				$selected[$name] = $value;
				continue;
			}

			if ($keep !== []) {
				if (in_array($key, $keep, true) === true) {
					$selected[$name] = $value;
				}

				continue;
			}

			if (in_array($key, $drop, true) === false) {
				$selected[$name] = $value;
			}
		}//end foreach

		return $selected;

	}//end selectAttributes()

	/**
	 * A comma-separated attribute list parameter as lower-case top-level names.
	 *
	 * @param string $param The request parameter.
	 *
	 * @return string[] The names, empty when the parameter is absent or blank.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	private function attributeList(string $param): array {
		$raw = $this->request->getParam($param);
		if (is_string($raw) === false || trim($raw) === '') {
			return [];
		}

		$names = [];
		foreach (explode(',', $raw) as $name) {
			$name = strtolower(trim($name));
			// A URN-qualified name ends in its attribute; a sub-attribute keeps its parent.
			$name = substr($name, (int)strrpos(':'.$name, ':'));
			$name = explode('.', $name)[0];
			if ($name !== '') {
				$names[] = $name;
			}
		}

		return array_values(array_unique($names));

	}//end attributeList()

	/**
	 * The caller's 1-based `startIndex` (RFC 7644 §3.4.2.4): a value below 1, or
	 * none that reads as a number, is read as 1.
	 *
	 * @return integer The start index, at least 1.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	private function requestedStartIndex(): int {
		$raw = $this->request->getParam('startIndex');
		if (is_numeric($raw) === false) {
			return 1;
		}

		return max(1, (int)$raw);

	}//end requestedStartIndex()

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

		return (string)$this->callingConsumer->getUuid();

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
	 * Read an exact-match value out of a SCIM `filter` query parameter.
	 *
	 * Only the `eq` form is honoured, which is the one an identity system uses
	 * to look an account up before deciding to create it.
	 *
	 * @param string $attribute The SCIM attribute name.
	 *
	 * @return string The value, or the empty string when the filter does not name it.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	private function filterValue(string $attribute): string {
		$filter = (string)$this->request->getParam('filter', '');
		if ($filter === '') {
			return '';
		}

		$pattern = '/^' . preg_quote($attribute, '/') . '\s+eq\s+"([^"]*)"$/i';
		if (preg_match($pattern, trim($filter), $matches) === 1) {
			return $matches[1];
		}

		return '';

	}//end filterValue()

	/**
	 * Flatten a SCIM PATCH body into the resource shape upsertUser reads.
	 *
	 * @param array<string,mixed> $body The request body.
	 *
	 * @return array<string,mixed> The resource fields the patch sets.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	private function normalisePatch(array $body): array {
		$operations = ($body['Operations'] ?? $body['operations'] ?? null);
		if (is_array($operations) === false) {
			return $body;
		}

		$resource = [];
		foreach ($operations as $operation) {
			if (is_array($operation) === false) {
				continue;
			}

			$path = (string)($operation['path'] ?? '');
			$value = ($operation['value'] ?? null);

			if ($path === '' && is_array($value) === true) {
				$resource = array_merge($resource, $value);
				continue;
			}

			if ($path !== '') {
				$resource[$path] = $value;
			}
		}

		return $resource;

	}//end normalisePatch()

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
				'Resources' => array_map(fn (array $resource): array => $this->selectAttributes(resource: $resource), $resources),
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

<?php

/**
 * HTTP surface for registry-backed property sources.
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
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use OCA\Integriq\PropertySource\Exception\MissingSourceConfigurationException;
use OCA\Integriq\PropertySource\Exception\UnknownPropertySourceException;
use OCA\Integriq\PropertySource\ListResyncServiceInterface;
use OCA\Integriq\PropertySource\PropertySourceRegistryInterface;
use OCA\Integriq\PropertySource\PropertySourceResolverInterface;
use OCA\Integriq\Service\ActionAuthServiceInterface;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Log\Audit\CriticalActionPerformedEvent;

/**
 * openregister resolves a declared property source through this surface, and
 * an administration screen resyncs a list-shaped one through it.
 *
 * @spec openspec/specs/registry-field-source/spec.md#requirement-a-property-source-is-resolved-through-one-provider-contract-req-rfs-001
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) -- the audit-log event and its dispatcher (#2125) sit beside the gate they record
 */
class PropertySourceController extends Controller {
	/**
	 * The ADR-023 action a resync is gated on.
	 */
	public const RESYNC_ACTION = 'propertySource.resync';

	/**
	 * Prefix of the ADR-023 action a query is gated on, completed with the provider id.
	 */
	public const QUERY_ACTION_PREFIX = 'propertySource.query.';

	/**
	 * Providers exempt from the query gate, because what they return is public.
	 *
	 * The list is an EXEMPTION list, not a sensitive list, and deliberately so.
	 * A gate keyed on "which providers are sensitive" ships a new personal-data
	 * provider OPEN whenever someone forgets to add it — which is how
	 * `suggest()` came to hand out a BSN to any signed-in account
	 * (integriq#1983 review 5278999788). Keyed this way a new provider is gated
	 * until someone consciously declares it public, so what a maintainer has to
	 * remember fails in the safe direction.
	 *
	 * `bag` is the Dutch address register and `kvk` the company register. Both
	 * are open registries, and an applicant filling in a form needs them — that
	 * is the scenario `suggest()` exists for. Gating them would put an address
	 * lookup behind an administrator, which is not what this gate is for.
	 */
	public const PUBLIC_PROVIDERS = ['bag', 'kvk'];

	/**
	 * Constructor.
	 *
	 * @param string $appName App id.
	 * @param IRequest $request The request.
	 * @param PropertySourceRegistryInterface $registry Registry of bindings.
	 * @param PropertySourceResolverInterface $resolver The resolver.
	 * @param ListResyncServiceInterface $listResync On-demand resync for list-shaped providers.
	 * @param ActionAuthServiceInterface $actionAuth ADR-023 action gate.
	 * @param IUserSession $userSession The current session.
	 * @param IEventDispatcher|null $dispatcher Carries the access record of each query to the audit log.
	 */
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly PropertySourceRegistryInterface $registry,
		private readonly PropertySourceResolverInterface $resolver,
		private readonly ListResyncServiceInterface $listResync,
		private readonly ActionAuthServiceInterface $actionAuth,
		private readonly IUserSession $userSession,
		private readonly ?IEventDispatcher $dispatcher=null,
	) {
		parent::__construct(appName: $appName, request: $request);
	}//end __construct()

	/**
	 * Every registered provider and what it says about itself.
	 *
	 * @return JSONResponse The provider inventory.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/registry-field-source/spec.md#scenario-describe-says-what-the-provider-keys-on
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): JSONResponse {
		return new JSONResponse(['results' => $this->registry->describeAll()]);
	}//end index()

	/**
	 * Type-ahead while a field is being filled in.
	 *
	 * A suggestion is not an answer: every entry is marked `authoritative`
	 * false, and must be resolved by its identifier before it is stored.
	 *
	 * @param string $provider Provider id the property declares.
	 * @param string $q Partial query.
	 *
	 * @return JSONResponse Suggestions, or a 404 naming an unknown provider.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/registry-field-source/spec.md#scenario-an-applicant-types-an-address
	 *
	 * @no-admin-idor-exempt Queries an authoritative registry the instance is configured for, by search
	 *     term. The identifier is a registry key, not an id of a record this app stores, so there is no per-
	 *     object owner to compare against.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function suggest(string $provider, string $q = ''): JSONResponse {
		$refusal = $this->requireQueryPermission(provider: $provider);
		if ($refusal !== null) {
			return $refusal;
		}

		try {
			$results = $this->resolver->suggest($provider, $q);
		} catch (UnknownPropertySourceException $e) {
			$this->recordAccess(provider: $provider, operation: 'suggest', subject: $q, outcome: 'unknown provider');
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		}

		$this->recordAccess(provider: $provider, operation: 'suggest', subject: $q, outcome: count($results).' result(s)');

		return new JSONResponse(['results' => $results]);
	}//end suggest()

	/**
	 * One authoritative read, with the provenance it carries.
	 *
	 * @param string $provider Provider id the property declares.
	 * @param string $identifier Identifier at the source.
	 * @param bool $fresh Bypass the cache and reach the source.
	 *
	 * @return JSONResponse The value and its provenance.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/registry-field-source/spec.md#requirement-a-resolved-value-carries-its-provenance-req-rfs-003
	 *
	 * @no-admin-idor-exempt Queries an authoritative registry the instance is configured for, by registry
	 *     identifier. Not a read of a record this app stores, so there is no per-object owner to compare
	 *     against.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function resolve(string $provider, string $identifier = '', bool $fresh = false): JSONResponse {
		$refusal = $this->requireQueryPermission(provider: $provider);
		if ($refusal !== null) {
			return $refusal;
		}

		if ($identifier === '') {
			return new JSONResponse(['error' => 'An identifier is required to resolve a value.'], Http::STATUS_BAD_REQUEST);
		}

		try {
			$resolved = $this->resolver->resolve($provider, $identifier, [], $fresh);
		} catch (UnknownPropertySourceException $e) {
			$this->recordAccess(provider: $provider, operation: 'resolve', subject: $identifier, outcome: 'unknown provider');
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (MissingSourceConfigurationException $e) {
			$this->recordAccess(provider: $provider, operation: 'resolve', subject: $identifier, outcome: 'source not configured');
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_CONFLICT);
		}

		$this->recordAccess(provider: $provider, operation: 'resolve', subject: $identifier, outcome: 'resolved');

		return new JSONResponse($resolved->toArray());
	}//end resolve()

	/**
	 * Write the access record of one query of a protected provider (#2125).
	 *
	 * A query of `brp` answers a person and their burgerservicenummer, so who
	 * asked, which provider, for which term or identifier and with what result
	 * is recorded, on Nextcloud's audit log (admin_audit), the way an Open
	 * Formulieren submission is (DestinationSubmitter::audit()). Public
	 * providers (PUBLIC_PROVIDERS) answer public data and are not recorded.
	 *
	 * @param string $provider  Provider id the caller named.
	 * @param string $operation `suggest` or `resolve`.
	 * @param string $subject   The search term or the identifier asked for.
	 * @param string $outcome   What the query answered.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/registry-field-source/spec.md#requirement-a-property-source-is-resolved-through-one-provider-contract-req-rfs-001
	 */
	private function recordAccess(string $provider, string $operation, string $subject, string $outcome): void {
		if ($this->dispatcher === null || in_array($provider, self::PUBLIC_PROVIDERS, true) === true) {
			return;
		}

		$user = $this->userSession->getUser();
		$this->dispatcher->dispatchTyped(
			new CriticalActionPerformedEvent(
				'Property source %s %s by %s for "%s": %s',
				[$provider, $operation, (string)$user?->getUID(), $subject, $outcome]
			)
		);
	}//end recordAccess()

	/**
	 * The authorization decision for querying a provider, or null when it passes.
	 *
	 * `suggest()` and `resolve()` reach an authoritative registry on the
	 * caller's behalf. For `brp` that registry answers with a person and their
	 * **burgerservicenummer**, so *who may ask* is itself the control: there is
	 * no such thing as a harmless result.
	 *
	 * This is deliberately NOT an OpenRegister RBAC check, and the reason is
	 * worth stating so the next reader does not "fix" it into one:
	 *
	 * - The source row IS the credential store.
	 *   `configuration.headers.Authorization`, `configuration.cert` and
	 *   `configuration.ssl_key` are NOT covered by
	 *   `99-source-nested-auth-writeonly.json`, which is an exact-path list with
	 *   no wildcards. A read permission on that row would hand out the RvIG keys
	 *   along with the right to query. "May query" and "may see the credentials"
	 *   are different questions and a read permission only answers the second.
	 * - `ConnectionStore::findSourceBySlug()` reads in system context
	 *   (`_rbac: false`) — as ocon#147 designed it, so the engine can serve
	 *   non-admin syncs — so `PermissionHandler` never runs on this path and an
	 *   `authorization` block on the source object would be inert.
	 *
	 * The action matrix is the one authorization surface `_rbac: false` cannot
	 * switch off, because it is consulted here, before anything is read.
	 * Per-object granularity needs the RBAC rebuild: integriq#2112,
	 * integriq#2125, openregister#2432.
	 *
	 * The action is unseeded on purpose. `getAllowedGroups()` answers
	 * `['admin']` for an unknown action and `requireAction()` reads `['admin']`
	 * as "no non-admin passes", so a provider is admin-only the moment it is
	 * added, with no seed entry to forget. An operator then delegates it to the
	 * group that carries the connector — `brp-beheer` — in Admin Settings >
	 * Integriq > Action authorization, without a deploy. That is the convention
	 * `docs/administrators/sources/sensitive-sources.md` prescribes; until now
	 * nothing enforced it.
	 *
	 * @param string $provider Provider id the caller named.
	 *
	 * @return JSONResponse|null The refusal, or null when the query may proceed.
	 *
	 * @spec openspec/specs/registry-field-source/spec.md#requirement-a-property-source-is-resolved-through-one-provider-contract-req-rfs-001
	 */
	private function requireQueryPermission(string $provider): ?JSONResponse {
		if (in_array($provider, self::PUBLIC_PROVIDERS, true) === true) {
			return null;
		}

		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
		}

		try {
			$this->actionAuth->requireAction(user: $user, action: (self::QUERY_ACTION_PREFIX . $provider));
		} catch (OCSForbiddenException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}

		return null;

	}//end requireQueryPermission()

	/**
	 * Resync a list-shaped provider from the administration screen.
	 *
	 * `#[NoAdminRequired]` plus the ADR-023 `propertySource.resync` gate
	 * below: the route is reachable by an authenticated session, and the
	 * authorization decision is made here, in the method body.
	 *
	 * @param string $provider Provider id.
	 *
	 * @return JSONResponse The resync report.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/registry-field-source/spec.md#requirement-a-list-shaped-source-resyncs-on-demand-req-rfs-007
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function resync(string $provider): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
		}

		try {
			$this->actionAuth->requireAction(user: $user, action: self::RESYNC_ACTION);
		} catch (OCSForbiddenException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}

		try {
			return new JSONResponse($this->listResync->resync($provider));
		} catch (UnknownPropertySourceException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		}
	}//end resync()
}//end class

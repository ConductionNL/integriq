<?php

/**
 * Integriq EventsController.
 *
 * Controller for managing events and their subscriptions.
 *
 * @category Controller
 * @package  OCA\Integriq\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Controller;

use DateTime;
use Exception;
use OCA\Integriq\Exception\EgressRefusedException;
use OCA\Integriq\Service\ActionAuthServiceInterface;
use OCA\Integriq\Service\EventServiceInterface;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Service\Security\EgressGuardInterface;
use OCA\Integriq\Service\Security\SubscriptionSecretMasker;
use OCA\Integriq\Service\Subscriptions\SubscriptionSigningPolicyInterface;
use OCA\Integriq\Settings\IntegriqAdmin;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;

/**
 * Controller for managing events and their subscriptions.
 *
 * @SuppressWarnings(PHPMD.ShortVariable)
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
 * @SuppressWarnings(PHPMD.UnusedLocalVariable)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity) -- nextcloud-event-hub added the
 * per-family `requireAction` gate, action-kind badge/provenance surfacing, and
 * action-aware replay dispatch to this single owner of the event-subscription
 * HTTP surface; keeping them here is the deliberate reuse constraint
 * (design.md), not sprawl.
 *
 * @spec openspec/changes/openconnector-webhook-signing/tasks.md#task-3
 * @spec openspec/changes/openconnector-dead-letter-replay/tasks.md#task-3
 * @spec openspec/specs/nextcloud-event-triggers/spec.md#requirement-non-admin-subscription-requests-for-nc-native-types-must-be-gated-via-the-existing-adr-023-action-matrix-req-005
 */
class EventsController extends Controller {
	/**
	 * The action that may name the user an event-triggered flow runs as.
	 *
	 * Seeded admin-only in lib/actions.seed.json (decision 30 Nov 2026,
	 * retire-integriq-flow-schema 3.2): an administrator names the user.
	 *
	 * @var string
	 */
	public const RUN_AS_ACTION = 'event.subscription-run-as';

	/**
	 * NC-native domains gated by a per-family `event.subscribe-nextcloud-<domain>`
	 * action (REQ-005), each mapping to a `com.nextcloud.<domain>.*` type prefix.
	 *
	 * @var array<int, string>
	 *
	 * @spec openspec/specs/nextcloud-event-triggers/spec.md#requirement-non-admin-subscription-requests-for-nc-native-types-must-be-gated-via-the-existing-adr-023-action-matrix-req-005
	 */
	private const NC_NATIVE_DOMAINS = ['files', 'calendar', 'tables', 'forms'];

	/**
	 * Broker settings that name where a message goes; a change to one is a new destination.
	 *
	 * @var array<int,string>
	 */
	private const BROKER_DESTINATION_KEYS = ['baseUrl', 'url', 'host', 'port', 'vhost', 'virtualHost', 'bootstrapServers', 'brokers'];

	/**
	 * Broker settings that hold or name its credential.
	 *
	 * @var array<int,string>
	 */
	private const BROKER_CREDENTIAL_KEYS = ['password', 'credentialRef', 'secret', 'token', 'saslPassword'];

	/**
	 * Constructor for the EventsController.
	 *
	 * @param string $appName The name of the app.
	 * @param IRequest $request The request object.
	 * @param OrObjectService $orObjectService The OR object service.
	 * @param EventServiceInterface $eventService The event service.
	 * @param IL10N $l The localization service.
	 * @param IUserSession $userSession The user session.
	 * @param ActionAuthServiceInterface $actionAuth The action authorization service.
	 * @param SubscriptionSigningPolicyInterface $signingPolicy Generates, decides on and reveals signing secrets.
	 * @param EgressGuardInterface $egressGuard Refuses a sink that points into the instance's own network (integriq#2212).
	 * @param IGroupManager|null $groupManager Tells an administrator, who may change a subscription
	 *                                         somebody else owns (integriq#2139).
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly OrObjectService $orObjectService,
		private readonly EventServiceInterface $eventService,
		private readonly IL10N $l,
		private readonly IUserSession $userSession,
		private readonly ActionAuthServiceInterface $actionAuth,
		private readonly SubscriptionSigningPolicyInterface $signingPolicy,
		private readonly EgressGuardInterface $egressGuard,
		private readonly ?IGroupManager $groupManager = null,
	) {
		parent::__construct(appName: $appName, request: $request);

	}//end __construct()

	/**
	 * Get all messages generated by an event.
	 *
	 * @param integer $id Event ID.
	 *
	 * @return JSONResponse List of messages.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function messages(int $id): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => $this->l->t('Not authenticated')], Http::STATUS_UNAUTHORIZED);
		}

		$this->actionAuth->requireAction(user: $user, action: 'event.messages');

		try {
			$event = $this->orObjectService->find(
				id: (string)$id,
				options: new ObjectFindOptions(register: 'integriq', schema: 'event'),
				_rbac: false
			);
		} catch (DoesNotExistException $e) {
			return new JSONResponse(['error' => $this->l->t('Event not found')], 404);
		}

		// Get all messages for this event.
		$matches = $this->orObjectService->findAll(
			config: [
				'filters' => ['register' => 'integriq', 'schema' => 'event_message', 'event' => $event->getUuid()],
				'limit' => (int)$this->request->getParam('limit', 50),
				'offset' => (int)$this->request->getParam('offset', 0),
			]
		);
		$messages = ($matches['results'] ?? $matches);

		return new JSONResponse(
			[
				'event' => $event->getObject(),
				'messages' => $messages,
			]
		);

	}//end messages()

	/**
	 * Create a new subscription for events.
	 *
	 * @return JSONResponse The created subscription.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md
	 * @spec openspec/specs/nextcloud-event-triggers/spec.md#requirement-non-admin-subscription-requests-for-nc-native-types-must-be-gated-via-the-existing-adr-023-action-matrix-req-005
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function subscribe(): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => $this->l->t('Not authenticated')], Http::STATUS_UNAUTHORIZED);
		}

		$this->actionAuth->requireAction(user: $user, action: 'event.subscribe');

		$data = $this->request->getParams();

		// Remove internal fields.
		foreach ($data as $key => $value) {
			if (str_starts_with($key, '_') === true) {
				unset($data[$key]);
			}
		}

		// Layered per-family gate (REQ-005): the coarse `event.subscribe`
		// check above stays untouched; this ADDS one
		// `event.subscribe-nextcloud-<domain>` check per distinct NC-native
		// domain present in `types[]`. Deliberately OUTSIDE the try/catch
		// below (matching the coarse check's placement) so the thrown
		// OCSForbiddenException propagates as HTTP 403 rather than being
		// caught and downgraded to a 400 by the generic Exception handler.
		$this->requireNextcloudEventFamilyActions(user: $user, data: $data);

		$refusal = ($this->refuseRunAsFromNonAdmin(user: $user, data: $data) ?? $this->refuseUnsafeSink(data: $data));
		if ($refusal !== null) {
			return $refusal;
		}

		try {
			// Create subscription. SubscriptionSigningDefaultListener gives a
			// push subscription its signing secret on OpenRegister's create path.
			$subscription = $this->orObjectService->saveObject(
				object: $data,
				options: RegisterSave::options(register: 'integriq', schema: 'event_subscription'),
				// The action gate above authorised the caller; the schema is admin-only (99-engine-config-lockdown).
				_rbac: false
			);

			// REQ-SOW-001: the one reveal of a generated secret. protocolSettings is
			// writeOnly, so the stored row is read unrendered, as delivery reads it.
			$response = $this->redactSubscription(subscription: $subscription->getObject());
			if ($this->signingPolicy->generatesSecret(subscription: $data) === true) {
				$stored = $this->orObjectService->find(
					id: (string)$subscription->getUuid(),
					options: new ObjectFindOptions(register: 'integriq', schema: 'event_subscription', render: false),
					_rbac: false
				);
				$response += $this->signingPolicy->reveal(stored: (array)$stored?->getObject());
			}

			return new JSONResponse($response);
		} catch (Exception $e) {
			return new JSONResponse(['error' => $e->getMessage()], 400);
		}

	}//end subscribe()

	/**
	 * Update an existing subscription.
	 *
	 * @param string $subscriptionId Subscription ID.
	 *
	 * @return JSONResponse The updated subscription.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md
	 * @spec openspec/specs/nextcloud-event-triggers/spec.md#requirement-non-admin-subscription-requests-for-nc-native-types-must-be-gated-via-the-existing-adr-023-action-matrix-req-005
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function updateSubscription(string $subscriptionId): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => $this->l->t('Not authenticated')], Http::STATUS_UNAUTHORIZED);
		}

		$this->actionAuth->requireAction(user: $user, action: 'event.update-subscription');

		$data = $this->request->getParams();

		// Remove internal fields.
		foreach ($data as $key => $value) {
			if (str_starts_with($key, '_') === true) {
				unset($data[$key]);
			}
		}

		// Layered per-family gate (REQ-005) — see subscribe() for the full
		// rationale; deliberately outside the try/catch below.
		$this->requireNextcloudEventFamilyActions(user: $user, data: $data);

		$refusal = ($this->refuseRunAsFromNonAdmin(user: $user, data: $data) ?? $this->refuseUnsafeSink(data: $data));
		if ($refusal !== null) {
			return $refusal;
		}

		// An update never creates: saveObject() with a uuid would upsert a new
		// subscription under any id the caller makes up, past subscribe()'s checks.
		$stored = $this->storedSubscription(subscriptionId: (string)$subscriptionId);
		if ($stored === null) {
			return new JSONResponse(['error' => $this->l->t('Subscription not found')], Http::STATUS_NOT_FOUND);
		}

		$refusal = ($this->refuseForeignSubscription(user: $user, stored: $stored)
			?? $this->refuseRedirectedBrokerCredential(stored: $stored->getObject(), data: $data));
		if ($refusal !== null) {
			return $refusal;
		}

		try {
			// Update subscription.
			$subscription = $this->orObjectService->saveObject(
				object: $data,
				options: RegisterSave::options(register: 'integriq', schema: 'event_subscription', uuid: (string)$subscriptionId),
				// The action gate above authorised the caller; the schema is admin-only (99-engine-config-lockdown).
				_rbac: false
			);

			return new JSONResponse($this->redactSubscription(subscription: $subscription->getObject()));
		} catch (Exception $e) {
			return new JSONResponse(['error' => $e->getMessage()], 400);
		}//end try

	}//end updateSubscription()

	/**
	 * The stored subscription with this id, or null when there is none.
	 *
	 * @param string $subscriptionId The subscription id.
	 *
	 * @return ObjectEntity|null
	 */
	private function storedSubscription(string $subscriptionId): ?ObjectEntity {
		try {
			$found = $this->orObjectService->find(
				id: $subscriptionId,
				options: new ObjectFindOptions(register: 'integriq', schema: 'event_subscription'),
				_rbac: false
			);
		} catch (DoesNotExistException $e) {
			return null;
		}

		if ($found instanceof ObjectEntity) {
			return $found;
		}

		return null;
	}//end storedSubscription()

	/**
	 * Refuse a change to a subscription somebody else owns, unless the caller is an administrator.
	 *
	 * The `event.update-subscription` action says who may change subscriptions
	 * at all; this says whose (integriq#2139). A subscription with no recorded
	 * owner predates ownership and stays under the action gate alone.
	 *
	 * @param IUser        $user   The caller.
	 * @param ObjectEntity $stored The stored subscription.
	 *
	 * @return JSONResponse|null A 403, or null to proceed.
	 */
	private function refuseForeignSubscription(IUser $user, ObjectEntity $stored): ?JSONResponse {
		$owner = (string)($stored->getOwner() ?? '');
		if ($owner === '' || $owner === $user->getUID()) {
			return null;
		}

		if ($this->groupManager !== null && $this->groupManager->isAdmin($user->getUID()) === true) {
			return null;
		}

		return new JSONResponse(
			['error' => $this->l->t('You can only change a subscription you own')],
			Http::STATUS_FORBIDDEN
		);
	}//end refuseForeignSubscription()

	/**
	 * Refuse moving a broker subscription to another destination without its credential.
	 *
	 * OpenRegister carries an omitted write-only value forward on save, so a
	 * new broker address with the password left out would send the stored
	 * password to the new host (integriq#2139). A changed destination needs
	 * the password, or a credential reference, supplied again.
	 *
	 * @param array<string,mixed> $stored The stored subscription.
	 * @param array<string,mixed> $data   The update body.
	 *
	 * @return JSONResponse|null A 400, or null to proceed.
	 */
	private function refuseRedirectedBrokerCredential(array $stored, array $data): ?JSONResponse {
		$new = ($data['protocolSettings']['broker'] ?? null);
		if (is_array($new) === false) {
			return null;
		}

		$old = ($stored['protocolSettings']['broker'] ?? []);
		if (is_array($old) === false) {
			$old = [];
		}

		$moved = false;
		foreach (self::BROKER_DESTINATION_KEYS as $key) {
			if (array_key_exists($key, $new) === true && ($new[$key] ?? null) !== ($old[$key] ?? null)) {
				$moved = true;
			}
		}

		if ($moved === false) {
			return null;
		}

		foreach (self::BROKER_CREDENTIAL_KEYS as $key) {
			if (is_string($new[$key] ?? null) === true && trim($new[$key]) !== '') {
				return null;
			}
		}

		if ($old === [] || $this->carriesCredential(settings: $old) === false) {
			return null;
		}

		return new JSONResponse(
			['error' => $this->l->t('The broker address changed: enter its password or credential reference again')],
			Http::STATUS_BAD_REQUEST
		);
	}//end refuseRedirectedBrokerCredential()

	/**
	 * Whether stored broker settings hold a credential that could be carried forward.
	 *
	 * @param array<string,mixed> $settings The stored broker settings.
	 *
	 * @return bool
	 */
	private function carriesCredential(array $settings): bool {
		foreach (self::BROKER_CREDENTIAL_KEYS as $key) {
			if (is_string($settings[$key] ?? null) === true && trim($settings[$key]) !== '') {
				return true;
			}
		}

		return false;
	}//end carriesCredential()

	/**
	 * Delete a subscription.
	 *
	 * @param string $subscriptionId Subscription ID.
	 *
	 * @return JSONResponse Empty response.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function unsubscribe(string $subscriptionId): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => $this->l->t('Not authenticated')], Http::STATUS_UNAUTHORIZED);
		}

		$this->actionAuth->requireAction(user: $user, action: 'event.unsubscribe');

		try {
			$subscription = $this->orObjectService->find(
				id: (string)$subscriptionId,
				options: new ObjectFindOptions(register: 'integriq', schema: 'event_subscription'),
				_rbac: false
			);
		} catch (DoesNotExistException $e) {
			return new JSONResponse(['error' => $this->l->t('Subscription not found')], 404);
		}

		$this->orObjectService->deleteObject(
			new ObjectDeletion(uuid: $subscription->getUuid()),
			// The action gate above authorised the caller; the schema is admin-only (99-engine-config-lockdown).
			_rbac: false
		);
		return new JSONResponse([]);
	}//end unsubscribe()

	/**
	 * List all subscriptions.
	 *
	 * @return JSONResponse List of subscriptions.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function subscriptions(): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => $this->l->t('Not authenticated')], Http::STATUS_UNAUTHORIZED);
		}

		$this->actionAuth->requireAction(user: $user, action: 'event.subscriptions');

		$filters = $this->request->getParams();

		// Remove internal fields, and the paging parameters read below: left
		// in, `limit` and `offset` became property filters that no
		// subscription matches, so any paged read came back empty.
		foreach ($filters as $key => $value) {
			if (str_starts_with($key, '_') === true || in_array($key, ['limit', 'offset'], true) === true) {
				unset($filters[$key]);
			}
		}

		$orFilters = array_merge(['register' => 'integriq', 'schema' => 'event_subscription'], $filters);
		$matches = $this->orObjectService->findAll(
			config: [
				'filters' => $orFilters,
				'limit' => (int)$this->request->getParam('limit', 50),
				'offset' => (int)$this->request->getParam('offset', 0),
			]
		);
		$subscriptions = ($matches['results'] ?? $matches);

		// Redact signing secrets on every list read.
		$redacted = array_map(
			fn ($subscription) => $this->redactSubscription(subscription: $subscription->getObject()),
			$subscriptions
		);

		return new JSONResponse(['results' => $redacted]);
	}//end subscriptions()

	/**
	 * Get messages for a specific subscription.
	 *
	 * @param string $subscriptionId Subscription ID.
	 *
	 * @return JSONResponse List of messages.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function subscriptionMessages(string $subscriptionId): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => $this->l->t('Not authenticated')], Http::STATUS_UNAUTHORIZED);
		}

		$this->actionAuth->requireAction(user: $user, action: 'event.subscription-messages');

		try {
			$subscription = $this->orObjectService->find(
				id: (string)$subscriptionId,
				options: new ObjectFindOptions(register: 'integriq', schema: 'event_subscription'),
				_rbac: false
			);
		} catch (DoesNotExistException $e) {
			return new JSONResponse(['error' => $this->l->t('Subscription not found')], 404);
		}

		// Get messages for this subscription.
		$matches = $this->orObjectService->findAll(
			config: [
				'filters' => ['register' => 'integriq', 'schema' => 'event_message', 'subscription' => $subscription->getUuid()],
				'limit' => (int)$this->request->getParam('limit', 50),
				'offset' => (int)$this->request->getParam('offset', 0),
			]
		);
		$messages = ($matches['results'] ?? $matches);

		return new JSONResponse(
			[
				'subscription' => $this->redactSubscription(subscription: $subscription->getObject()),
				'messages' => $messages,
			]
		);

	}//end subscriptionMessages()

	/**
	 * Pull events for a subscription (for pull-based subscriptions).
	 *
	 * @param string $subscriptionId Subscription ID.
	 *
	 * @return JSONResponse List of pending messages.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function pull(string $subscriptionId): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => $this->l->t('Not authenticated')], Http::STATUS_UNAUTHORIZED);
		}

		$this->actionAuth->requireAction(user: $user, action: 'event.pull');

		try {
			$subscription = $this->orObjectService->find(
				id: (string)$subscriptionId,
				options: new ObjectFindOptions(register: 'integriq', schema: 'event_subscription'),
				_rbac: false
			);
		} catch (DoesNotExistException $e) {
			return new JSONResponse(['error' => $this->l->t('Subscription not found')], 404);
		}

		$subscriptionData = $subscription->getObject();
		if (($subscriptionData['style'] ?? '') !== 'pull') {
			return new JSONResponse(['error' => $this->l->t('Subscription is not pull-based')], 400);
		}

		$result = $this->eventService->pullEvents(
			subscription: $subscription,
			limit: $this->request->getParam('limit', 100),
			cursor: $this->request->getParam('cursor')
		);

		return new JSONResponse($result);
	}//end pull()

	/**
	 * Generate a fresh signing secret for a push subscription.
	 *
	 * Admin-gated, CSRF-protected. The full `whsec_...` secret is returned in
	 * THIS response only; every subsequent read surface redacts it.
	 *
	 * @param string $subscriptionId The subscription UUID.
	 *
	 * @return JSONResponse The full secret (once) plus the redacted subscription.
	 *
	 * @spec openspec/changes/openconnector-webhook-signing/tasks.md#task-3
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function generateSigningSecret(string $subscriptionId): JSONResponse {
		try {
			$subscription = $this->orObjectService->find(
				id: $subscriptionId,
				options: new ObjectFindOptions(register: 'integriq', schema: 'event_subscription'),
				_rbac: false
			);
		} catch (DoesNotExistException $e) {
			return new JSONResponse(['error' => $this->l->t('Subscription not found')], 404);
		}

		$data = $subscription->getObject();
		$protocolSettings = ($data['protocolSettings'] ?? []);

		$secret = $this->signingPolicy->generateSecret();
		$protocolSettings['signingSecret'] = $secret;
		// A first generate clears any rotation remnants, and generating a
		// secret is choosing to sign: an earlier `unsigned` decision ends here
		// (REQ-SOW-001), or the policy would keep reading it as unsigned.
		unset($protocolSettings['previousSigningSecret'], $protocolSettings['secretRotatedAt'], $protocolSettings['unsigned']);
		$data['protocolSettings'] = $protocolSettings;

		$saved = $this->orObjectService->saveObject(
			object: $data,
			options: RegisterSave::options(register: 'integriq', schema: 'event_subscription', uuid: $subscription->getUuid()),
			// A delegated admin passed the setting gate; the schema is admin-only (99-engine-config-lockdown).
			_rbac: false
		);

		return new JSONResponse(
			[
				'signingSecret' => $secret,
				'subscription' => $this->redactSubscription(subscription: $saved->getObject()),
			]
		);

	}//end generateSigningSecret()

	/**
	 * Rotate a subscription's signing secret.
	 *
	 * Moves the current secret to `previousSigningSecret`, stamps
	 * `secretRotatedAt`, and returns the new secret once. Outbound deliveries
	 * dual-sign until 24h after rotation.
	 *
	 * @param string $subscriptionId The subscription UUID.
	 *
	 * @return JSONResponse The new secret (once) plus the redacted subscription.
	 *
	 * @spec openspec/changes/openconnector-webhook-signing/tasks.md#task-3
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function rotateSigningSecret(string $subscriptionId): JSONResponse {
		try {
			$subscription = $this->orObjectService->find(
				id: $subscriptionId,
				options: new ObjectFindOptions(register: 'integriq', schema: 'event_subscription'),
				_rbac: false
			);
		} catch (DoesNotExistException $e) {
			return new JSONResponse(['error' => $this->l->t('Subscription not found')], 404);
		}

		$data = $subscription->getObject();
		$protocolSettings = ($data['protocolSettings'] ?? []);

		$current = ($protocolSettings['signingSecret'] ?? null);
		if ($current === null || $current === '') {
			return new JSONResponse(['error' => $this->l->t('No signing secret to rotate; generate one first')], 400);
		}

		$newSecret = $this->signingPolicy->generateSecret();
		$protocolSettings['previousSigningSecret'] = $current;
		$protocolSettings['signingSecret'] = $newSecret;
		$protocolSettings['secretRotatedAt'] = (new DateTime())->format('c');
		$data['protocolSettings'] = $protocolSettings;

		$saved = $this->orObjectService->saveObject(
			object: $data,
			options: RegisterSave::options(register: 'integriq', schema: 'event_subscription', uuid: $subscription->getUuid()),
			// A delegated admin passed the setting gate; the schema is admin-only (99-engine-config-lockdown).
			_rbac: false
		);

		return new JSONResponse(
			[
				'signingSecret' => $newSecret,
				'subscription' => $this->redactSubscription(subscription: $saved->getObject()),
			]
		);

	}//end rotateSigningSecret()

	/**
	 * Layer per-family `event.subscribe-nextcloud-<domain>` action checks on
	 * top of the coarse `event.subscribe`/`event.update-subscription`
	 * actions `subscribe()`/`updateSubscription()` already enforce.
	 *
	 * A `types[]` entry maps to a domain when it matches
	 * `com.nextcloud.<domain>.*` for `<domain>` in {files, calendar, tables,
	 * forms} — explicitly EXCLUDING entries beginning with
	 * `com.nextcloud.openregister.` (the pre-existing OR-object producer
	 * namespace, which shares the same `com.nextcloud.` top-level
	 * reverse-DNS root; a bare prefix check would incorrectly also gate
	 * OR-object subscription requests). Requests whose `types[]` are
	 * exclusively non-NC-native trigger no per-family check — unchanged from
	 * today. `ActionAuthService::requireAction`'s admin bypass means admins
	 * are never gated here.
	 *
	 * @param IUser $user The authenticated caller.
	 * @param array $data The (already-cleaned) request body, read for `types[]`.
	 *
	 * @return void
	 *
	 * @throws \OCP\AppFramework\OCS\OCSForbiddenException When the caller's groups lack a required family grant.
	 *
	 * @spec openspec/specs/nextcloud-event-triggers/spec.md#requirement-non-admin-subscription-requests-for-nc-native-types-must-be-gated-via-the-existing-adr-023-action-matrix-req-005
	 */
	private function requireNextcloudEventFamilyActions(IUser $user, array $data): void {
		$types = ($data['types'] ?? []);
		if (is_array($types) === false) {
			return;
		}

		$domains = [];
		foreach ($types as $type) {
			if (is_string($type) === false || str_starts_with($type, 'com.nextcloud.openregister.') === true) {
				continue;
			}

			if (preg_match('/^com\.nextcloud\.([a-z]+)\./', $type, $matches) === 1
				&& in_array($matches[1], self::NC_NATIVE_DOMAINS, true) === true
			) {
				$domains[$matches[1]] = true;
			}
		}

		foreach (array_keys($domains) as $domain) {
			$this->actionAuth->requireAction(user: $user, action: 'event.subscribe-nextcloud-' . $domain);
		}

	}//end requireNextcloudEventFamilyActions()

	/**
	 * Refuse a body that sets `action.runAs` when the caller is not an administrator.
	 *
	 * An event-triggered flow runs as the user its subscription names, so
	 * naming one is an administrator's act (decision 30 Nov 2026,
	 * retire-integriq-flow-schema 3.2, option (b)): anyone else could make a
	 * flow act as another person. The check is the action
	 * `event.subscription-run-as`, seeded admin-only. A body without
	 * `action.runAs` passes.
	 *
	 * @param IUser $user The authenticated caller.
	 * @param array $data The (already-cleaned) request body.
	 *
	 * @return JSONResponse|null A 403, or null when the body may be saved.
	 *
	 * @spec openspec/changes/archive/2026-12-07-retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	private function refuseRunAsFromNonAdmin(IUser $user, array $data): ?JSONResponse {
		$action = ($data['action'] ?? null);
		if (is_array($action) === false || trim((string)($action['runAs'] ?? '')) === '') {
			return null;
		}

		if ($this->actionAuth->can(user: $user, action: self::RUN_AS_ACTION) === true) {
			return null;
		}

		return new JSONResponse(
			['error' => $this->l->t('Only an administrator sets the user a flow runs as')],
			Http::STATUS_FORBIDDEN
		);
	}//end refuseRunAsFromNonAdmin()

	/**
	 * Refuse a subscription body whose sink the egress guard refuses.
	 *
	 * The delivery engine checks the sink again before every post, because a
	 * subscription can also be written through the OpenRegister object API. This
	 * check gives the caller of the subscribe route the answer at once, before
	 * anything is saved (integriq#2212, hydra ADR-067 decision 3).
	 *
	 * @param array $data The subscription body as received.
	 *
	 * @return JSONResponse|null A 400 naming the refused rule, or null when the
	 *                           body has no sink or its sink may be called.
	 *
	 * @spec openspec/changes/archive/2026-11-20-events-async-api-products/design.md
	 */
	private function refuseUnsafeSink(array $data): ?JSONResponse {
		$sink = ($data['sink'] ?? null);
		if (is_string($sink) === false || $sink === '') {
			return null;
		}

		try {
			$this->egressGuard->assertAllowed(url: $sink);
		} catch (EgressRefusedException $exception) {
			return new JSONResponse(
				['error' => $this->l->t('The sink may not be called: %s', [$exception->getMessage()])],
				Http::STATUS_BAD_REQUEST
			);
		}

		return null;
	}//end refuseUnsafeSink()

	/**
	 * Redact every secret in a subscription's `protocolSettings` for any read.
	 *
	 * See {@see SubscriptionSecretMasker::mask()} for what is masked and why.
	 *
	 * @param array $subscription The subscription object array.
	 *
	 * @return array The same array with secret fields replaced by a marker.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-stored-broker-secrets-are-masked-on-the-apps-subscription-endpoints-req-ebsc-004
	 */
	private function redactSubscription(array $subscription): array {
		return (new SubscriptionSecretMasker())->mask(subscription: $subscription);
	}//end redactSubscription()

	/**
	 * List dead-lettered event messages (failed/abandoned by default).
	 *
	 * Admin-only via #[AuthorizedAdminSetting]; CSRF protection is intact
	 * (no #[NoCSRFRequired]). The DLQ can re-fire deliveries to arbitrary
	 * sinks, so it deliberately does NOT inherit the EventsController's
	 *
	 * @NoAdminRequired posture.
	 *
	 * @return JSONResponse Filtered list of dead-letter messages.
	 *
	 * @no-admin-idor-exempt Admin-only via #[AuthorizedAdminSetting]; not a
	 * #[NoAdminRequired] endpoint. The IDOR gate misattributes the preceding
	 * pull() method's @NoAdminRequired across the method boundary.
	 *
	 * @spec openspec/changes/openconnector-dead-letter-replay/tasks.md#task-3
	 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-dead-letter-listing-and-detail-must-surface-action-kind-and-nextcloud-event-provenance-req-dlr-013
	 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-dead-letter-ui-in-the-events-section-req-dlr-006
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function deadLetterIndex(): JSONResponse {
		$statusParam = (string)$this->request->getParam('status', '');
		if ($statusParam !== '') {
			$statuses = array_values(array_filter(array_map('trim', explode(',', $statusParam))));
		} else {
			$statuses = ['failed', 'abandoned'];
		}

		$filters = [
			'register' => 'integriq',
			'schema' => 'event_message',
			'status' => $statuses,
		];

		$subscriptionId = $this->request->getParam('subscriptionId');
		if ($subscriptionId !== null && $subscriptionId !== '') {
			// Filter event_message by its `subscription` uuid FK (the request
			// param keeps its historical `subscriptionId` name).
			$filters['subscription'] = (string)$subscriptionId;
		}

		$matches = $this->orObjectService->findAll(
			config: [
				'filters' => $filters,
				// Newest failures first: on an instance with more than one page of
				// dead letters, the one an operator came for is the latest.
				'sort' => ['created' => 'DESC'],
				'limit' => (int)$this->request->getParam('limit', 50),
				'offset' => (int)$this->request->getParam('offset', 0),
			]
		);
		$messages = ($matches['results'] ?? $matches);

		// Defensive in-PHP narrowing: enforce the requested status set and the
		// lastAttempt window regardless of how OR interprets the filters.
		$from = $this->request->getParam('from');
		$to = $this->request->getParam('to');
		$rows = [];
		$actionKindCache = [];
		foreach ($messages as $message) {
			$data = $message->getObject();
			if (in_array(($data['status'] ?? ''), $statuses, true) === false) {
				continue;
			}

			if ($this->withinWindow(lastAttempt: ($data['lastAttempt'] ?? null), from: $from, to: $to) === false) {
				continue;
			}

			$rows[] = $this->withDeadLetterProvenance(messageData: $data, actionKindCache: $actionKindCache);
		}

		return new JSONResponse(['results' => $rows, 'total' => count($rows)]);
	}//end deadLetterIndex()

	/**
	 * Add the resolved `action.kind` (default `webhook`) and a Nextcloud-event
	 * provenance marker to a dead-letter message row for the listing/detail
	 * responses.
	 *
	 * `event.source` (not `event.type`) is the correct provenance
	 * discriminator: the pre-existing OR-object producer already uses a
	 * `com.nextcloud.openregister.object.*` TYPE prefix, so a type-prefix
	 * check would incorrectly also match OR-object events — `source` values
	 * never collide (`/objects/<type>` for OR events vs `/nextcloud/<domain>`
	 * for the `nextcloud-event-triggers` producers).
	 *
	 * @param array $messageData The `event_message` object array.
	 * @param array $actionKindCache Per-request `subscriptionId => action.kind` memoization cache, by reference.
	 *
	 * @return array The message data with `actionKind` and `nextcloudEvent` added.
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-dead-letter-listing-and-detail-must-surface-action-kind-and-nextcloud-event-provenance-req-dlr-013
	 */
	private function withDeadLetterProvenance(array $messageData, array &$actionKindCache): array {
		$subscriptionId = ($messageData['subscription'] ?? null);

		// Default: a message with no resolvable subscription is a webhook
		// (REQ-008's default kind).
		$messageData['actionKind'] = 'webhook';
		if ($subscriptionId !== null && $subscriptionId !== '') {
			if (array_key_exists($subscriptionId, $actionKindCache) === false) {
				$actionKindCache[$subscriptionId] = $this->resolveSubscriptionActionKind(subscriptionId: (string)$subscriptionId);
			}

			$messageData['actionKind'] = $actionKindCache[$subscriptionId];
		}

		$source = (string)($messageData['payload']['source'] ?? '');
		$messageData['nextcloudEvent'] = str_starts_with($source, EventServiceInterface::NEXTCLOUD_SOURCE_PREFIX);

		return $messageData;
	}//end withDeadLetterProvenance()

	/**
	 * Resolve a subscription's effective `action.kind` (default `webhook`
	 * when `action` is absent — events-cloudevents REQ-008), tolerating a
	 * since-deleted subscription.
	 *
	 * @param string $subscriptionId The subscription UUID.
	 *
	 * @return string The resolved action kind.
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-dead-letter-listing-and-detail-must-surface-action-kind-and-nextcloud-event-provenance-req-dlr-013
	 */
	private function resolveSubscriptionActionKind(string $subscriptionId): string {
		try {
			$subscription = $this->orObjectService->find(
				id: $subscriptionId,
				options: new ObjectFindOptions(register: 'integriq', schema: 'event_subscription'),
				_rbac: false
			);
		} catch (DoesNotExistException $e) {
			return 'webhook';
		}

		$subscriptionData = $subscription->getObject();
		$action = ($subscriptionData['action'] ?? null);
		if (is_array($action) === true && empty($action['kind'] ?? '') === false) {
			return (string)$action['kind'];
		}

		return 'webhook';
	}//end resolveSubscriptionActionKind()

	/**
	 * Whether a lastAttempt timestamp falls within an optional [from, to] window.
	 *
	 * @param string|null $lastAttempt The message's lastAttempt timestamp.
	 * @param string|null $from Lower bound (ISO 8601), or null.
	 * @param string|null $to Upper bound (ISO 8601), or null.
	 *
	 * @return boolean
	 *
	 * @spec openspec/changes/openconnector-dead-letter-replay/tasks.md#task-3
	 */
	private function withinWindow(?string $lastAttempt, ?string $from, ?string $to): bool {
		return (new TimeWindow(from: $from, to: $to))->contains(timestamp: $lastAttempt);
	}//end withinWindow()

	/**
	 * Show full detail for one dead-lettered message including attempt history.
	 *
	 * @param string $id The message UUID.
	 *
	 * @return JSONResponse The message detail with resolved subscription context.
	 *
	 * @spec openspec/changes/openconnector-dead-letter-replay/tasks.md#task-3
	 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-dead-letter-listing-and-detail-must-surface-action-kind-and-nextcloud-event-provenance-req-dlr-013
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function deadLetterShow(string $id): JSONResponse {
		try {
			$message = $this->orObjectService->find(
				id: $id,
				options: new ObjectFindOptions(register: 'integriq', schema: 'event_message'),
				_rbac: false
			);
		} catch (DoesNotExistException $e) {
			return new JSONResponse(['error' => $this->l->t('Message not found')], 404);
		}

		$data = $message->getObject();
		$subscriptionCtx = null;
		$subscriptionId = ($data['subscription'] ?? null);
		if ($subscriptionId !== null && $subscriptionId !== '') {
			try {
				$subscription = $this->orObjectService->find(
					id: (string)$subscriptionId,
					options: new ObjectFindOptions(register: 'integriq', schema: 'event_subscription'),
					_rbac: false
				);
				$subData = $subscription->getObject();
				$subscriptionCtx = [
					'sink' => ($subData['sink'] ?? null),
					'protocol' => ($subData['protocol'] ?? null),
					'status' => ($subData['status'] ?? null),
				];
			} catch (DoesNotExistException $e) {
				$subscriptionCtx = null;
			}
		}//end if

		$actionKindCache = [];
		$data = $this->withDeadLetterProvenance(messageData: $data, actionKindCache: $actionKindCache);

		return new JSONResponse(
			[
				'message' => $data,
				'subscription' => $subscriptionCtx,
			]
		);

	}//end deadLetterShow()

	/**
	 * Replay a single dead-lettered message back into the delivery machine.
	 *
	 * @param string $id The message UUID.
	 *
	 * @return JSONResponse The updated message, or 409 on an invalid state.
	 *
	 * @spec openspec/changes/openconnector-dead-letter-replay/tasks.md#task-3
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function replay(string $id): JSONResponse {
		return $this->deadLetters()->single(verb: 'replay', id: $id);
	}//end replay()

	/**
	 * Discard a single dead-lettered message (terminal, audited, no delete).
	 *
	 * @param string $id The message UUID.
	 *
	 * @return JSONResponse The updated message, or 409 on an invalid state.
	 *
	 * @spec openspec/changes/openconnector-dead-letter-replay/tasks.md#task-3
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function discard(string $id): JSONResponse {
		return $this->deadLetters()->single(verb: 'discard', id: $id);
	}//end discard()

	/**
	 * Bulk replay up to 100 dead-lettered messages, reporting per-id outcomes.
	 *
	 * @return JSONResponse A per-id result map, or 400 when the id cap is exceeded.
	 *
	 * @spec openspec/changes/openconnector-dead-letter-replay/tasks.md#task-3
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function bulkReplay(): JSONResponse {
		return $this->deadLetters()->bulk(verb: 'replay', ids: $this->request->getParam('ids'));
	}//end bulkReplay()

	/**
	 * Bulk discard up to 100 dead-lettered messages, reporting per-id outcomes.
	 *
	 * @return JSONResponse A per-id result map, or 400 when the id cap is exceeded.
	 *
	 * @spec openspec/changes/openconnector-dead-letter-replay/tasks.md#task-3
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function bulkDiscard(): JSONResponse {
		return $this->deadLetters()->bulk(verb: 'discard', ids: $this->request->getParam('ids'));
	}//end bulkDiscard()

	/**
	 * The dead-letter actions of this controller.
	 *
	 * @return DeadLetterActions
	 */
	private function deadLetters(): DeadLetterActions {
		return new DeadLetterActions(
			entries: $this->eventService,
			userSession: $this->userSession,
			l: $this->l,
			wording: new DeadLetterWording(
				notFound: $this->l->t('Message not found'),
				idsNotAList: $this->l->t('ids must be an array of message UUIDs')
			)
		);
	}//end deadLetters()
}//end class

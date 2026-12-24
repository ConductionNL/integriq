<?php

/**
 * Turns a subscription request into a live subscription.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Registry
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

namespace OCA\Integriq\Service\Registry;

use OCA\OpenRegister\Db\SchemaMapper;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * This is the half of REQ-RSC-002 that does not depend on how OpenRegister
 * delivers the request. It takes the request as a payload, whatever carried
 * it, subscribes through the matching binding, records the identity on the
 * roster and reports the state back through the inbound update endpoint.
 *
 * The listener that binds it to `RegistrySubscriptionRequestedEvent` is
 * deliberately not written yet: `registry-subscriptions` has no
 * implementation, so its wire shape would be a guess, and tasks.md blocks
 * Task 3 on that question rather than inventing one.
 *
 * @spec openspec/specs/registry-subscription-connector/spec.md#requirement-a-subscription-request-is-turned-into-a-live-subscription-req-rsc-002
 */
class SubscriptionRequestHandler implements SubscriptionRequestHandlerInterface {
	/**
	 * Constructor.
	 *
	 * @param SubscriptionRegistry $registry The bindings.
	 * @param SubscriptionRoster $roster Which identities are followed.
	 * @param RegistryUpdateClient $updateClient The inbound update endpoint.
	 * @param LoggerInterface $logger Structured logger.
	 * @param SchemaMapper|null $schemaMapper Resolves the requesting object's schema id to its slug.
	 */
	public function __construct(
		private readonly SubscriptionRegistry $registry,
		private readonly SubscriptionRoster $roster,
		private readonly RegistryUpdateClient $updateClient,
		private readonly LoggerInterface $logger,
		private readonly ?SchemaMapper $schemaMapper = null,
	) {
	}//end __construct()

	/**
	 * Handle one subscription request.
	 *
	 * @param array<string,mixed> $request The request payload, carrying a registry id and an identity value.
	 *
	 * @return SubscriptionResult|null The result, or null when the request named a registry nothing answers to.
	 *
	 * @spec openspec/specs/registry-subscription-connector/spec.md#requirement-a-subscription-request-is-turned-into-a-live-subscription-req-rsc-002
	 */
	public function handle(array $request): ?SubscriptionResult {
		$subscription = $this->requestOf(request: $request);
		if ($subscription === null) {
			return null;
		}

		$provider = $this->registry->get($subscription->registryId);
		if ($provider === null) {
			$this->logger->warning('registry-subscription.request.unknown-registry', ['registry' => $subscription->registryId]);
			return null;
		}

		$result = $this->maskedRefusal(subscription: $subscription) ?? $provider->subscribe($subscription->identity);
		if ($result->isActive() === true) {
			$this->remember(subscription: $subscription, result: $result);
		}

		$this->confirm(subscription: $subscription, result: $result);

		return $result;
	}//end handle()

	/**
	 * Handle one request to stop following an identity (#2706).
	 *
	 * The payload has the shape of a subscription request. With an object uuid,
	 * only that object stops following the identity (OpenRegister ends the
	 * subscription of one object, for example when its case closes). With a
	 * schema and no object, that target schema stops. With neither, everything
	 * does. When nothing follows the identity any more, the registry is asked to unsubscribe and the
	 * identity leaves the roster, so a followed BSN or KvK number is kept no
	 * longer than something needs it. When the registry refuses, the identity
	 * stays on the roster, so a later release can try again.
	 *
	 * @param array<string,mixed> $request The request payload, carrying a registry id and an identity value.
	 *
	 * @return bool True when the identity is no longer followed for that target (or at all).
	 *
	 * @spec openspec/specs/registry-subscription-connector/spec.md#requirement-a-subscription-request-is-turned-into-a-live-subscription-req-rsc-002
	 */
	public function release(array $request): bool {
		$subscription = $this->requestOf(request: $request);
		if ($subscription === null) {
			return false;
		}

		if ($subscription->objectUuid !== '') {
			$remaining = $this->roster->removeFollower(
				registryId: $subscription->registryId,
				identity: $subscription->identity,
				objectUuid: $subscription->objectUuid
			);
			if ($remaining !== []) {
				return true;
			}
		} else if ($subscription->schema !== '') {
			$remaining = $this->roster->removeTarget(
				registryId: $subscription->registryId,
				identity: $subscription->identity,
				targetSchema: $this->schemaSlug(schema: $subscription->schema)
			);
			if ($remaining !== []) {
				return true;
			}
		}

		return $this->stopFollowing(subscription: $subscription);
	}//end release()

	/**
	 * Unsubscribe at the registry, then take the identity off the roster.
	 *
	 * @param SubscriptionRequest $subscription The release request.
	 *
	 * @return bool False when the registry is unknown or refused, and the identity stays on the roster.
	 */
	private function stopFollowing(SubscriptionRequest $subscription): bool {
		if (array_key_exists($subscription->identity, $this->roster->identities($subscription->registryId)) === false) {
			return true;
		}

		$provider = $this->registry->get($subscription->registryId);
		if ($provider === null) {
			$this->logger->warning('registry-subscription.release.unknown-registry', ['registry' => $subscription->registryId]);
			return false;
		}

		try {
			$provider->unsubscribe($subscription->identity);
		} catch (Throwable $e) {
			$this->logger->warning(
				'registry-subscription.release.failed',
				['registry' => $subscription->registryId, 'error' => $e->getMessage()]
			);
			return false;
		}

		$this->roster->remove($subscription->registryId, $subscription->identity);
		return true;
	}//end stopFollowing()

	/**
	 * A failed result when the identity is a masked display value, else null.
	 *
	 * A rendered read shows a BSN that needs a reveal as `*****3653`. Subscribed
	 * at the BRP, such a value follows nobody, and the roster would poll it for
	 * good; the requesting app gets the failure back instead.
	 *
	 * @param SubscriptionRequest $subscription The request.
	 *
	 * @return SubscriptionResult|null
	 *
	 * @spec openspec/specs/registry-subscription-connector/spec.md#requirement-a-change-is-posted-in-each-target-schemas-own-property-names-req-rsc-004
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SubscriptionResult is built through its named constructors only
	 */
	private function maskedRefusal(SubscriptionRequest $subscription): ?SubscriptionResult {
		if (str_contains($subscription->identity, '*') === false) {
			return null;
		}

		$this->logger->warning('registry-subscription.request.masked-identity', ['registry' => $subscription->registryId]);

		return SubscriptionResult::failed(
			identity: $subscription->identity,
			error: 'The identity is a masked display value; the requesting app must pass the stored value.'
		);
	}//end maskedRefusal()

	/**
	 * The request's registry, identity and schema, or null (logged) when one of the first two is missing.
	 *
	 * @param array<string, mixed> $request The event payload.
	 *
	 * @return SubscriptionRequest|null
	 *
	 * @spec openspec/specs/registry-subscription-connector/spec.md#requirement-a-subscription-request-is-turned-into-a-live-subscription-req-rsc-002
	 */
	private function requestOf(array $request): ?SubscriptionRequest {
		$registryId = (string)($request['registry'] ?? $request['registryId'] ?? '');
		$identity = (string)($request['identity'] ?? $request['identityValue'] ?? '');

		if ($registryId === '' || $identity === '') {
			$this->logger->warning('registry-subscription.request.incomplete', ['request' => array_keys($request)]);
			return null;
		}

		return new SubscriptionRequest(
			registryId: $registryId,
			identity: $identity,
			schema: (string)($request['schema'] ?? ''),
			objectUuid: (string)($request['objectUuid'] ?? '')
		);
	}//end requestOf()

	/**
	 * Add the live subscription to the roster, with its target schema when one is named.
	 *
	 * @param SubscriptionRequest $subscription The request.
	 * @param SubscriptionResult  $result       The active result.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/registry-subscription-connector/spec.md#requirement-a-subscription-request-is-turned-into-a-live-subscription-req-rsc-002
	 */
	private function remember(SubscriptionRequest $subscription, SubscriptionResult $result): void {
		$this->roster->add($subscription->registryId, $subscription->identity, $result->getReference());
		if ($subscription->objectUuid !== '') {
			$this->roster->addFollower(
				registryId: $subscription->registryId,
				identity: $subscription->identity,
				objectUuid: $subscription->objectUuid
			);
		}

		$this->rememberTarget(subscription: $subscription);
	}//end remember()

	/**
	 * Remember the schema a subscription targets, when it names one.
	 *
	 * @param SubscriptionRequest $subscription The subscription.
	 *
	 * @return void
	 */
	private function rememberTarget(SubscriptionRequest $subscription): void {
		if ($subscription->schema === '') {
			return;
		}

		$this->roster->addTarget(
			registryId: $subscription->registryId,
			identity: $subscription->identity,
			targetSchema: $this->schemaSlug(schema: $subscription->schema)
		);

	}//end rememberTarget()

	/**
	 * Confirm the outcome to the registry.
	 *
	 * A zero-property update carrying only the state is how the connector
	 * confirms, per design D2, until OpenRegister names a dedicated endpoint
	 * for it.
	 *
	 * @param SubscriptionRequest $subscription The request.
	 * @param SubscriptionResult  $result       The result, active or not.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/registry-subscription-connector/spec.md#requirement-a-subscription-request-is-turned-into-a-live-subscription-req-rsc-002
	 */
	private function confirm(SubscriptionRequest $subscription, SubscriptionResult $result): void {
		$this->updateClient->postUpdate(
			$subscription->registryId,
			[
				'identity' => $subscription->identity,
				'properties' => [],
				'eventReference' => $result->getReference(),
				'subscriptionState' => $result->getState(),
				'error' => $result->getError(),
			]
		);
	}//end confirm()

	/**
	 * The slug of the requesting object's schema, which is what a provider's
	 * field map is keyed by. When it does not resolve, the value as given:
	 * that target then receives the source's own names, as before maps.
	 *
	 * @param string $schema The schema id (or slug) from the request.
	 *
	 * @return string The slug, or the value as given.
	 *
	 * @spec openspec/specs/registry-subscription-connector/spec.md#requirement-a-change-is-posted-in-each-target-schemas-own-property-names-req-rsc-004
	 */
	private function schemaSlug(string $schema): string {
		if ($this->schemaMapper === null) {
			return $schema;
		}

		try {
			$slug = (string)($this->schemaMapper->find($schema)?->getSlug() ?? '');
		} catch (Throwable $e) {
			$this->logger->warning(
				'registry-subscription.request.schema-unresolved',
				[
					'schema' => $schema,
					'error' => $e->getMessage(),
				]
			);
			return $schema;
		}

		if ($slug === '') {
			return $schema;
		}

		return $slug;
	}//end schemaSlug()
}//end class

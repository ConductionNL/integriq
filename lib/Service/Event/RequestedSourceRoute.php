<?php

/**
 * Integriq requested-source delivery route.
 *
 * A sibling app that delivers to an address one of ITS records holds (dossiq's
 * ZGW abonnementen: each names a callback URL and an Authorization value)
 * first asks for a Source of that record's own through
 * {@see \OCA\Integriq\Event\SourceRequestedEvent} with a discriminator, then
 * raises a {@see \OCA\Integriq\Event\DeliveryRequestedEvent} whose payload
 * names that Source as `targetSource` and carries the `body` to post. No URL
 * and no credential travels in the payload or the stored CloudEvent: the
 * address and the Authorization live on the Source, where Integriq checked
 * the host when it was created.
 *
 * ONE SUBSCRIPTION ROUTES THEM ALL. The route is an `event_subscription` with
 * `action.kind = requested-source`, created by integriq itself the first time
 * a delivery request names a target Source, so these deliveries go through
 * the pipeline's retry, dead-letter and replay like every other delivery.
 *
 * A TARGET IS ONLY ITS OWNER'S. The Source named must be a Source of its own
 * that the requesting app asked for (its `configuration.requestedBy.app`), so
 * an app cannot make Integriq call a Source an administrator configured, or
 * one another app owns, with that Source's credentials.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Event
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/source-requested-event/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Event;

use InvalidArgumentException;
use OCA\Integriq\EventListener\SourceRequestedListener;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use Throwable;

/**
 * Routes delivery requests that name a Source of its own to that Source.
 *
 * @SuppressWarnings(PHPMD.StaticAccess) -- RegisterSave::options() is the app's one way to build OpenRegister
 * save options (a static value-object factory used by every integriq writer).
 *
 * @spec openspec/specs/source-requested-event/spec.md
 */
class RequestedSourceRoute {

	/**
	 * The action kind of the route's subscription.
	 *
	 * @var string
	 */
	public const ACTION_KIND = 'requested-source';

	/**
	 * The delivery payload key naming the target Source's uuid.
	 *
	 * @var string
	 */
	public const TARGET_KEY = 'targetSource';

	/**
	 * The delivery payload key holding the body to post.
	 *
	 * @var string
	 */
	public const BODY_KEY = 'body';

	/**
	 * The reference of the one subscription integriq keeps for this route.
	 *
	 * @var string
	 */
	public const SUBSCRIPTION_REFERENCE = 'integriq-requested-source-deliveries';

	/**
	 * The CloudEvent type of a delivery request (EventService::DELIVERY_REQUESTED_TYPE).
	 *
	 * @var string
	 */
	private const DELIVERY_TYPE = 'nl.conduction.delivery.requested';

	/**
	 * Constructor.
	 *
	 * @param ORObjectService $objectService Reads and writes the subscription and reads Sources, as the system.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ORObjectService $objectService,
	) {
	}//end __construct()

	/**
	 * Whether a delivery payload names a target Source.
	 *
	 * @param array<string, mixed> $payload The delivery request's payload.
	 *
	 * @return bool True when it does.
	 *
	 * @spec openspec/specs/source-requested-event/spec.md
	 */
	public static function namesTarget(array $payload): bool {
		return is_string($payload[self::TARGET_KEY] ?? null) === true && trim($payload[self::TARGET_KEY]) !== '';
	}//end namesTarget()

	/**
	 * Create the route's subscription when it does not exist yet.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-requested-event/spec.md
	 */
	public function ensureSubscription(): void {
		$found = $this->objectService->findAll(
			config: [
				'filters' => [
					'register' => 'integriq',
					'schema' => 'event_subscription',
					'reference' => self::SUBSCRIPTION_REFERENCE,
				],
			],
			_rbac: false,
			_multitenancy: false
		);
		foreach (($found['results'] ?? $found) as $subscription) {
			if ($subscription instanceof ObjectEntity === true
				&& ($subscription->getObject()['reference'] ?? null) === self::SUBSCRIPTION_REFERENCE
			) {
				return;
			}
		}

		$this->objectService->saveObject(
			object: self::subscription(),
			options: RegisterSave::options(register: 'integriq', schema: 'event_subscription'),
			_rbac: false,
			_multitenancy: false
		);
	}//end ensureSubscription()

	/**
	 * The route's subscription: push, every delivery request that names a target Source.
	 *
	 * @return array<string, mixed> The subscription object.
	 *
	 * @spec openspec/specs/source-requested-event/spec.md
	 */
	public static function subscription(): array {
		return [
			'reference' => self::SUBSCRIPTION_REFERENCE,
			'types' => [self::DELIVERY_TYPE],
			'filters' => [['jsonlogic' => ['!!' => [['var' => 'data.payload.' . self::TARGET_KEY]]]]],
			'style' => 'push',
			'status' => 'active',
			'action' => ['kind' => self::ACTION_KIND],
		];
	}//end subscription()

	/**
	 * The Source and body a stored delivery request goes to.
	 *
	 * @param array<string, mixed> $eventData The stored CloudEvent.
	 *
	 * @return array{source: ObjectEntity, body: mixed} The Source, read raw so its credentials apply, and the body.
	 *
	 * @throws InvalidArgumentException When the request names no Source the requesting app owns: a configuration
	 *                                  error that a retry does not fix.
	 *
	 * @spec openspec/specs/source-requested-event/spec.md
	 */
	public function target(array $eventData): array {
		$payload = (array)($eventData['data']['payload'] ?? []);
		$sourceApp = (string)($eventData['data']['delivery']['sourceApp'] ?? '');
		if (self::namesTarget(payload: $payload) === false || $sourceApp === '') {
			throw new InvalidArgumentException('the delivery names no target Source and requesting app');
		}

		$sourceId = trim((string)$payload[self::TARGET_KEY]);
		$source = $this->source(sourceId: $sourceId);
		$owner = (array)($source->getObject()['configuration'][SourceRequestedListener::OWNER_KEY] ?? []);
		if (($owner['app'] ?? null) !== $sourceApp) {
			throw new InvalidArgumentException('the Source ' . $sourceId . ' is not a Source of its own of ' . $sourceApp);
		}

		if (($source->getObject()['isEnabled'] ?? true) === false) {
			throw new InvalidArgumentException('the Source ' . $sourceId . ' is disabled');
		}

		return ['source' => $source, 'body' => ($payload[self::BODY_KEY] ?? [])];
	}//end target()

	/**
	 * Read a Source raw, as the system, so its write-only Authorization is there for the call.
	 *
	 * @param string $sourceId The Source uuid.
	 *
	 * @return ObjectEntity The Source.
	 *
	 * @throws InvalidArgumentException When there is no such Source.
	 */
	private function source(string $sourceId): ObjectEntity {
		try {
			$source = $this->objectService->find(
				id: $sourceId,
				options: new ObjectFindOptions(register: 'integriq', schema: 'source', render: false),
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable $e) {
			$source = null;
		}

		if ($source instanceof ObjectEntity === false) {
			throw new InvalidArgumentException('the Source ' . $sourceId . ' does not exist');
		}

		return $source;
	}//end source()
}//end class

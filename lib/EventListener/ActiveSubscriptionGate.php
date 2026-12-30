<?php

/**
 * The cached answer to whether any outbound event subscription is active.
 *
 * @category Service
 * @package  OCA\Integriq\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/archive/2026-07-14-outbound-webhooks-activation/tasks.md#task-3
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener;

use OCA\Integriq\Service\EventServiceInterface;
use OCP\ICache;
use OCP\ICacheFactory;

/**
 * The cloud-event listener runs on every OpenRegister object write and first
 * asks whether any event subscription is active at all. That answer is read
 * once and kept in the distributed cache for a minute, and dropped at once
 * when an event subscription is saved or deleted, so a write on an instance
 * without subscriptions costs no database query.
 *
 * @spec openspec/changes/archive/2026-07-14-outbound-webhooks-activation/tasks.md#task-3
 */
class ActiveSubscriptionGate {

	/**
	 * The cache key of the answer.
	 *
	 * @var string
	 */
	private const ANSWER_KEY = 'any-active';

	/**
	 * How long the answer is kept, in seconds.
	 *
	 * @var integer
	 */
	private const ANSWER_TTL = 60;

	/**
	 * The cache the answer lives in.
	 *
	 * @var ICache
	 */
	private readonly ICache $cache;

	/**
	 * Constructor.
	 *
	 * @param EventServiceInterface $eventService Reads the subscriptions.
	 * @param ICacheFactory         $cacheFactory The distributed cache.
	 */
	public function __construct(
		private readonly EventServiceInterface $eventService,
		ICacheFactory $cacheFactory,
	) {
		$this->cache = $cacheFactory->createDistributed('integriq-event-subscriptions');
	}//end __construct()

	/**
	 * Whether at least one event subscription is active.
	 *
	 * @return bool The cached answer, read from OpenRegister when it is not cached.
	 *
	 * @spec openspec/changes/archive/2026-07-14-outbound-webhooks-activation/tasks.md#task-3
	 */
	public function anyActive(): bool {
		$cached = $this->cache->get(self::ANSWER_KEY);
		if ($cached === 'yes' || $cached === 'no') {
			return $cached === 'yes';
		}

		$active = $this->eventService->hasActiveSubscriptions();
		$answer = 'no';
		if ($active === true) {
			$answer = 'yes';
		}

		$this->cache->set(self::ANSWER_KEY, $answer, self::ANSWER_TTL);
		return $active;
	}//end anyActive()

	/**
	 * Drop the cached answer, so the next question reads the subscriptions again.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-07-14-outbound-webhooks-activation/tasks.md#task-3
	 */
	public function forget(): void {
		$this->cache->remove(self::ANSWER_KEY);
	}//end forget()

	/**
	 * Whether an object's data has the shape of an event subscription.
	 *
	 * @param array $data The object's data.
	 *
	 * @return bool True for an event subscription, whose save changes the answer.
	 *
	 * @spec openspec/changes/archive/2026-07-14-outbound-webhooks-activation/tasks.md#task-3
	 */
	public function isSubscription(array $data): bool {
		return array_key_exists('sink', $data) === true
			&& array_key_exists('protocol', $data) === true;
	}//end isSubscription()
}//end class

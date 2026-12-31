<?php

/**
 * Which identities integriq currently follows, and nothing about them.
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

use OCA\Integriq\Service\Lock\LockPath;
use OCP\IAppConfig;
use OCP\Lock\ILockingProvider;

/**
 * The poll job has to know whom to ask about. It holds identity values and
 * subscription references only: the person or the company stays in
 * OpenRegister, which is the whole point of superseding the store-and-copy
 * design.
 *
 * Both maps are keyed by a followed BSN or KvK number. They are stored lazy,
 * so Nextcloud does not load them on every request, and sensitive, so
 * `occ config:list` and the admin UI do not print them. Reads ask for lazy
 * values, which also returns a value an older release stored eagerly.
 *
 * Every write is a read-modify-write of one blob. It runs under an exclusive
 * lock per registry and re-reads the stored value inside it, so two
 * subscriptions handled at the same moment both stay (#2706).
 *
 * @spec openspec/specs/registry-subscription-connector/spec.md#requirement-a-polled-change-is-posted-to-openregister-not-stored-locally-req-rsc-003
 */
class SubscriptionRoster implements SubscriptionRosterInterface {
	/**
	 * App id for app-config reads and writes.
	 */
	public const APP_ID = 'integriq';

	/**
	 * App-config key prefix holding the roster per registry.
	 */
	public const KEY_PREFIX = 'registry_subscription.roster.';

	/**
	 * App-config key prefix holding, per registry, which target schemas follow
	 * each identity. A key of its own, so the roster above keeps its shape.
	 */
	public const TARGETS_PREFIX = 'registry_subscription.targets.';

	/**
	 * App-config key prefix holding, per registry, which objects follow each
	 * identity, so the last one to end its subscription ends the following.
	 */
	public const FOLLOWERS_PREFIX = 'registry_subscription.followers.';

	/**
	 * Lock path prefix, one lock per registry.
	 */
	private const LOCK_PREFIX = 'integriq/registry-subscription/';

	/**
	 * Constructor.
	 *
	 * @param IAppConfig            $appConfig       App configuration store.
	 * @param ILockingProvider|null $lockingProvider Serialises writes across requests; null writes unlocked.
	 */
	public function __construct(
		private readonly IAppConfig $appConfig,
		private readonly ?ILockingProvider $lockingProvider = null,
	) {
	}//end __construct()

	/**
	 * The identities currently followed for a registry.
	 *
	 * @param string $registryId Registry id.
	 *
	 * @return array<string,string> Identity value to subscription reference.
	 *
	 * @spec openspec/specs/registry-subscription-connector/spec.md
	 */
	public function identities(string $registryId): array {
		$raw = $this->appConfig->getValueString(self::APP_ID, (self::KEY_PREFIX . $registryId), '{}', lazy: true);
		$decoded = json_decode($raw, true);

		if (is_array($decoded) === true) {
			return $decoded;
		}

		return [];
	}//end identities()

	/**
	 * Record an identity as followed.
	 *
	 * @param string $registryId Registry id.
	 * @param string $identity The identity value.
	 * @param string $reference The registry's own subscription reference.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/registry-subscription-connector/spec.md
	 */
	public function add(string $registryId, string $identity, string $reference = ''): void {
		$this->locked(
			registryId: $registryId,
			write: function () use ($registryId, $identity, $reference): void {
				$roster = $this->identities(registryId: $registryId);
				$roster[$identity] = $reference;
				$this->store(registryId: $registryId, roster: $roster);
			}
		);
	}//end add()

	/**
	 * Stop following an identity.
	 *
	 * @param string $registryId Registry id.
	 * @param string $identity The identity value.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/registry-subscription-connector/spec.md
	 */
	public function remove(string $registryId, string $identity): void {
		$this->locked(
			registryId: $registryId,
			write: function () use ($registryId, $identity): void {
				$roster = $this->identities(registryId: $registryId);
				unset($roster[$identity]);
				$this->store(registryId: $registryId, roster: $roster);
				$this->forgetInLists(registryId: $registryId, identity: $identity);
			}
		);
	}//end remove()

	/**
	 * Drop an identity's target and follower lists. Runs inside the roster lock.
	 *
	 * @param string $registryId The registry.
	 * @param string $identity   The identity removed from the roster.
	 *
	 * @return void
	 */
	private function forgetInLists(string $registryId, string $identity): void {
		foreach ([self::TARGETS_PREFIX, self::FOLLOWERS_PREFIX] as $prefix) {
			$lists = $this->allLists(key: ($prefix . $registryId));
			unset($lists[$identity]);
			$this->storeJson(key: ($prefix . $registryId), value: $lists);
		}

	}//end forgetInLists()

	/**
	 * The target schema slugs that follow one identity.
	 *
	 * @param string $registryId Registry id.
	 * @param string $identity The identity value.
	 *
	 * @return array<int,string> Target schema slugs, in the order they were recorded.
	 *
	 * @spec openspec/specs/registry-subscription-connector/spec.md#requirement-a-change-is-posted-in-each-target-schemas-own-property-names-req-rsc-004
	 */
	public function targets(string $registryId, string $identity): array {
		return $this->listOf(key: (self::TARGETS_PREFIX . $registryId), identity: $identity);
	}//end targets()

	/**
	 * The uuids of the objects that follow one identity.
	 *
	 * @param string $registryId Registry id.
	 * @param string $identity   The identity value.
	 *
	 * @return array<int,string> Object uuids, in the order they were recorded.
	 *
	 * @spec openspec/specs/registry-subscription-connector/spec.md#requirement-a-subscription-request-is-turned-into-a-live-subscription-req-rsc-002
	 */
	public function followers(string $registryId, string $identity): array {
		return $this->listOf(key: (self::FOLLOWERS_PREFIX . $registryId), identity: $identity);
	}//end followers()

	/**
	 * Record that an object follows an identity. Recording it twice keeps one entry.
	 *
	 * @param string $registryId Registry id.
	 * @param string $identity   The identity value.
	 * @param string $objectUuid The following object's uuid.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/registry-subscription-connector/spec.md#requirement-a-subscription-request-is-turned-into-a-live-subscription-req-rsc-002
	 */
	public function addFollower(string $registryId, string $identity, string $objectUuid): void {
		$this->addToList(registryId: $registryId, prefix: self::FOLLOWERS_PREFIX, identity: $identity, entry: $objectUuid);
	}//end addFollower()

	/**
	 * Record that an object no longer follows an identity.
	 *
	 * @param string $registryId Registry id.
	 * @param string $identity   The identity value.
	 * @param string $objectUuid The object's uuid.
	 *
	 * @return array<int,string> The uuids of the objects that still follow the identity.
	 *
	 * @spec openspec/specs/registry-subscription-connector/spec.md#requirement-a-subscription-request-is-turned-into-a-live-subscription-req-rsc-002
	 */
	public function removeFollower(string $registryId, string $identity, string $objectUuid): array {
		return $this->removeFromList(registryId: $registryId, prefix: self::FOLLOWERS_PREFIX, identity: $identity, entry: $objectUuid);
	}//end removeFollower()

	/**
	 * Record that a target schema follows an identity. Recording it twice
	 * keeps one entry.
	 *
	 * @param string $registryId Registry id.
	 * @param string $identity The identity value.
	 * @param string $targetSchema The target schema's slug.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/registry-subscription-connector/spec.md#requirement-a-change-is-posted-in-each-target-schemas-own-property-names-req-rsc-004
	 */
	public function addTarget(string $registryId, string $identity, string $targetSchema): void {
		$this->addToList(registryId: $registryId, prefix: self::TARGETS_PREFIX, identity: $identity, entry: $targetSchema);
	}//end addTarget()

	/**
	 * Record that a target schema no longer follows an identity.
	 *
	 * The identity itself stays on the roster: whether to stop following it is
	 * the caller's decision, made on the targets this returns.
	 *
	 * @param string $registryId   Registry id.
	 * @param string $identity     The identity value.
	 * @param string $targetSchema The target schema's slug.
	 *
	 * @return array<int,string> The target schema slugs that still follow the identity.
	 *
	 * @spec openspec/specs/registry-subscription-connector/spec.md#requirement-a-change-is-posted-in-each-target-schemas-own-property-names-req-rsc-004
	 */
	public function removeTarget(string $registryId, string $identity, string $targetSchema): array {
		return $this->removeFromList(registryId: $registryId, prefix: self::TARGETS_PREFIX, identity: $identity, entry: $targetSchema);
	}//end removeTarget()

	/**
	 * Add one entry to an identity's list under a key prefix, once.
	 *
	 * @param string $registryId Registry id.
	 * @param string $prefix     The key prefix of the list map.
	 * @param string $identity   The identity value.
	 * @param string $entry      The entry to add.
	 *
	 * @return void
	 */
	private function addToList(string $registryId, string $prefix, string $identity, string $entry): void {
		if ($entry === '') {
			return;
		}

		$key = ($prefix . $registryId);
		$this->locked(
			registryId: $registryId,
			write: function () use ($key, $identity, $entry): void {
				$current = $this->listOf(key: $key, identity: $identity);
				if (in_array($entry, $current, true) === true) {
					return;
				}

				$lists = $this->allLists(key: $key);
				$lists[$identity] = [...$current, $entry];
				$this->storeJson(key: $key, value: $lists);
			}
		);
	}//end addToList()

	/**
	 * Take one entry off an identity's list under a key prefix.
	 *
	 * @param string $registryId Registry id.
	 * @param string $prefix     The key prefix of the list map.
	 * @param string $identity   The identity value.
	 * @param string $entry      The entry to remove.
	 *
	 * @return array<int,string> The entries left.
	 */
	private function removeFromList(string $registryId, string $prefix, string $identity, string $entry): array {
		$key = ($prefix . $registryId);
		$remaining = [];
		$this->locked(
			registryId: $registryId,
			write: function () use ($key, $identity, $entry, &$remaining): void {
				$current = $this->listOf(key: $key, identity: $identity);
				$remaining = array_values(array_diff($current, [$entry]));
				if ($remaining === $current) {
					return;
				}

				$lists = $this->allLists(key: $key);
				unset($lists[$identity]);
				if ($remaining !== []) {
					$lists[$identity] = $remaining;
				}

				$this->storeJson(key: $key, value: $lists);
			}
		);

		return $remaining;
	}//end removeFromList()

	/**
	 * One identity's list under a key.
	 *
	 * @param string $key      The app-config key of the list map.
	 * @param string $identity The identity value.
	 *
	 * @return array<int,string>
	 */
	private function listOf(string $key, string $identity): array {
		$list = ($this->allLists(key: $key)[$identity] ?? []);
		if (is_array($list) === false) {
			return [];
		}

		return array_values(array_map('strval', $list));
	}//end listOf()

	/**
	 * Run one read-modify-write under the registry's exclusive lock.
	 *
	 * The app config is cached per process, so the cache is dropped inside the
	 * lock: the write then starts from what another request stored last.
	 *
	 * @param string   $registryId Registry id.
	 * @param callable $write      The read-modify-write.
	 *
	 * @return void
	 */
	private function locked(string $registryId, callable $write): void {
		$path = (new LockPath())->forId(prefix: self::LOCK_PREFIX, id: $registryId);
		$this->lockingProvider?->acquireLock($path, ILockingProvider::LOCK_EXCLUSIVE);
		try {
			$this->appConfig->clearCache();
			$write();
		} finally {
			$this->lockingProvider?->releaseLock($path, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}//end locked()

	/**
	 * Every identity's list under one key.
	 *
	 * @param string $key The app-config key of the list map.
	 *
	 * @return array<string,mixed> Identity value to list.
	 */
	private function allLists(string $key): array {
		$raw = $this->appConfig->getValueString(self::APP_ID, $key, '{}', lazy: true);
		$decoded = json_decode($raw, true);

		if (is_array($decoded) === true) {
			return $decoded;
		}

		return [];
	}//end allLists()

	/**
	 * Persist a JSON value under an app-config key.
	 *
	 * @param string $key The key.
	 * @param array<string,mixed> $value The value.
	 *
	 * @return void
	 */
	private function storeJson(string $key, array $value): void {
		$encoded = json_encode($value);
		if ($encoded === false) {
			$encoded = '{}';
		}

		$this->appConfig->setValueString(self::APP_ID, $key, $encoded, lazy: true, sensitive: true);
	}//end storeJson()

	/**
	 * Persist a roster.
	 *
	 * @param string $registryId Registry id.
	 * @param array<string,string> $roster The roster.
	 *
	 * @return void
	 */
	private function store(string $registryId, array $roster): void {
		$encoded = json_encode($roster);
		if ($encoded === false) {
			$encoded = '{}';
		}

		$this->appConfig->setValueString(
			self::APP_ID,
			(self::KEY_PREFIX . $registryId),
			$encoded,
			lazy: true,
			sensitive: true
		);
	}//end store()
}//end class

<?php

/**
 * The cached set of register/schema pairs that an Integriq synchronization follows.
 *
 * @category Service
 * @package  OCA\Integriq\EventListener\Synchronization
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
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-synchronization-orchestration-and-direction-routing-req-001
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener\Synchronization;

use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\ICache;
use OCP\ICacheFactory;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Every OpenRegister object write in any app reaches Integriq's object
 * listeners. Most of those objects are synchronised by nothing, so the
 * listeners first ask this index, which answers from a cached set of the
 * register/schema pairs that a synchronization reads from (its `sourceId`)
 * or is triggered by (the keys of `sourceConfig.triggerFromRelatedObjects`).
 * An object outside that set costs no database query. The delete guard asks
 * the same index whether a source can own an object at all: only an object
 * in a pair a synchronization reads from or writes to (its `targetId`, by
 * slug or by id) can be.
 *
 * The set lives in the distributed cache for a minute and is dropped at once
 * when a synchronization is saved or deleted. When it cannot be read, every
 * pair counts as followed, so a failure never skips a synchronization.
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-synchronization-orchestration-and-direction-routing-req-001
 */
class SyncedPairIndex {

	/**
	 * The cache key of the pair set.
	 *
	 * @var string
	 */
	private const PAIRS_KEY = 'synced-pairs';

	/**
	 * How long the pair set is kept, in seconds.
	 *
	 * @var integer
	 */
	private const PAIRS_TTL = 60;

	/**
	 * The most synchronizations read to build the set.
	 *
	 * @var integer
	 */
	private const READ_LIMIT = 10000;

	/**
	 * The cache the pair set lives in.
	 *
	 * @var ICache
	 */
	private readonly ICache $cache;

	/**
	 * The pair sets as read in this request, or null before the first read.
	 *
	 * `followed` holds the pairs a synchronization reads from or is triggered
	 * by; `guarded` adds the pairs it writes to, by slug and by id, and
	 * `guardedComplete` is false when a slug could not be resolved.
	 *
	 * @var array{followed: array<string, true>, guarded: array<string, true>, guardedComplete: bool}|null
	 */
	private ?array $pairs = null;

	/**
	 * Constructor.
	 *
	 * @param OrObjectService    $orObjectService The OpenRegister object service.
	 * @param ICacheFactory      $cacheFactory    The distributed cache.
	 * @param LoggerInterface    $logger          The logger.
	 * @param SynchronizationTargetIds $targetIds Resolves a target named by slug to its ids.
	 */
	public function __construct(
		private readonly OrObjectService $orObjectService,
		ICacheFactory $cacheFactory,
		private readonly LoggerInterface $logger,
		private readonly SynchronizationTargetIds $targetIds,
	) {
		$this->cache = $cacheFactory->createDistributed('integriq-synced-pairs');
	}//end __construct()

	/**
	 * Whether any synchronization reads from or is triggered by a register/schema pair.
	 *
	 * @param string|int|null $register The object's register.
	 * @param string|int|null $schema   The object's schema.
	 *
	 * @return bool False only when the pair is certainly followed by nothing.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-synchronization-orchestration-and-direction-routing-req-001
	 */
	public function follows(string|int|null $register, string|int|null $schema): bool {
		if ($register === null || $schema === null) {
			return false;
		}

		$pairs = $this->pairs();
		if ($pairs === null) {
			return true;
		}

		return isset($pairs['followed']["$register/$schema"]);
	}//end follows()

	/**
	 * Whether an object in a register/schema pair can be owned by a source.
	 *
	 * A record is source-owned only through a synchronization that reads from
	 * or writes to its pair, so the delete guard need not look up an object
	 * outside every such pair.
	 *
	 * @param string|int|null $register The object's register.
	 * @param string|int|null $schema   The object's schema.
	 *
	 * @return bool False only when no synchronization can own the object.
	 *
	 * @spec openspec/specs/source-owned-records/spec.md#requirement-a-local-delete-of-a-source-owned-record-is-refused-unless-somebody-says-why-req-sor-005
	 */
	public function mayOwn(string|int|null $register, string|int|null $schema): bool {
		$pairs = $this->pairs();
		if ($this->knowsEveryOwner(pairs: $pairs) === false || $register === null || $schema === null) {
			return true;
		}

		$key = "$register/$schema";
		return isset($pairs['guarded'][$key]) || isset($pairs['followed'][$key]);
	}//end mayOwn()

	/**
	 * Whether the pair set names every pair a source can own records in.
	 *
	 * @param array|null $pairs The pair set, or null when it could not be read.
	 *
	 * @return bool False when it could not be read or a target could not be resolved.
	 */
	private function knowsEveryOwner(?array $pairs): bool {
		return $pairs !== null && $pairs['guardedComplete'] === true;
	}//end knowsEveryOwner()

	/**
	 * Drop the cached set, so the next question reads the synchronizations again.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-synchronization-orchestration-and-direction-routing-req-001
	 */
	public function forget(): void {
		$this->pairs = null;
		$this->cache->remove(self::PAIRS_KEY);
	}//end forget()

	/**
	 * Whether an object's data has the shape of a synchronization.
	 *
	 * @param array $data The object's data.
	 *
	 * @return bool True for a synchronization, whose save changes the pair set.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-synchronization-orchestration-and-direction-routing-req-001
	 */
	public function isSynchronization(array $data): bool {
		return array_key_exists('sourceType', $data) === true
			&& array_key_exists('targetType', $data) === true;
	}//end isSynchronization()

	/**
	 * The register/schema pairs that a list of synchronizations follows.
	 *
	 * @param array $synchronizations The synchronizations, as arrays.
	 *
	 * @return array<string, true> The pairs, as `register/schema` keys.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-synchronization-orchestration-and-direction-routing-req-001
	 */
	public static function pairsOf(array $synchronizations): array {
		$pairs = [];
		foreach ($synchronizations as $synchronization) {
			if (is_array($synchronization) === false) {
				continue;
			}

			foreach (self::keysOf(synchronization: $synchronization) as $key) {
				$pairs[$key] = true;
			}
		}

		return $pairs;
	}//end pairsOf()

	/**
	 * The pair keys one synchronization follows: its source and its related-object triggers.
	 *
	 * @param array $synchronization One synchronization.
	 *
	 * @return array<int, string> The non-empty keys.
	 */
	private static function keysOf(array $synchronization): array {
		$keys = [($synchronization['sourceId'] ?? null)];
		$triggers = ($synchronization['sourceConfig']['triggerFromRelatedObjects'] ?? null);
		if (is_array($triggers) === true) {
			$keys = array_merge($keys, array_keys($triggers));
		}

		return array_values(array_filter($keys, static fn ($key): bool => is_string($key) === true && $key !== ''));
	}//end keysOf()

	/**
	 * The register/schema pairs that a list of synchronizations writes to.
	 *
	 * @param array $synchronizations The synchronizations, as arrays.
	 *
	 * @return list<string> The `targetId` values that name a register/schema pair.
	 *
	 * @spec openspec/specs/source-owned-records/spec.md#requirement-a-local-delete-of-a-source-owned-record-is-refused-unless-somebody-says-why-req-sor-005
	 */
	public static function targetsOf(array $synchronizations): array {
		$targets = [];
		foreach ($synchronizations as $synchronization) {
			if (is_array($synchronization) === false) {
				continue;
			}

			$targetId = ($synchronization['targetId'] ?? null);
			if (is_string($targetId) === true && substr_count($targetId, '/') === 1) {
				$targets[$targetId] = $targetId;
			}
		}

		return array_values($targets);
	}//end targetsOf()

	/**
	 * The pair sets, from this request, the cache or OpenRegister.
	 *
	 * @return array{followed: array<string, true>, guarded: array<string, true>, guardedComplete: bool}|null Null when unreadable.
	 */
	private function pairs(): ?array {
		if ($this->pairs === null) {
			$this->pairs = ($this->cached() ?? $this->readAndCache());
		}

		return $this->pairs;
	}//end pairs()

	/**
	 * The pair set from the distributed cache, or null when it holds none.
	 *
	 * @return array|null The cached pair set.
	 */
	private function cached(): ?array {
		$cached = $this->cache->get(self::PAIRS_KEY);
		if (is_array($cached) === true && isset($cached['followed'], $cached['guarded'], $cached['guardedComplete']) === true) {
			return $cached;
		}

		return null;
	}//end cached()

	/**
	 * Read the pair set and keep it in the distributed cache; a failed read is not cached.
	 *
	 * @return array|null The pair set, or null when it could not be read.
	 */
	private function readAndCache(): ?array {
		$read = $this->read();
		if ($read !== null) {
			$this->cache->set(self::PAIRS_KEY, $read, self::PAIRS_TTL);
		}

		return $read;
	}//end readAndCache()

	/**
	 * Read the pair sets from the synchronizations stored in OpenRegister.
	 *
	 * @return array{followed: array<string, true>, guarded: array<string, true>, guardedComplete: bool}|null Null when the read failed.
	 */
	private function read(): ?array {
		try {
			$synchronizations = $this->synchronizations();
		} catch (DoesNotExistException $e) {
			// No synchronization store on this instance: nothing is followed.
			return ['followed' => [], 'guarded' => [], 'guardedComplete' => true];
		} catch (Throwable $e) {
			$message = 'integriq could not read its synchronizations; every object write is checked in full: ' . $e->getMessage();
			$this->logger->warning($message, ['exception' => $e]);
			return null;
		}

		$followed = ['followed' => self::pairsOf(synchronizations: $synchronizations)];
		return $followed + $this->guardedPairs(targets: self::targetsOf(synchronizations: $synchronizations));
	}//end read()

	/**
	 * The stored synchronizations of every organisation, as arrays.
	 *
	 * @return array<int, mixed> The synchronizations.
	 */
	private function synchronizations(): array {
		$matches = $this->orObjectService->findAll(
			config: ['filters' => ['register' => 'integriq', 'schema' => 'synchronization'], 'limit' => self::READ_LIMIT],
			// Engine read across every organisation: the pair set is cached under one key for all of
			// them, so it must not depend on whose request fills it.
			_rbac: false,
			_multitenancy: false
		);
		$synchronizations = self::asArrays(objects: array_values(($matches['results'] ?? $matches)));
		if (count($synchronizations) >= self::READ_LIMIT) {
			$this->logger->warning('integriq read ' . self::READ_LIMIT . ' synchronizations, its limit; pairs of any beyond it are not followed');
		}

		return $synchronizations;
	}//end synchronizations()

	/**
	 * The objects as arrays, serialising those that are entities.
	 *
	 * @param array<int, mixed> $objects The found objects.
	 *
	 * @return array<int, mixed> The objects as arrays.
	 */
	private static function asArrays(array $objects): array {
		$arrays = [];
		foreach ($objects as $object) {
			if ($object instanceof \JsonSerializable) {
				$object = $object->jsonSerialize();
			}

			$arrays[] = $object;
		}

		return $arrays;
	}//end asArrays()

	/**
	 * The target pairs by their stored form and by register and schema id.
	 *
	 * @param list<string> $targets The `register/schema` targets, by slug or id.
	 *
	 * @return array{guarded: array<string, true>, guardedComplete: bool} The pairs, and whether every slug resolved.
	 */
	private function guardedPairs(array $targets): array {
		$guarded = [];
		$complete = true;
		foreach ($targets as $target) {
			$guarded[$target] = true;
			$ids = $this->targetIds->idsOf(target: $target);
			// Null: not resolved, so the set is incomplete. Empty: the register or schema does not exist here.
			if ($ids === null) {
				$complete = false;
			} else if ($ids !== '') {
				$guarded[$ids] = true;
			}
		}

		return ['guarded' => $guarded, 'guardedComplete' => $complete];
	}//end guardedPairs()

}//end class

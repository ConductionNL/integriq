<?php

/**
 * The cached set of register/schema pairs that an Integriq synchronization follows.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Synchronization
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

namespace OCA\Integriq\Service\Synchronization;

use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\ICache;
use OCP\ICacheFactory;
use Psr\Log\LoggerInterface;

/**
 * Every OpenRegister object write in any app reaches Integriq's object
 * listeners. Most of those objects are synchronised by nothing, so the
 * listeners first ask this index, which answers from a cached set of the
 * register/schema pairs that a synchronization reads from (its `sourceId`)
 * or is triggered by (the keys of `sourceConfig.triggerFromRelatedObjects`).
 * An object outside that set costs no database query.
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
	 * The pair set as read in this request, or null before the first read.
	 *
	 * @var array<string, true>|null
	 */
	private ?array $pairs = null;

	/**
	 * Constructor.
	 *
	 * @param OrObjectService $orObjectService The OpenRegister object service.
	 * @param ICacheFactory   $cacheFactory    The distributed cache.
	 * @param LoggerInterface $logger          The logger.
	 */
	public function __construct(
		private readonly OrObjectService $orObjectService,
		ICacheFactory $cacheFactory,
		private readonly LoggerInterface $logger,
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

		return isset($pairs["$register/$schema"]);
	}//end follows()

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

			$sourceId = ($synchronization['sourceId'] ?? null);
			if (is_string($sourceId) === true && $sourceId !== '') {
				$pairs[$sourceId] = true;
			}

			$triggers = ($synchronization['sourceConfig']['triggerFromRelatedObjects'] ?? null);
			if (is_array($triggers) === false) {
				continue;
			}

			foreach (array_keys($triggers) as $relatedSourceId) {
				if (is_string($relatedSourceId) === true && $relatedSourceId !== '') {
					$pairs[$relatedSourceId] = true;
				}
			}
		}//end foreach

		return $pairs;
	}//end pairsOf()

	/**
	 * The pair set, from this request, the cache or OpenRegister.
	 *
	 * @return array<string, true>|null The pairs; null when they could not be read.
	 */
	private function pairs(): ?array {
		if ($this->pairs !== null) {
			return $this->pairs;
		}

		$cached = $this->cache->get(self::PAIRS_KEY);
		if (is_array($cached) === true) {
			$this->pairs = $cached;
			return $cached;
		}

		$read = $this->read();
		if ($read === null) {
			return null;
		}

		$this->pairs = $read;
		$this->cache->set(self::PAIRS_KEY, $read, self::PAIRS_TTL);
		return $read;
	}//end pairs()

	/**
	 * Read the pair set from the synchronizations stored in OpenRegister.
	 *
	 * @return array<string, true>|null The pairs; null when the read failed.
	 */
	private function read(): ?array {
		try {
			$matches = $this->orObjectService->findAll(
				config: [
					'filters' => ['register' => 'integriq', 'schema' => 'synchronization'],
					'limit'   => self::READ_LIMIT,
				],
				// Engine read: the writing user need not see the synchronizations.
				_rbac: false
			);
		} catch (DoesNotExistException $e) {
			// No synchronization store on this instance: nothing is followed.
			return [];
		} catch (\Throwable $e) {
			$this->logger->warning(
				'integriq could not read its synchronizations; every object write is checked in full: ' . $e->getMessage(),
				['exception' => $e]
			);
			return null;
		}

		$synchronizations = [];
		foreach (array_values(($matches['results'] ?? $matches)) as $object) {
			if ($object instanceof \JsonSerializable) {
				$object = $object->jsonSerialize();
			}

			$synchronizations[] = $object;
		}

		return self::pairsOf(synchronizations: $synchronizations);
	}//end read()
}//end class

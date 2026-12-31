<?php

/**
 * Remembers which webhook deliveries the sync has processed.
 *
 * @category Service
 * @package  OCA\Integriq\Service\IssueTrackerSync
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

namespace OCA\Integriq\Service\IssueTrackerSync;

use OCP\ICache;
use OCP\ICacheFactory;

/**
 * The `X-GitHub-Delivery` ids the sync has processed, in the distributed cache for a week, so a
 * redelivery changes nothing (REQ-ITS-007). GitHub redelivers within hours; a week leaves margin.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
 */
final class ProcessedDeliveries {
	/**
	 * How long a processed id is remembered, in seconds.
	 */
	public const TTL = 604800;

	/**
	 * The cache.
	 *
	 * @var ICache
	 */
	private readonly ICache $cache;

	/**
	 * Constructor.
	 *
	 * @param ICacheFactory $cacheFactory The cache factory.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
	 */
	public function __construct(ICacheFactory $cacheFactory) {
		// Without memcache.distributed the distributed cache is a NullCache that forgets every id;
		// a single server with only a local cache (APCu) still keeps them there.
		$this->cache = self::pick(cacheFactory: $cacheFactory);
	}//end __construct()

	/**
	 * The distributed cache, or the local one when only a local cache is configured.
	 *
	 * @param ICacheFactory $cacheFactory The cache factory.
	 *
	 * @return ICache
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
	 */
	private static function pick(ICacheFactory $cacheFactory): ICache {
		$name = 'integriq-issue-sync-deliveries';
		if ($cacheFactory->isAvailable() === false && $cacheFactory->isLocalCacheAvailable() === true) {
			return $cacheFactory->createLocal($name);
		}

		return $cacheFactory->createDistributed($name);
	}//end pick()

	/**
	 * Whether a delivery was processed before. An empty id never was.
	 *
	 * @param string $deliveryId The delivery id.
	 *
	 * @return boolean
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
	 */
	public function seen(string $deliveryId): bool {
		return $deliveryId !== '' && $this->cache->get($deliveryId) !== null;
	}//end seen()

	/**
	 * Record a processed delivery.
	 *
	 * @param string $deliveryId The delivery id.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
	 */
	public function record(string $deliveryId): void {
		if ($deliveryId !== '') {
			$this->cache->set($deliveryId, 1, self::TTL);
		}
	}//end record()
}//end class

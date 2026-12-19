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
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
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
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
	 */
	public function __construct(ICacheFactory $cacheFactory) {
		$this->cache = $cacheFactory->createDistributed('integriq-issue-sync-deliveries');
	}//end __construct()

	/**
	 * Whether a delivery was processed before. An empty id never was.
	 *
	 * @param string $deliveryId The delivery id.
	 *
	 * @return boolean
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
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
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
	 */
	public function record(string $deliveryId): void {
		if ($deliveryId !== '') {
			$this->cache->set($deliveryId, 1, self::TTL);
		}
	}//end record()
}//end class

<?php

/**
 * Remembers Jira webhook deliveries, so a retried delivery is handled once.
 *
 * @category Service
 * @package  OCA\Integriq\Service\JiraTempoSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\JiraTempoSync;

use OCP\ICache;
use OCP\ICacheFactory;

/**
 * Jira retries a delivery with the same `X-Atlassian-Webhook-Identifier`.
 * The first delivery of an identifier is handled; a repeat within the window
 * is acknowledged and dropped. The window is a day, well past Jira's retries.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
 */
final class JiraWebhookDeliveries {
	/**
	 * How long an identifier is remembered, in seconds.
	 */
	public const WINDOW = 86400;

	/**
	 * The cache that holds the identifiers.
	 *
	 * @var ICache
	 */
	private readonly ICache $cache;

	/**
	 * Constructor.
	 *
	 * @param ICacheFactory $cacheFactory The cache factory.
	 */
	public function __construct(ICacheFactory $cacheFactory) {
		$this->cache = $cacheFactory->createDistributed('integriq-jira-webhook');
	}//end __construct()

	/**
	 * Whether this is the first delivery with this identifier; records it.
	 *
	 * @param string $deliveryId The `X-Atlassian-Webhook-Identifier` header.
	 *
	 * @return bool False for a repeat or a delivery without an identifier.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function firstTime(string $deliveryId): bool {
		$deliveryId = trim($deliveryId);
		if ($deliveryId === '') {
			return false;
		}

		$key = hash('sha256', $deliveryId);
		if ($this->cache->hasKey($key) === true) {
			return false;
		}

		$this->cache->set($key, 1, self::WINDOW);
		return true;
	}//end firstTime()
}//end class

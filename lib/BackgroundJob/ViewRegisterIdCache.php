<?php

/**
 * The vng-gemma register id, kept in the distributed cache for the view-delete cascade.
 *
 * @category BackgroundJob
 * @package  OCA\Integriq\BackgroundJob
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
 * @spec openspec/specs/job-scheduling/spec.md#requirement-work-deferred-off-a-request-runs-on-the-cron-worker-with-its-dispatch-time-context-req-007
 */

declare(strict_types=1);

namespace OCA\Integriq\BackgroundJob;

use OCA\OpenRegister\Db\RegisterMapper;
use OCP\ICacheFactory;
use Psr\Log\LoggerInterface;

/**
 * Answers whether a deleted object is certainly outside the vng-gemma register, without a query.
 *
 * @spec openspec/specs/job-scheduling/spec.md#requirement-work-deferred-off-a-request-runs-on-the-cron-worker-with-its-dispatch-time-context-req-007
 */
class ViewRegisterIdCache {

	/**
	 * Constructor.
	 *
	 * @param ICacheFactory|null $cacheFactory   The distributed cache; without one nothing is decided here.
	 * @param RegisterMapper     $registerMapper Resolves the vng-gemma register.
	 * @param LoggerInterface    $logger         The logger.
	 */
	public function __construct(
		private readonly ?ICacheFactory $cacheFactory,
		private readonly RegisterMapper $registerMapper,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Whether a register id is certainly not the vng-gemma register, from the cache.
	 *
	 * The register's id is kept for a minute; `none` records an instance
	 * without it. Without a cache nothing is decided here.
	 *
	 * @param mixed $register The deleted object's register.
	 *
	 * @return bool True when the object is certainly not in the vng-gemma register.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md#requirement-work-deferred-off-a-request-runs-on-the-cron-worker-with-its-dispatch-time-context-req-007
	 */
	public function isOutside(mixed $register): bool {
		if ($this->cacheFactory === null || $register === null) {
			return false;
		}

		$cache = $this->cacheFactory->createDistributed('integriq-view-cascade');
		$registerId = $cache->get('register-id');
		if (is_string($registerId) === false) {
			$registerId = $this->registerId();
			$cache->set('register-id', $registerId, 60);
		}

		return $registerId !== (string)$register;
	}//end isOutside()

	/**
	 * The vng-gemma register's id, or `none` when this instance has no such register.
	 *
	 * @return string The id, or `none`.
	 */
	private function registerId(): string {
		try {
			return (string)$this->registerMapper->find(ViewDeletedEventListener::REGISTER_SLUG)->getId();
		} catch (\Throwable $e) {
			// No vng-gemma register on this instance: no delete is a view.
			$this->logger->debug('Integriq: no vng-gemma register, view-delete cascade off', ['exception' => $e->getMessage()]);
			return 'none';
		}
	}//end registerId()
}//end class

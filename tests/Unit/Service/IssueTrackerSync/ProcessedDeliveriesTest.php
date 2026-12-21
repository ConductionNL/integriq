<?php

/**
 * Tests for the delivery-id guard of the issue-tracker sync and its cache choice.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\IssueTrackerSync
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

namespace OCA\Integriq\Tests\Unit\Service\IssueTrackerSync;

use OCA\Integriq\Service\IssueTrackerSync\ProcessedDeliveries;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\TestCase;

/**
 * ProcessedDeliveries remembers delivery ids in the distributed cache, or in the local one when
 * no distributed cache is configured.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
 */
final class ProcessedDeliveriesTest extends TestCase {
	/**
	 * The ids stored in the fake cache.
	 *
	 * @var array<string, mixed>
	 */
	private array $stored = [];

	/**
	 * A cache that keeps what it is given.
	 *
	 * @return ICache
	 */
	private function memoryCache(): ICache {
		$cache = $this->createMock(originalClassName: ICache::class);
		$cache->method('get')->willReturnCallback(fn (string $key): mixed => ($this->stored[$key] ?? null));
		$cache->method('set')->willReturnCallback(
			function (string $key, mixed $value): bool {
				$this->stored[$key] = $value;
				return true;
			}
		);
		return $cache;
	}//end memoryCache()

	/**
	 * A cache that forgets everything, like Nextcloud's NullCache.
	 *
	 * @return ICache
	 */
	private function nullCache(): ICache {
		$cache = $this->createMock(originalClassName: ICache::class);
		$cache->method('get')->willReturn(null);
		$cache->method('set')->willReturn(true);
		return $cache;
	}//end nullCache()

	/**
	 * A configured distributed cache is used and remembers a recorded id.
	 *
	 * @return void
	 */
	public function testADistributedCacheRemembersADelivery(): void {
		$factory = $this->createMock(originalClassName: ICacheFactory::class);
		$factory->method('isAvailable')->willReturn(true);
		$factory->method('isLocalCacheAvailable')->willReturn(true);
		$factory->method('createDistributed')->willReturn($this->memoryCache());
		$factory->expects($this->never())->method('createLocal');

		$deliveries = new ProcessedDeliveries(cacheFactory: $factory);
		$this->assertFalse(condition: $deliveries->seen('d-1'));
		$deliveries->record('d-1');
		$this->assertTrue(condition: $deliveries->seen('d-1'));
		$this->assertFalse(condition: $deliveries->seen(''));
	}//end testADistributedCacheRemembersADelivery()

	/**
	 * Without a distributed cache the local cache keeps the ids, so a repeated delivery is still caught.
	 *
	 * @return void
	 */
	public function testWithoutADistributedCacheTheLocalCacheKeepsTheIds(): void {
		$factory = $this->createMock(originalClassName: ICacheFactory::class);
		$factory->method('isAvailable')->willReturn(false);
		$factory->method('isLocalCacheAvailable')->willReturn(true);
		$factory->method('createDistributed')->willReturn($this->nullCache());
		$factory->method('createLocal')->willReturn($this->memoryCache());

		$deliveries = new ProcessedDeliveries(cacheFactory: $factory);
		$deliveries->record('d-2');
		$this->assertTrue(condition: $deliveries->seen('d-2'));
	}//end testWithoutADistributedCacheTheLocalCacheKeepsTheIds()

	/**
	 * Without any memory cache the guard cannot remember; the echo hashes are then the only guard.
	 *
	 * @return void
	 */
	public function testWithoutAnyMemoryCacheNothingIsRemembered(): void {
		$factory = $this->createMock(originalClassName: ICacheFactory::class);
		$factory->method('isAvailable')->willReturn(false);
		$factory->method('isLocalCacheAvailable')->willReturn(false);
		$factory->method('createDistributed')->willReturn($this->nullCache());
		$factory->expects($this->never())->method('createLocal');

		$deliveries = new ProcessedDeliveries(cacheFactory: $factory);
		$deliveries->record('d-3');
		$this->assertFalse(condition: $deliveries->seen('d-3'));
	}//end testWithoutAnyMemoryCacheNothingIsRemembered()
}//end class

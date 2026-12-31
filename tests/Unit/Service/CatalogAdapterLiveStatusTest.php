<?php

/**
 * The live status of a stored adapter item comes from its provider.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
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

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\CatalogRegistryService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\Integration\IntegrationProvider;
use OCA\OpenRegister\Service\Integration\IntegrationRegistry;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The catalogue's detail dialog re-checks a stored item live. A stored adapter
 * item carries no `_fallbackEnabled`, so that check used to answer
 * "available" for every adapter, also for one whose app is not installed,
 * while the card showed the status stored at install.
 */
#[CoversClass(\OCA\Integriq\Service\CatalogRegistryService::class)]
class CatalogAdapterLiveStatusTest extends TestCase {
	/**
	 * The service over a registry holding the given providers.
	 *
	 * @param array<string,bool> $providers Provider id => whether it is enabled.
	 *
	 * @return CatalogRegistryService
	 */
	private function service(array $providers): CatalogRegistryService {
		$registry = new IntegrationRegistry(new NullLogger());
		foreach ($providers as $id => $enabled) {
			$provider = $this->createMock(IntegrationProvider::class);
			$provider->method('getId')->willReturn($id);
			$provider->method('getStorageStrategy')->willReturn('openregister');
			$provider->method('isEnabled')->willReturn($enabled);
			$registry->addProvider($provider);
		}

		$objects = ObjectServiceMockBuilder::make($this);
		$objects->method('findAll')->willReturn(['results' => [], 'total' => 0]);

		return new CatalogRegistryService($registry, $objects, $this->createMock(IAppConfig::class), new NullLogger());
	}//end service()

	/**
	 * A stored adapter item reads its provider's isEnabled() now.
	 *
	 * @return void
	 */
	public function testAStoredAdapterItemFollowsItsProvider(): void {
		$service = $this->service(providers: ['xwiki' => true, 'calendar' => false]);

		self::assertSame('available', $service->resolveStatus(entry: ['slug' => 'adapter:xwiki', 'mechanism' => 'always-available']));
		self::assertSame('dormant', $service->resolveStatus(entry: ['slug' => 'adapter:calendar', 'mechanism' => 'always-available']));
	}//end testAStoredAdapterItemFollowsItsProvider()

	/**
	 * An adapter no provider answers for, or an item that is no adapter, keeps the old fallback.
	 *
	 * @return void
	 */
	public function testAnUnknownAdapterOrANonAdapterKeepsTheFallback(): void {
		$service = $this->service(providers: []);

		self::assertSame('available', $service->resolveStatus(entry: ['slug' => 'adapter:gone', 'mechanism' => 'always-available']));
		self::assertSame('available', $service->resolveStatus(entry: ['slug' => 'objecten-api', 'mechanism' => 'always-available']));
		self::assertSame('available', $service->resolveStatus(entry: ['mechanism' => 'always-available']));
	}//end testAnUnknownAdapterOrANonAdapterKeepsTheFallback()

	/**
	 * The collector's own read still wins when the entry carries it (the install-time path).
	 *
	 * @return void
	 */
	public function testTheCollectorsReadStillWins(): void {
		$service = $this->service(providers: ['xwiki' => true]);

		self::assertSame('dormant', $service->resolveStatus(entry: ['slug' => 'adapter:xwiki', 'mechanism' => 'always-available', '_fallbackEnabled' => false]));
	}//end testTheCollectorsReadStillWins()
}//end class

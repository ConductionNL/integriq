<?php

/**
 * Stub for OCA\OpenRegister\Service\Integration\IntegrationRegistry.
 *
 * Declares the methods CatalogRegistryService calls (list(), get()) and the
 * registration methods its tests use (addProvider(), withProviders()), with
 * the signatures of openregister main. The registration keeps the real rules
 * (keyed by id, first registration wins, an external provider without an
 * OpenConnector source is refused); page widgets and lazy loaders are omitted.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Stubs
 * @license  EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Service\Integration;

use Psr\Log\LoggerInterface;

/**
 * Minimal stub for OCA\OpenRegister\Service\Integration\IntegrationRegistry.
 */
class IntegrationRegistry {
	/**
	 * @var array<string, IntegrationProvider>
	 */
	private array $providers = [];

	/**
	 * Constructor (parameter of openregister main; optional here so a test
	 * double extending the stub can be built without one).
	 *
	 * @param LoggerInterface|null $logger Logger for collision and config warnings.
	 */
	public function __construct(
		private ?LoggerInterface $logger = null,
	) {
	}//end __construct()

	/**
	 * Register one provider: first registration of an id wins, an external
	 * provider without an OpenConnector source is refused.
	 *
	 * @param IntegrationProvider $provider The provider to register.
	 *
	 * @return bool True when accepted.
	 */
	public function addProvider(IntegrationProvider $provider): bool {
		$id = $provider->getId();
		if (isset($this->providers[$id]) === true) {
			$this->logger?->warning('[IntegrationRegistry] duplicate provider id "' . $id . '" — keeping first registration');
			return false;
		}

		if ($provider->getStorageStrategy() === 'external' && $provider->getOpenConnectorSource() === null) {
			$this->logger?->warning('[IntegrationRegistry] provider "' . $id . '" declares storage=external but no OpenConnector source — skipping');
			return false;
		}

		$this->providers[$id] = $provider;
		return true;
	}//end addProvider()

	/**
	 * Replace the entire provider set (test seam, mirrors the real class).
	 *
	 * @param array<int, IntegrationProvider> $providers Provider instances.
	 *
	 * @return void
	 */
	public function withProviders(array $providers): void {
		$this->providers = [];
		foreach ($providers as $provider) {
			$this->addProvider(provider: $provider);
		}
	}//end withProviders()

	/**
	 * List every registered provider.
	 *
	 * @return array<int, IntegrationProvider>
	 */
	public function list(): array {
		return array_values($this->providers);
	}//end list()

	/**
	 * Look up a provider by id.
	 *
	 * @param string $id Stable integration id.
	 *
	 * @return IntegrationProvider|null Provider, or null when unknown.
	 */
	public function get(string $id): ?IntegrationProvider {
		return $this->providers[$id] ?? null;
	}//end get()
}//end class

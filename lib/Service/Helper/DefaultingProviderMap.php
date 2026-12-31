<?php

/**
 * Provider bindings by id, with a default for an id nobody registered.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Helper
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Helper;

/**
 * The bindings a source's `configuration.provider` chooses from.
 *
 * The shipped bindings sit under fixed ids; any other binding sits under its own `getProviderId()` and can take
 * neither a shipped id nor an empty one. A source that names no provider, an unknown one or a non-string value gets
 * the default binding.
 *
 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
 * @spec openspec/specs/kiss-kcc-bridge/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-backend
 */
final class DefaultingProviderMap {

	/**
	 * The bindings by provider id.
	 *
	 * @var array<string,object>
	 */
	private array $providers;

	/**
	 * Hold the shipped bindings and any others.
	 *
	 * @param string               $defaultId The shipped id answered when a source names no known provider.
	 * @param array<string,object> $shipped   The shipped bindings by fixed id; must include $defaultId.
	 * @param iterable<object>     $others    Further bindings, each with a `getProviderId()`.
	 */
	public function __construct(
		private readonly string $defaultId,
		array $shipped,
		iterable $others = [],
	) {
		$this->providers = $shipped;
		foreach ($others as $provider) {
			$this->add(provider: $provider);
		}

	}//end __construct()

	/**
	 * Register one more binding under its own provider id.
	 *
	 * @param object $provider A binding with a `getProviderId()`.
	 *
	 * @return boolean Whether it was added; false when its id is empty or already taken.
	 *
	 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-backend
	 */
	public function add(object $provider): bool {
		$providerId = (string)$provider->getProviderId();
		if ($providerId === '' || isset($this->providers[$providerId]) === true) {
			return false;
		}

		$this->providers[$providerId] = $provider;
		return true;

	}//end add()

	/**
	 * The binding a source configuration names, the default one otherwise.
	 *
	 * @param array<string,mixed> $configuration The source's configuration.
	 *
	 * @return object
	 *
	 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-backend
	 */
	public function resolve(array $configuration): object {
		$providerId = ($configuration['provider'] ?? $this->defaultId);
		if (is_string($providerId) === false || isset($this->providers[$providerId]) === false) {
			return $this->providers[$this->defaultId];
		}

		return $this->providers[$providerId];

	}//end resolve()
}//end class

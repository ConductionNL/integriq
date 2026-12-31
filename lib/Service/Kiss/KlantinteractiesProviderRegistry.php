<?php

/**
 * The VNG Klantinteracties bindings, keyed by provider id.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Kiss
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

namespace OCA\Integriq\Service\Kiss;

use OCA\Integriq\Service\Helper\DefaultingProviderMap;

/**
 * Chooses the binding a source's `configuration.provider` names, so a new backend is added by registering it here.
 *
 * Log and rest keep the ids the sync routing always used, and log answers for a source that names none or an
 * unknown one.
 *
 * @spec openspec/specs/kiss-kcc-bridge/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-backend
 */
final class KlantinteractiesProviderRegistry {

	/**
	 * The bindings by provider id.
	 *
	 * @var DefaultingProviderMap
	 */
	private readonly DefaultingProviderMap $map;

	/**
	 * Hold the shipped bindings and any others.
	 *
	 * @param LogKlantinteractiesProvider                 $logProvider  The sandbox binding, also the default.
	 * @param KlantinteractiesClient                      $restProvider The generic REST binding.
	 * @param iterable<KlantinteractiesProviderInterface> $others       Further bindings; a taken or empty id is ignored.
	 */
	public function __construct(LogKlantinteractiesProvider $logProvider, KlantinteractiesClient $restProvider, iterable $others = []) {
		$this->map = new DefaultingProviderMap(defaultId: 'log', shipped: ['log' => $logProvider, 'rest' => $restProvider], others: $others);

	}//end __construct()

	/**
	 * Register one more Klantinteracties binding under its own provider id.
	 *
	 * @param KlantinteractiesProviderInterface $provider The binding.
	 *
	 * @return boolean Whether it was added; false when its id is empty or already taken.
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-backend
	 */
	public function add(KlantinteractiesProviderInterface $provider): bool {
		return $this->map->add(provider: $provider);

	}//end add()

	/**
	 * The Klantinteracties binding a source configuration names, the log binding otherwise.
	 *
	 * @param array<string,mixed> $configuration The source's configuration.
	 *
	 * @return KlantinteractiesProviderInterface
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-backend
	 */
	public function resolve(array $configuration): KlantinteractiesProviderInterface {
		$provider = $this->map->resolve(configuration: $configuration);
		assert($provider instanceof KlantinteractiesProviderInterface);
		return $provider;

	}//end resolve()
}//end class

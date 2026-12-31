<?php

/**
 * The FSC connectivity bindings, keyed by provider id.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Fsc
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

namespace OCA\Integriq\Service\Fsc;

use OCA\Integriq\Service\Helper\DefaultingProviderMap;

/**
 * Chooses the binding a source's `configuration.provider` names, so a new transport is added by registering it here.
 *
 * Log and rest keep the ids the call routing always used, and log answers for a source that names none or an
 * unknown one.
 *
 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
 */
final class FscProviderRegistry {

	/**
	 * The bindings by provider id.
	 *
	 * @var DefaultingProviderMap
	 */
	private readonly DefaultingProviderMap $map;

	/**
	 * Hold the shipped bindings and any others.
	 *
	 * @param LogFscConnectivityProvider                 $logProvider  The sandbox binding, also the default.
	 * @param FscDirectoryClient                         $restProvider The generic REST binding.
	 * @param iterable<FscConnectivityProviderInterface> $others       Further bindings; a taken or empty id is ignored.
	 */
	public function __construct(LogFscConnectivityProvider $logProvider, FscDirectoryClient $restProvider, iterable $others = []) {
		$this->map = new DefaultingProviderMap(defaultId: 'log', shipped: ['log' => $logProvider, 'rest' => $restProvider], others: $others);

	}//end __construct()

	/**
	 * Register one more FSC binding under its own provider id.
	 *
	 * @param FscConnectivityProviderInterface $provider The binding.
	 *
	 * @return boolean Whether it was added; false when its id is empty or already taken.
	 *
	 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
	 */
	public function add(FscConnectivityProviderInterface $provider): bool {
		return $this->map->add(provider: $provider);

	}//end add()

	/**
	 * The FSC binding a source configuration names, the log binding otherwise.
	 *
	 * @param array<string,mixed> $configuration The source's configuration.
	 *
	 * @return FscConnectivityProviderInterface
	 *
	 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
	 */
	public function resolve(array $configuration): FscConnectivityProviderInterface {
		$provider = $this->map->resolve(configuration: $configuration);
		assert($provider instanceof FscConnectivityProviderInterface);
		return $provider;

	}//end resolve()
}//end class

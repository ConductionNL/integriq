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

/**
 * Chooses the binding a source's `configuration.provider` names, so a new transport is added by registering it here.
 *
 * The log binding answers when the source names none, or names one nobody registered, as the call routing did before.
 *
 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
 */
final class FscProviderRegistry {

	/**
	 * The bindings by provider id.
	 *
	 * @var array<string,FscConnectivityProviderInterface>
	 */
	private array $providers;

	/**
	 * Index the shipped bindings and any others.
	 *
	 * @param LogFscConnectivityProvider                $logProvider The sandbox binding, also the default.
	 * @param FscDirectoryClient                        $restProvider The generic REST binding.
	 * @param iterable<FscConnectivityProviderInterface> $others       Further bindings; an id already taken is ignored.
	 */
	public function __construct(
		private readonly LogFscConnectivityProvider $logProvider,
		FscDirectoryClient $restProvider,
		iterable $others = [],
	) {
		// The shipped bindings keep the ids the call routing always used for them.
		$this->providers = ['log' => $logProvider, 'rest' => $restProvider];
		foreach ($others as $provider) {
			$this->add(provider: $provider);
		}

	}//end __construct()

	/**
	 * Register one more binding under its own provider id.
	 *
	 * @param FscConnectivityProviderInterface $provider The binding.
	 *
	 * @return boolean Whether it was added; false when its id is already taken.
	 *
	 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
	 */
	public function add(FscConnectivityProviderInterface $provider): bool {
		$providerId = $provider->getProviderId();
		if ($providerId === '' || isset($this->providers[$providerId]) === true) {
			return false;
		}

		$this->providers[$providerId] = $provider;
		return true;

	}//end add()

	/**
	 * The binding a source configuration names, the log binding when it names none or an unknown one.
	 *
	 * @param array<string,mixed> $configuration The source's configuration.
	 *
	 * @return FscConnectivityProviderInterface
	 *
	 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
	 */
	public function resolve(array $configuration): FscConnectivityProviderInterface {
		$providerId = (string)($configuration['provider'] ?? 'log');

		return ($this->providers[$providerId] ?? $this->logProvider);

	}//end resolve()
}//end class

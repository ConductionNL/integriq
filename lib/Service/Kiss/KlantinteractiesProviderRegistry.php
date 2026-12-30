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

/**
 * Chooses the binding a source's `configuration.provider` names, so a new backend is added by registering it here.
 *
 * The log binding answers when the source names none, or names one nobody registered, as the sync routing did before.
 *
 * @spec openspec/specs/kiss-kcc-bridge/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-backend
 */
final class KlantinteractiesProviderRegistry {

	/**
	 * The bindings by provider id.
	 *
	 * @var array<string,KlantinteractiesProviderInterface>
	 */
	private array $providers;

	/**
	 * Index the shipped bindings and any others.
	 *
	 * @param LogKlantinteractiesProvider                $logProvider The sandbox binding, also the default.
	 * @param KlantinteractiesClient                        $restProvider The generic REST binding.
	 * @param iterable<KlantinteractiesProviderInterface> $others       Further bindings; an id already taken is ignored.
	 */
	public function __construct(
		private readonly LogKlantinteractiesProvider $logProvider,
		KlantinteractiesClient $restProvider,
		iterable $others = [],
	) {
		// The shipped bindings keep the ids the sync routing always used for them.
		$this->providers = ['log' => $logProvider, 'rest' => $restProvider];
		foreach ($others as $provider) {
			$this->add(provider: $provider);
		}

	}//end __construct()

	/**
	 * Register one more binding under its own provider id.
	 *
	 * @param KlantinteractiesProviderInterface $provider The binding.
	 *
	 * @return boolean Whether it was added; false when its id is already taken.
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-backend
	 */
	public function add(KlantinteractiesProviderInterface $provider): bool {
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
	 * @return KlantinteractiesProviderInterface
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-backend
	 */
	public function resolve(array $configuration): KlantinteractiesProviderInterface {
		$providerId = (string)($configuration['provider'] ?? 'log');

		return ($this->providers[$providerId] ?? $this->logProvider);

	}//end resolve()
}//end class

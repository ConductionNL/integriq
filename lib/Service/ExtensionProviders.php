<?php

/**
 * Integriq ExtensionProviders.
 *
 * Adds what the extension apps contributed to the bindings a service already has.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/fsc-connectivity/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use OCA\Integriq\Service\Extension\ConnectorExtensionCollector;
use OCA\Integriq\Service\Extension\ConnectorExtensionsInterface;

/**
 * Merges the providers an extension app contributed for one seam into the
 * providers a service has. An extension adds and never replaces: a provider
 * whose id is already taken is refused and recorded, and the first one to
 * claim an id keeps it.
 *
 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
 */
final class ExtensionProviders {

	/**
	 * The ids every connector service answers to itself: the rest client and the log fallback.
	 */
	private const BUILT_IN_IDS = ['log', 'rest'];

	/**
	 * The getter of the collect event that holds the contributions of a seam.
	 */
	private const GETTERS = [
		ConnectorExtensionsInterface::SEAM_FSC            => 'getFscProviders',
		ConnectorExtensionsInterface::SEAM_KLANTINTERACTIES => 'getKlantinteractiesProviders',
		ConnectorExtensionsInterface::SEAM_IWMO_IJW       => 'getIwmoIjwProviders',
	];

	/**
	 * Constructor.
	 *
	 * @param ConnectorExtensionCollector|null $extensions Asks the extension apps and records the outcome; null adds nothing.
	 * @param string                           $seam       The seam (one of the SEAM_ constants).
	 *
	 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
	 */
	public function __construct(private readonly ?ConnectorExtensionCollector $extensions, private readonly string $seam) {
	}//end __construct()

	/**
	 * The providers of a service followed by the accepted contributions of the seam.
	 *
	 * @param list<object> $providers The bindings the service already has.
	 *
	 * @return list<object> The providers, the service's own first.
	 *
	 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
	 */
	public function merge(array $providers): array {
		if ($this->extensions === null) {
			return $providers;
		}

		$owners = $this->owners(providers: $providers);
		foreach ($this->extensions->collect()->{self::GETTERS[$this->seam]}() as $contribution) {
			$id = $contribution['provider']->getProviderId();
			$this->report(contribution: $contribution, keptApp: $owners[$id] ?? null);
			if (isset($owners[$id]) === false) {
				$owners[$id] = $contribution['appId'];
				$providers[] = $contribution['provider'];
			}
		}

		return array_values($providers);
	}//end merge()

	/**
	 * Record a contribution as taken, or as refused when another app keeps its id.
	 *
	 * @param array{provider: object, appId: string} $contribution What the extension app contributed.
	 * @param string|null                            $keptApp       The app that already owns the id, if any.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
	 */
	private function report(array $contribution, ?string $keptApp): void {
		$provider = $contribution['provider'];
		$id       = $provider->getProviderId();
		if ($keptApp !== null) {
			$this->extensions->refused(seam: $this->seam, id: $id, appId: $contribution['appId'], item: $provider, keptApp: $keptApp);
			return;
		}

		$this->extensions->accepted(seam: $this->seam, id: $id, appId: $contribution['appId'], item: $provider);
	}//end report()

	/**
	 * The app that owns each id a service already answers to.
	 *
	 * @param list<object> $providers The bindings the service already has.
	 *
	 * @return array<string,string> The owning app per id.
	 *
	 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
	 */
	private function owners(array $providers): array {
		$ids = array_merge(self::BUILT_IN_IDS, array_map(static fn (object $provider): string => $provider->getProviderId(), $providers));

		return array_fill_keys($ids, 'integriq');
	}//end owners()
}//end class

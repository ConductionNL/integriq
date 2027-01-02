<?php

/**
 * Integriq ExtensionProviders.
 *
 * Adds what the extension apps contributed to the bindings a service already has.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Extension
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

namespace OCA\Integriq\Service\Extension;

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
	 * The providers of a service followed by the accepted contributions.
	 *
	 * @param list<object>                                      $providers     The bindings the service already has.
	 * @param list<string>                                      $builtInIds    The ids the service answers to itself.
	 * @param array<int,array{provider: object, appId: string}> $contributions What the extension apps contributed.
	 * @param string                                            $seam          The seam (one of the SEAM_ constants).
	 * @param ConnectorExtensionCollector                       $extensions    Records what was taken and what was refused.
	 *
	 * @return list<object> The providers, the service's own first.
	 *
	 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
	 */
	public static function merge(
		array $providers,
		array $builtInIds,
		array $contributions,
		string $seam,
		ConnectorExtensionCollector $extensions
	): array {
		$owners = [];
		foreach ($builtInIds as $id) {
			$owners[$id] = 'integriq';
		}

		foreach ($providers as $provider) {
			$owners[$provider->getProviderId()] = 'integriq';
		}

		$merged = array_values($providers);
		foreach ($contributions as $contribution) {
			$provider = $contribution['provider'];
			$id       = $provider->getProviderId();
			if (isset($owners[$id]) === true) {
				$extensions->refused(seam: $seam, id: $id, appId: $contribution['appId'], item: $provider, keptApp: $owners[$id]);
				continue;
			}

			$owners[$id] = $contribution['appId'];
			$merged[]    = $provider;
			$extensions->accepted(seam: $seam, id: $id, appId: $contribution['appId'], item: $provider);
		}

		return $merged;
	}//end merge()
}//end class

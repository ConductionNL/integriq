<?php

/**
 * What a HAL registry binding reads: its provider id, source, collection and identifier field.
 *
 * @category Provider
 * @package  OCA\Integriq\PropertySource\Provider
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

namespace OCA\Integriq\PropertySource\Provider;

/**
 * The registry a HalRecordPropertySource reads.
 *
 * @spec openspec/changes/brk-woz-property-sources/specs/registry-field-source/spec.md#requirement-brk-and-woz-bind-to-their-hal-registries-req-rfs-009
 */
final class HalRegistry {
	/**
	 * Staleness budget in seconds: a day, as for KvK.
	 */
	public const STALENESS_BUDGET = 86400;

	/**
	 * Constructor.
	 *
	 * @param string $providerId      Provider id a schema property names; also the slug of its seeded source.
	 * @param string $label           Human label of the binding.
	 * @param string $collection      The registry's collection path, for example `/wozobjecten`.
	 * @param string $identifierField The field of a record that holds its identifier.
	 */
	public function __construct(
		public readonly string $providerId,
		public readonly string $label,
		public readonly string $collection,
		public readonly string $identifierField,
	) {
	}//end __construct()
}//end class

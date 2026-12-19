<?php

/**
 * Integriq PDOK source descriptor.
 *
 * The descriptor row shape the three PDOK source adapters share: only the
 * name, description, sub-category, location, type and documentation differ.
 *
 * @category Source
 * @package  OCA\Integriq\Sources\Pdok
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

namespace OCA\Integriq\Sources\Pdok;

/**
 * The descriptor row of a PDOK source adapter.
 */
final class PdokSourceDescriptor
{
	/**
	 * What every PDOK source row says: no authentication, dormant until the feature flag is set.
	 */
	private const DORMANT = [
		'auth' => 'none',
		'isEnabled' => false,
		'reference' => 'pdok.feature_flag',
	];

	/**
	 * Constructor.
	 *
	 * @param string $id            The source id
	 * @param string $category      The source category
	 * @param string $adapterClass  The adapter class name
	 * @param string $name          The display name
	 * @param string $description   The description
	 * @param string $subCategory   The sub-category
	 * @param string $location      The endpoint location
	 * @param string $type          The source type
	 * @param string $documentation The documentation link
	 */
	public function __construct(
		private readonly string $id,
		private readonly string $category,
		private readonly string $adapterClass,
		private readonly string $name,
		private readonly string $description,
		private readonly string $subCategory,
		private readonly string $location,
		private readonly string $type,
		private readonly string $documentation,
	) {
	}//end __construct()

	/**
	 * The descriptor row.
	 *
	 * @return array<string,mixed> The descriptor row
	 */
	public function toArray(): array {
		return [
			'id' => $this->id,
			'name' => $this->name,
			'description' => $this->description,
			'category' => $this->category,
			'subCategory' => $this->subCategory,
			'adapterClass' => $this->adapterClass,
			'location' => $this->location,
			'type' => $this->type,
			'documentation' => $this->documentation,
		] + self::DORMANT;
	}//end toArray()
}//end class

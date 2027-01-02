<?php

/**
 * OpenRegister SchemaSearchConditions.
 *
 * Stub for pure-unit runs, matching openregister's own signature.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2027 Conduction B.V.
 *
 * @category Service
 * @package  OCA\OpenRegister\Db\SchemaListing
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2027 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://OpenRegister.app
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Db\SchemaListing;

/**
 * The search conditions of a schema listing, ORed together, and their parameters.
 */
final class SchemaSearchConditions {

	/**
	 * Constructor.
	 *
	 * @param array<int, string>   $conditions The conditions.
	 * @param array<string, mixed> $params     Their parameters.
	 */
	public function __construct(
		public readonly array $conditions=[],
		public readonly array $params=[],
	) {
	}//end __construct()

	/**
	 * Whether no condition is set.
	 *
	 * @return bool
	 */
	public function isEmpty(): bool {
		return $this->conditions === [];
	}//end isEmpty()
}//end class

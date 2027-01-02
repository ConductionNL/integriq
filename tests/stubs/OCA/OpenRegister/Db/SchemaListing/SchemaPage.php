<?php

/**
 * OpenRegister SchemaPage.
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

use OCA\OpenRegister\Kernel\Contracts\ListQuery;

/**
 * One page of a schema listing.
 */
final class SchemaPage {

	/**
	 * Constructor.
	 *
	 * @param ListQuery $query        The limit, offset and filters.
	 * @param bool      $multitenancy Whether the organisation filter applies.
	 */
	public function __construct(
		public readonly ListQuery $query,
		public readonly bool $multitenancy,
	) {
	}//end __construct()

	/**
	 * The number of rows to skip.
	 *
	 * @return int
	 */
	public function offset(): int {
		return ($this->query->offset ?? 0);
	}//end offset()
}//end class

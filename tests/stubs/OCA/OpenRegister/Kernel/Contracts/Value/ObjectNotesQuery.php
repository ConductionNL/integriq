<?php

/**
 * OpenRegister ObjectNotesQuery.
 *
 * Stub for pure-unit runs, matching openregister's own signature.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\OpenRegister\Kernel\Contracts\Value
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://OpenRegister.app
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Kernel\Contracts\Value;

use OCA\OpenRegister\Kernel\Contracts\ListQuery;

/**
 * The object, the page and the visibility filter of a note listing.
 */
final class ObjectNotesQuery {
	/**
	 * Constructor.
	 *
	 * @param string      $objectUuid The object.
	 * @param ListQuery   $page       The page.
	 * @param string|null $visibility The visibility filter.
	 */
	public function __construct(
		public readonly string $objectUuid,
		public readonly ListQuery $page,
		public readonly ?string $visibility=null,
	) {
	}//end __construct()
}//end class

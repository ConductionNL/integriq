<?php

/**
 * OpenRegister ListQuery.
 *
 * Stub for pure-unit runs, matching openregister's own signature.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\OpenRegister\Kernel\Contracts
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

namespace OCA\OpenRegister\Kernel\Contracts;

/**
 * One page of a listing.
 */
final class ListQuery {
	public const DEFAULT_LIMIT = 20;

	public const UNBOUNDED = PHP_INT_MAX;

	/**
	 * Constructor.
	 *
	 * @param int                  $limit   The page size.
	 * @param int|null             $offset  The offset.
	 * @param array<string, mixed> $filters The filters.
	 * @param array<string, mixed> $sort    The sort.
	 * @param string|null          $search  The free-text search.
	 */
	public function __construct(
		public readonly int $limit=self::DEFAULT_LIMIT,
		public readonly ?int $offset=null,
		public readonly array $filters=[],
		public readonly array $sort=[],
		public readonly ?string $search=null,
	) {
	}//end __construct()
}//end class

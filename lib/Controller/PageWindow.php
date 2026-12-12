<?php

/**
 * Integriq PageWindow.
 *
 * The bounded limit and offset a list endpoint hands OpenRegister.
 *
 * @category Controller
 * @package  OCA\Integriq\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/specs/events-cloudevents/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use OCP\IRequest;

/**
 * Clamps a caller's `limit` to 1..MAX_LIMIT and `offset` to >= 0.
 *
 * OpenRegister reads a limit of 0 or less as "no limit", so an unclamped
 * `?limit=0` returned every row the caller may see, and a negative offset
 * reached the query as is (#2634).
 *
 * @spec openspec/specs/events-cloudevents/spec.md
 */
final class PageWindow {

	/**
	 * The largest page a list read hands OpenRegister.
	 *
	 * @var int
	 */
	public const MAX_LIMIT = 500;

	/**
	 * The clamped limit and offset of one request.
	 *
	 * @param IRequest $request      The request carrying `limit` and `offset`.
	 * @param int      $defaultLimit The limit when the caller sends none.
	 *
	 * @return array{limit: int, offset: int} The clamped window.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md
	 */
	public static function fromRequest(IRequest $request, int $defaultLimit=50): array {
		$limit  = (int)$request->getParam('limit', $defaultLimit);
		$offset = (int)$request->getParam('offset', 0);

		return [
			'limit' => max(1, min($limit, self::MAX_LIMIT)),
			'offset' => max(0, $offset),
		];

	}//end fromRequest()
}//end class

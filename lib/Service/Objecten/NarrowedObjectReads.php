<?php

/**
 * The reads OpenRegister narrows for the Objecten API: one page, or one id.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Objecten
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 *
 * @spec openspec/changes/objecten-api-facade/specs/objecten-api-facade/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Objecten;

use Closure;

/**
 * The narrowed reads ObjectEndpointHandler uses instead of reading every object of a schema.
 *
 * Either may be absent: the handler then takes the full read.
 *
 * @spec openspec/changes/objecten-api-facade/specs/objecten-api-facade/spec.md
 */
final class NarrowedObjectReads {

	/**
	 * Constructor.
	 *
	 * @param Closure|null $page One page and the total, as a principal:
	 *                           (register, schema, principal, {limit, offset, sort?}) => {objects, total}.
	 * @param Closure|null $id   The objects with one id, as a principal:
	 *                           (register, schema, uuid, principal) => objects.
	 */
	public function __construct(
		public readonly ?Closure $page = null,
		public readonly ?Closure $id = null,
	) {
	}//end __construct()
}//end class

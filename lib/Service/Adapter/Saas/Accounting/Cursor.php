<?php

/**
 * Integriq Cursor.
 *
 * Where an incremental mutation pull stands: the highest remote id handed over.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Adapter\Saas\Accounting
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Adapter\Saas\Accounting;

/**
 * Value object for an incremental pull position (ADR-011).
 *
 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-pulls-are-incremental-and-idempotent-req-acs-003
 */
final class Cursor {

	/**
	 * Constructor.
	 *
	 * @param int $lastId The highest remote mutation id already handed over; 0 for none.
	 */
	public function __construct(
		public readonly int $lastId=0,
	) {
	}//end __construct()
}//end class

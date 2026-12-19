<?php

/**
 * Integriq UnsupportedBySource.
 *
 * Thrown when an accounting package cannot deliver a part of the contract.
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

use RuntimeException;

/**
 * The package does not offer this part; the contract never fakes data (REQ-ACS-001).
 *
 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-an-accounting-source-delivers-the-import-exchange-shape-req-acs-001
 */
class UnsupportedBySource extends RuntimeException {
}//end class

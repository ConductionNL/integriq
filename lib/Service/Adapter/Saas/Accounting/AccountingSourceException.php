<?php

/**
 * Integriq AccountingSourceException.
 *
 * A pull that could not finish: refused write, failed login, rate limit or vendor error.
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
 * A pull ended early; the code says why (REQ-ACS-002, REQ-ACS-003).
 *
 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-an-accounting-source-is-read-only-req-acs-002
 */
class AccountingSourceException extends RuntimeException {

	/**
	 * Constructor.
	 *
	 * @param string $reason  Machine code: write-refused, login-failed, rate-limited, vendor-error.
	 * @param string $message Human text, never a token.
	 */
	public function __construct(
		public readonly string $reason,
		string $message,
	) {
		parent::__construct(message: $message);
	}//end __construct()
}//end class

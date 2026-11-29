<?php

/**
 * Integriq IbanCheck
 *
 * The ISO 13616 IBAN check: the shape (country, check digits, 11 to 30
 * alphanumerics) and a mod-97 remainder of 1. Spaces and case are ignored.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Payment
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Payment;

/**
 * Checks an IBAN.
 *
 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
 */
final class IbanCheck {

	/**
	 * Whether an IBAN passes the ISO 13616 check.
	 *
	 * @param string $iban The IBAN, spaces allowed.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function passes(string $iban): bool {
		$compact = strtoupper(str_replace(' ', '', trim($iban)));
		if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $compact) !== 1) {
			return false;
		}

		$digits = '';
		foreach (str_split(substr($compact, 4) . substr($compact, 0, 4)) as $char) {
			$digit = $char;
			if (ctype_alpha($char) === true) {
				$digit = (string)(ord($char) - 55);
			}

			$digits .= $digit;
		}

		$remainder = 0;
		foreach (str_split($digits, 7) as $chunk) {
			$remainder = ((int)((string)$remainder . $chunk) % 97);
		}

		return $remainder === 1;

	}//end passes()
}//end class

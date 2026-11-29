<?php

/**
 * Integriq PaymentRefusalCode
 *
 * Maps a failure of a payment command (a single payment or a batch) to the
 * refusal code its event answers with, so both payment listeners refuse the
 * same failure the same way.
 *
 * @category EventListener
 * @package  OCA\Integriq\EventListener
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
 * @spec openspec/changes/messaging-payment-command-settlements-and-point-of-sale/specs/live-payment-providers/spec.md#requirement-a-sibling-app-creates-a-payment-through-a-typed-command-req-lpp-007
 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener;

use InvalidArgumentException;
use OCA\Integriq\Exception\PaymentMethodUnsupportedException;
use OCA\Integriq\Exception\PaymentSourceMissingException;
use Throwable;

/**
 * The refusal code of a failed payment command.
 *
 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
 */
final class PaymentRefusalCode {

	/**
	 * The code for a failure: `invalid`, `no-source`, `unsupported` or `provider-error`.
	 *
	 * @param Throwable $exception The failure.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function codeFor(Throwable $exception): string {
		return match (true) {
			$exception instanceof InvalidArgumentException => 'invalid',
			$exception instanceof PaymentSourceMissingException => 'no-source',
			$exception instanceof PaymentMethodUnsupportedException => 'unsupported',
			default => 'provider-error',
		};

	}//end codeFor()
}//end class

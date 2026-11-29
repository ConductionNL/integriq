<?php

/**
 * Integriq Payment Batch Provider Interface.
 *
 * An optional seam a payment binding offers when it can submit outgoing
 * credit transfers as one batch (a payment run). Kept apart from
 * {@see PaymentProviderInterface}, as {@see PaymentProviderProbeInterface}
 * is, so a binding written against that interface keeps compiling; a binding
 * without outgoing transfers simply does not implement it.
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

use OCA\Integriq\Exception\PaymentProviderException;

/**
 * A payment binding that submits a batch of credit transfers.
 *
 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
 */
interface PaymentBatchProviderInterface {
	/**
	 * Submit a validated batch of credit transfers.
	 *
	 * A line the provider refuses is reported refused with its reason; it never
	 * refuses the batch. One result per submitted line, in the order submitted.
	 *
	 * @param array                $sourceConfiguration The payment source's `configuration` object.
	 * @param array<string, mixed> $batch               The normalised batch from {@see PaymentBatchRequest::toArray()}.
	 *
	 * @return array{providerBatchId: string, lines: list<array{lineRef: string, providerPaymentId: string, status: string, reason: string}>}
	 *
	 * @throws PaymentProviderException When the provider is unreachable or refuses the whole batch.
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function submitBatch(array $sourceConfiguration, array $batch): array;
}//end interface

<?php

/**
 * Integriq PaymentBatchServiceInterface
 *
 * Submits a batch of outgoing credit transfers (a payment run) through the
 * binding of the resolved payment source.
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

use InvalidArgumentException;
use OCA\Integriq\Exception\PaymentProviderException;

/**
 * Submits payment batches.
 *
 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
 */
interface PaymentBatchServiceInterface {
	/**
	 * Submit a batch of outgoing credit transfers through the source's binding.
	 *
	 * @param array<string, mixed> $payload `batchRef`, `debtorIban`, `executionDate`, `lines[]` and an optional `sourceSlug`.
	 *
	 * @return array{providerBatchId: string, provider: string, dormant: bool, lines: list<array<string, string>>}
	 *
	 * @throws InvalidArgumentException When the batch misses a field.
	 * @throws PaymentProviderException When no source is configured, the binding has no batch method, or the provider errors.
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function submitBatch(array $payload): array;
}//end interface

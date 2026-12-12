<?php

/**
 * Integriq Sandbox Payment Settler.
 *
 * Settles a log-provider payment as paid when its payer returns through the
 * sandbox checkout. Only a payment whose provider is the log binding, with an
 * id of the random form the log provider issues, is settled; it goes through
 * the webhook's own status path, so the `lastOutcome` guard applies and a
 * second visit emits nothing (REQ-LPP-010).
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
 * @spec openspec/changes/archive/2026-11-29-payment-sandbox-checkout/tasks.md#task-2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Payment;

use OCA\Integriq\Service\PaymentIntentService;

/**
 * Settles log-provider payments on the sandbox checkout.
 *
 * @spec openspec/changes/archive/2026-11-29-payment-sandbox-checkout/tasks.md#task-2
 */
class SandboxPaymentSettler {

	/**
	 * The provider payment id the log binding issues: a counter and 16 random hex
	 * characters. Only such an id is settled (REQ-LPP-010).
	 *
	 * @var string
	 */
	public const ID_PATTERN = '/^MOCK-PAY-\d+-[0-9a-f]{16}$/';

	/**
	 * Constructor.
	 *
	 * @param PaymentIntentService $payments Finds the payment and applies its status.
	 */
	public function __construct(
		private readonly PaymentIntentService $payments,
	) {
	}//end __construct()

	/**
	 * Settle the log-provider payment with this id as paid.
	 *
	 * @param string $providerPaymentId The provider payment id from the checkout address.
	 *
	 * @return array{result: string, redirectUrl: string}|null The status result and the payment's
	 *                                                         return address, or null when nothing may be settled.
	 *
	 * @spec openspec/changes/archive/2026-11-29-payment-sandbox-checkout/tasks.md#task-2
	 */
	public function settle(string $providerPaymentId): ?array {
		if (preg_match(self::ID_PATTERN, $providerPaymentId) !== 1) {
			return null;
		}

		$record = $this->payments->findPaymentIntent(providerPaymentId: $providerPaymentId);
		$data = ($record?->getObject() ?? []);
		if ($record === null || self::isLogPayment(data: $data, providerPaymentId: $providerPaymentId) === false) {
			return null;
		}

		$applied = $this->payments->applyStatus(record: $record, providerPaymentId: $providerPaymentId, nativeStatus: 'paid');

		return ['result' => $applied['result'], 'redirectUrl' => (string)($data['redirectUrl'] ?? '')];
	}//end settle()

	/**
	 * Whether a stored payment is this id's payment on the log binding (an empty provider means log).
	 *
	 * @param array<string, mixed> $data              The `payment_intent` data.
	 * @param string               $providerPaymentId The id it was looked up by.
	 *
	 * @return bool
	 */
	private static function isLogPayment(array $data, string $providerPaymentId): bool {
		return in_array((string)($data['provider'] ?? ''), ['', 'log'], true) === true
			&& (string)($data['providerPaymentId'] ?? '') === $providerPaymentId;
	}//end isLogPayment()
}//end class

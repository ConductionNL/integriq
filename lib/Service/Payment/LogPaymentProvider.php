<?php

/**
 * Integriq Log Payment Provider.
 *
 * Sandbox/mock binding for {@see PaymentProviderInterface}: performs no real
 * network call, returns a synthetic `MOCK-PAY-<n>` provider payment id and a
 * canned checkout URL from `createPayment`, and answers `fetchPaymentStatus`
 * from a per-payment, caller-seeded status map
 * (`configuration.mockStatuses[providerPaymentId]`, default `open`). It MUST
 * NOT read any secret. It is the default for dev/CI and is the ONLY provider
 * exercised by this change's automated tests (deterministic, no network) —
 * mirrors the `LogPeppolAccessPointProvider` / `LogPsd2AggregatorProvider`
 * sandbox convention.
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
 * @spec openspec/specs/live-payment-providers/spec.md#scenario-the-log-provider-creates-a-payment-without-a-network-call-or-secret
 * @spec openspec/changes/archive/2026-11-29-payment-sandbox-checkout/tasks.md#task-1
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Payment;

use OCA\Integriq\Exception\PaymentMethodUnsupportedException;
use OCP\IURLGenerator;

/**
 * Sandbox payment provider: canned checkout URL, synthetic payment ids, seeded status.
 *
 * @spec openspec/specs/live-payment-providers/spec.md#requirement-payment-provider-abstraction-with-log-and-mollie-bindings-req-lpp-002
 */
class LogPaymentProvider implements PaymentProviderInterface, PaymentProviderProbeInterface, PaymentBatchProviderInterface {

	/**
	 * Per-process counter for synthetic provider payment ids (`MOCK-PAY-<n>`).
	 *
	 * A per-process, in-memory counter is sufficient for a sandbox binding —
	 * ids only need to be locally unique for the duration of one request/test
	 * run (mirrors `LogPeppolAccessPointProvider::$counter`).
	 *
	 * @var integer
	 */
	private static int $counter = 0;

	/**
	 * The route of integriq's own sandbox checkout, which settles the payment on return.
	 *
	 * @var string
	 */
	public const CHECKOUT_ROUTE = 'integriq.sandboxCheckout.pay';

	/**
	 * The checkout address used when no URL generator is at hand (a bare unit test).
	 *
	 * @var string
	 */
	private const FALLBACK_CHECKOUT = 'https://sandbox.payment.example/checkout/';

	/**
	 * Constructor.
	 *
	 * @param IURLGenerator|null $urlGenerator Builds the sandbox checkout address; null keeps the example host.
	 *
	 * @spec openspec/changes/archive/2026-11-29-payment-sandbox-checkout/tasks.md#task-1
	 */
	public function __construct(
		private readonly ?IURLGenerator $urlGenerator = null,
	) {
	}//end __construct()

	/**
	 * The id a payment source names this provider by.
	 *
	 * @return string `log`.
	 *
	 * @spec openspec/changes/archive/2026-11-24-platform-connector-extension-kit/specs/connector-extension-kit/spec.md#requirement-an-extension-app-contributes-adapters-through-a-collect-event-req-cxk-001
	 */
	public function getProviderId(): string {
		return 'log';
	}//end getProviderId()

	/**
	 * {@inheritDoc}
	 *
	 * @param array $sourceConfiguration The payment source's `configuration` object (unused — no secret needed).
	 * @param array $payload The create-payment envelope.
	 *
	 * @return array{providerPaymentId: string, paymentStatus: string, checkoutUrl: string, extras: array}
	 *
	 * @spec openspec/specs/live-payment-providers/spec.md#scenario-the-log-provider-creates-a-payment-without-a-network-call-or-secret
	 * @spec openspec/changes/archive/2026-11-29-payment-sandbox-checkout/tasks.md#task-1
	 */
	public function createPayment(array $sourceConfiguration, array $payload): array {
		if (($payload['method'] ?? null) === 'pointofsale') {
			// The sandbox has no terminals: the caller falls back to the checkout.
			throw new PaymentMethodUnsupportedException(message: 'The log payment provider has no point-of-sale method.');
		}

		self::$counter++;
		// The random part keeps a checkout address, which settles the payment,
		// from being guessed off the counter (REQ-LPP-010).
		$providerPaymentId = 'MOCK-PAY-' . self::$counter . '-' . bin2hex(random_bytes(8));

		$method = ($payload['method'] ?? 'ideal');

		return [
			'providerPaymentId' => $providerPaymentId,
			'paymentStatus' => 'open',
			'checkoutUrl' => $this->checkoutUrlFor(providerPaymentId: $providerPaymentId),
			'extras' => ['method' => $method],
		];

	}//end createPayment()

	/**
	 * The sandbox checkout address of a payment: integriq's own route when a URL generator is at hand.
	 *
	 * @param string $providerPaymentId The synthetic provider payment id.
	 *
	 * @return string The checkout address.
	 *
	 * @spec openspec/changes/archive/2026-11-29-payment-sandbox-checkout/tasks.md#task-1
	 */
	private function checkoutUrlFor(string $providerPaymentId): string {
		if ($this->urlGenerator === null) {
			return self::FALLBACK_CHECKOUT . $providerPaymentId;
		}

		return $this->urlGenerator->linkToRouteAbsolute(self::CHECKOUT_ROUTE, ['id' => $providerPaymentId]);

	}//end checkoutUrlFor()

	/**
	 * {@inheritDoc}
	 *
	 * Reads the seeded status from `configuration.mockStatuses[providerPaymentId]`
	 * (default `open` when unseeded) — no upstream call, deterministic for tests.
	 *
	 * @param array $sourceConfiguration The payment source's `configuration` object (`mockStatuses`).
	 * @param string $providerPaymentId The provider-assigned payment id.
	 *
	 * @return array{providerPaymentId: string, paymentStatus: string}
	 *
	 * @spec openspec/specs/live-payment-providers/spec.md#requirement-signature-gated-webhook-that-never-trusts-an-inbound-status-claim-req-lpp-003
	 */
	public function fetchPaymentStatus(array $sourceConfiguration, string $providerPaymentId): array {
		$mockStatuses = ($sourceConfiguration['mockStatuses'] ?? []);
		if (is_array($mockStatuses) === false) {
			$mockStatuses = [];
		}

		$status = ($mockStatuses[$providerPaymentId] ?? 'open');

		return [
			'providerPaymentId' => $providerPaymentId,
			'paymentStatus' => (string)$status,
		];

	}//end fetchPaymentStatus()

	/**
	 * {@inheritDoc}
	 *
	 * The sandbox pays nothing out, so it reports no settlements.
	 *
	 * @param array $sourceConfiguration The payment source's `configuration` object (unused).
	 * @param string $since ISO 8601 lower bound (unused).
	 *
	 * @return list<array<string, mixed>> Always empty.
	 *
	 * @spec openspec/changes/messaging-payment-command-settlements-and-point-of-sale/specs/live-payment-providers/spec.md#requirement-every-provider-settlement-is-reported-once-with-its-transactions-req-lpp-008
	 */
	public function fetchSettlements(array $sourceConfiguration, string $since): array {
		return [];

	}//end fetchSettlements()

	/**
	 * {@inheritDoc}
	 *
	 * The sandbox binding needs no key and makes no call, so it always answers `ok`, mode `log`.
	 *
	 * @param array $sourceConfiguration The payment source's `configuration` object (unused).
	 *
	 * @return array{ok: bool, mode: ?string, profile: ?string, message: ?string}
	 *
	 * @spec openspec/changes/archive/2026-11-24-messaging-payments-review/specs/live-payment-providers/spec.md#requirement-a-payment-source-moves-to-a-live-provider-with-a-checked-key-req-prv-003
	 */
	public function probe(array $sourceConfiguration): array {
		return [
			'ok' => true,
			'mode' => 'log',
			'profile' => null,
			'message' => null,
		];

	}//end probe()

	/**
	 * {@inheritDoc}
	 *
	 * The sandbox has no point-of-sale terminals.
	 *
	 * @param array $sourceConfiguration The payment source's `configuration` object (unused).
	 *
	 * @return list<array<string, string>> Always empty.
	 *
	 * @spec openspec/changes/messaging-payment-command-settlements-and-point-of-sale/specs/live-payment-providers/spec.md#requirement-a-payment-can-be-taken-on-a-registered-point-of-sale-device-req-lpp-009
	 */
	public function listTerminals(array $sourceConfiguration): array {
		return [];

	}//end listTerminals()

	/**
	 * {@inheritDoc}
	 *
	 * The sandbox transfers nothing and reads no secret: a line whose creditor
	 * IBAN passes the ISO 13616 check is accepted with a synthetic
	 * `MOCK-CT-<n>` id, any other line is refused with the reason, so the
	 * per-line refusal path runs without a bank.
	 *
	 * @param array                $sourceConfiguration The payment source's `configuration` object (unused).
	 * @param array<string, mixed> $batch               The normalised batch.
	 *
	 * @return array{providerBatchId: string, lines: list<array{lineRef: string, providerPaymentId: string, status: string, reason: string}>}
	 *
	 * @spec openspec/specs/live-payment-providers/spec.md#requirement-a-sibling-app-submits-a-payment-batch-through-a-typed-command-req-lpp-011
	 */
	public function submitBatch(array $sourceConfiguration, array $batch): array {
		$batchId = 'MOCK-BATCH-' . bin2hex(random_bytes(8));
		$results = [];
		foreach (($batch['lines'] ?? []) as $line) {
			$iban = (string)($line['creditorIban'] ?? '');
			if ($this->ibanPasses(iban: $iban) === false) {
				$results[] = [
					'lineRef' => (string)($line['lineRef'] ?? ''),
					'providerPaymentId' => '',
					'status' => 'refused',
					'reason' => 'The creditor IBAN "' . $iban . '" fails the IBAN check.',
				];
				continue;
			}

			self::$counter++;
			$results[] = [
				'lineRef' => (string)($line['lineRef'] ?? ''),
				'providerPaymentId' => 'MOCK-CT-' . self::$counter . '-' . bin2hex(random_bytes(4)),
				'status' => 'accepted',
				'reason' => '',
			];
		}//end foreach

		return ['providerBatchId' => $batchId, 'lines' => $results];

	}//end submitBatch()

	/**
	 * Whether an IBAN passes the ISO 13616 check.
	 *
	 * @param string $iban The IBAN.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/live-payment-providers/spec.md#requirement-a-sibling-app-submits-a-payment-batch-through-a-typed-command-req-lpp-011
	 */
	private function ibanPasses(string $iban): bool {
		return (new IbanCheck())->passes(iban: $iban);

	}//end ibanPasses()
}//end class

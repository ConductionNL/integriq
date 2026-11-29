<?php

/**
 * Integriq PaymentBatchService
 *
 * Submits a batch of outgoing credit transfers (a payment run) through the
 * binding of the resolved payment source: validated first, refused as
 * unsupported for a binding without a batch method, and answered with one
 * result per submitted line. Integriq stores no batch; the caller records
 * the result per line.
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
use OCA\Integriq\Exception\PaymentMethodUnsupportedException;
use OCA\Integriq\Exception\PaymentProviderException;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IL10N;

/**
 * Submits payment batches through the source's binding.
 *
 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
 */
class PaymentBatchService implements PaymentBatchServiceInterface {

	/**
	 * Resolves the payment source and the binding it names.
	 *
	 * @var PaymentSourceResolver
	 */
	private readonly PaymentSourceResolver $sources;

	/**
	 * Constructor.
	 *
	 * @param ORObjectService              $objectService  Reads the payment sources.
	 * @param LogPaymentProvider           $logProvider    The sandbox binding.
	 * @param MolliePaymentProvider        $mollieProvider The Mollie binding (no batch method).
	 * @param IL10N                        $l              The localization service.
	 * @param PaymentProviderRegistry|null $providers      Every payment provider by id; without one, Mollie and the log binding.
	 */
	public function __construct(
		ORObjectService $objectService,
		LogPaymentProvider $logProvider,
		MolliePaymentProvider $mollieProvider,
		IL10N $l,
		?PaymentProviderRegistry $providers = null,
	) {
		$this->sources = new PaymentSourceResolver(
			objectService: $objectService,
			logProvider: $logProvider,
			mollieProvider: $mollieProvider,
			providers: ($providers ?? new PaymentProviderRegistry(providers: [$mollieProvider, $logProvider])),
			l: $l
		);
	}//end __construct()

	/**
	 * Submit a batch of outgoing credit transfers (a payment run) through the
	 * binding of the resolved payment source.
	 *
	 * The batch is validated first, so an incomplete one never reaches a
	 * provider. A binding without a batch method is refused as unsupported.
	 * The result has one line per submitted line, in order; a refused line
	 * carries the provider's reason and never refuses the batch. Integriq
	 * stores no batch: the caller records the result per line.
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
	public function submitBatch(array $payload): array {
		$batch = PaymentBatchRequest::fromArray(payload: $payload)->toArray();

		$sourceSlug    = ($payload['sourceSlug'] ?? null);
		$source        = $this->sources->source(sourceSlug: $sourceSlug);
		$configuration = ($source->getObject()['configuration'] ?? []);
		$providerId    = (string)($configuration['provider'] ?? 'log');
		$provider      = $this->sources->provider(configuration: $configuration);
		if ($provider instanceof PaymentBatchProviderInterface === false) {
			throw new PaymentMethodUnsupportedException(
				message: 'The payment provider "' . $providerId . '" cannot submit a batch of credit transfers.'
			);
		}

		$result = $provider->submitBatch(sourceConfiguration: $configuration, batch: $batch);

		return [
			'providerBatchId' => (string)($result['providerBatchId'] ?? ''),
			'provider' => $providerId,
			'dormant' => ($providerId === '' || $providerId === 'log'),
			'lines' => $this->batchLinesOf(batch: $batch, result: $result),
		];

	}//end submitBatch()

	/**
	 * One result per submitted line, in order: a line the binding did not
	 * answer is reported refused, so no line is silently taken as paid.
	 *
	 * @param array<string, mixed> $batch  The normalised batch.
	 * @param array<string, mixed> $result The binding's answer.
	 *
	 * @return list<array{lineRef: string, providerPaymentId: string, status: string, reason: string}>
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	private function batchLinesOf(array $batch, array $result): array {
		$answered = [];
		foreach ((array)($result['lines'] ?? []) as $line) {
			if (is_array($line) === true) {
				$answered[(string)($line['lineRef'] ?? '')] = $line;
			}
		}

		$lines = [];
		foreach ($batch['lines'] as $line) {
			$ref    = (string)$line['lineRef'];
			$answer = ($answered[$ref] ?? null);
			$status = (string)($answer['status'] ?? '');
			if ($answer === null || in_array($status, ['accepted', 'refused'], true) === false) {
				$lines[] = ['lineRef' => $ref, 'providerPaymentId' => '', 'status' => 'refused', 'reason' => 'The provider did not answer this line.'];
				continue;
			}

			$lines[] = [
				'lineRef' => $ref,
				'providerPaymentId' => (string)($answer['providerPaymentId'] ?? ''),
				'status' => $status,
				'reason' => (string)($answer['reason'] ?? ''),
			];
		}

		return $lines;

	}//end batchLinesOf()
}//end class

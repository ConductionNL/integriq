<?php

/**
 * Integriq PaymentBatchRequestedListener
 *
 * Answers the PaymentBatchRequestedEvent command: submits the batch through
 * PaymentIntentService, which validates it, resolves the payment source and
 * its binding, and refuses a binding without a batch method. It needs no
 * Nextcloud session: the service reads the source in system context.
 *
 * Every outcome is written into the event. A failure becomes a refusal code
 * (`invalid`, `no-source`, `unsupported`, `provider-error`) with a reason;
 * nothing is thrown to the caller.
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
 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener;

use InvalidArgumentException;
use OCA\Integriq\Event\PaymentBatchRequestedEvent;
use OCA\Integriq\Exception\PaymentMethodUnsupportedException;
use OCA\Integriq\Exception\PaymentSourceMissingException;
use OCA\Integriq\Service\Payment\PaymentBatchServiceInterface;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Submits a payment batch for a sibling app's PaymentBatchRequestedEvent.
 *
 * @implements IEventListener<Event>
 *
 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
 */
class PaymentBatchRequestedListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param PaymentBatchServiceInterface $payments The batch submission path.
	 * @param LoggerInterface               $logger   The logger.
	 */
	public function __construct(
		private readonly PaymentBatchServiceInterface $payments,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Answer the command.
	 *
	 * @param Event $event The dispatched event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function handle(Event $event): void {
		if ($event instanceof PaymentBatchRequestedEvent === false || $event->isHandled() === true) {
			return;
		}

		$event->setHandled(true);
		try {
			$event->setResult(result: $this->payments->submitBatch(payload: $this->payloadOf(event: $event)));
		} catch (Throwable $e) {
			$code = $this->refusalCodeFor(exception: $e);
			$this->logger->warning(
				'integriq: payment batch refused',
				['sourceApp' => $event->getSourceApp(), 'batchRef' => $event->getBatchRef(), 'code' => $code, 'error' => $e->getMessage()]
			);
			$event->setRefusal(reason: $e->getMessage(), code: $code);
		}

	}//end handle()

	/**
	 * The batch envelope for the event.
	 *
	 * @param PaymentBatchRequestedEvent $event The command.
	 *
	 * @return array<string, mixed> The envelope PaymentIntentService::submitBatch() takes.
	 */
	private function payloadOf(PaymentBatchRequestedEvent $event): array {
		$payload = [
			'batchRef' => $event->getBatchRef(),
			'debtorIban' => $event->getDebtorIban(),
			'executionDate' => $event->getExecutionDate(),
			'lines' => $event->getLines(),
		];

		$sourceSlug = $event->getSourceSlug();
		if ($sourceSlug !== null && $sourceSlug !== '') {
			$payload['sourceSlug'] = $sourceSlug;
		}

		return $payload;

	}//end payloadOf()

	/**
	 * The refusal code for a failure.
	 *
	 * @param Throwable $exception The failure.
	 *
	 * @return string One of PaymentBatchRequestedEvent::REFUSAL_CODES.
	 */
	private function refusalCodeFor(Throwable $exception): string {
		return match (true) {
			$exception instanceof InvalidArgumentException => 'invalid',
			$exception instanceof PaymentSourceMissingException => 'no-source',
			$exception instanceof PaymentMethodUnsupportedException => 'unsupported',
			default => 'provider-error',
		};

	}//end refusalCodeFor()
}//end class

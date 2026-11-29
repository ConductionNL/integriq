<?php

/**
 * Integriq PaymentBatchRequestedListener
 *
 * Answers the PaymentBatchRequestedEvent command: submits the batch through
 * PaymentBatchService, which validates it, resolves the payment source and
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

use OCA\Integriq\Event\PaymentBatchRequestedEvent;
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
	 * @param PaymentBatchServiceInterface $batches The batch submission path.
	 * @param LoggerInterface              $logger  The logger.
	 */
	public function __construct(
		private readonly PaymentBatchServiceInterface $batches,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Answer the command once; any other event is left alone.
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

		$batch = $event->getBatch();
		try {
			$event->setResult(result: $this->batches->submitBatch(payload: $batch));
		} catch (Throwable $e) {
			$code = (new PaymentRefusalCode())->codeFor(exception: $e);
			$this->logger->warning(
				'integriq: payment batch refused',
				['sourceApp' => $event->getRequester(), 'batchRef' => ($batch['batchRef'] ?? null), 'code' => $code, 'error' => $e->getMessage()]
			);
			$event->refuse(code: $code, reason: $e->getMessage());
		}

	}//end handle()
}//end class

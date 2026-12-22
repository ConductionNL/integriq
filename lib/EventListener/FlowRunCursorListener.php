<?php

/**
 * Settles the incremental cursor a flow run proposed, once the run has ended.
 *
 * @category EventListener
 * @package  OCA\Integriq\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-a-flow-advances-the-incremental-cursor-only-after-a-successful-run-req-fng-001
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener;

use OCA\Integriq\Service\Synchronization\IncrementalCursorLedger;
use OCA\OpenRegister\Event\FlowRunTerminalEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * A completed run moves the cursors its reads proposed; a failed, stopped or dead-lettered run drops them,
 * and so does a completed run in which any item write failed (OpenRegister's failed-write count).
 *
 * @template-implements IEventListener<Event>
 */
class FlowRunCursorListener implements IEventListener {

	/**
	 * The terminal status under which a proposal is applied.
	 *
	 * @var string
	 */
	private const COMPLETED = 'completed';

	/**
	 * Constructor.
	 *
	 * @param IncrementalCursorLedger $ledger The pending cursors.
	 * @param LoggerInterface         $logger Diagnostics.
	 */
	public function __construct(
		private readonly IncrementalCursorLedger $ledger,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Settle the run's proposals; a failure is logged, never thrown into the run's own write.
	 *
	 * The proposal stays on the synchronization when settling fails, so the
	 * cursor does not move and the next run reads the same records again.
	 *
	 * @param Event $event The event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-a-flow-advances-the-incremental-cursor-only-after-a-successful-run-req-fng-001
	 */
	public function handle(Event $event): void {
		if ($event instanceof FlowRunTerminalEvent === false) {
			return;
		}

		try {
			// A completed run with failed writes holds the cursor, so the next run retries those items.
			// An OpenRegister without failed-write counts on the event reports none.
			$failedWrites = 0;
			if (method_exists($event, 'getFailedWrites') === true) {
				$failedWrites = $event->getFailedWrites();
			}

			$completed = $event->getStatus() === self::COMPLETED && $failedWrites === 0;
			$settled   = $this->ledger->settle(runUuid: $event->getRunUuid(), completed: $completed);
		} catch (Throwable $exception) {
			$this->logger->error(
				'[integriq] The incremental cursor of flow run {run} could not be settled: {message}',
				['run' => $event->getRunUuid(), 'message' => $exception->getMessage(), 'exception' => $exception]
			);
			return;
		}

		if ($settled !== []) {
			$this->logger->info(
				'[integriq] Flow run {run} ended {status}; incremental cursors settled.',
				['run' => $event->getRunUuid(), 'status' => $event->getStatus(), 'settled' => $settled]
			);
		}
	}//end handle()
}//end class

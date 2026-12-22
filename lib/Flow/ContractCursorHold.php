<?php

/**
 * Holds a run's incremental cursor when a contract match leaves an item out of the write.
 *
 * An item whose target cannot be recorded in a contract never reaches the
 * write. The run still completes, so without this hold its cursor would move
 * past the item and the next poll would never read it again.
 *
 * @category Flow
 * @package  OCA\Integriq\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-a-flow-advances-the-incremental-cursor-only-after-a-successful-run-req-fng-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCA\Integriq\Service\Synchronization\IncrementalCursorLedger;
use OCA\Integriq\Service\SynchronizationServiceInterface;
use Throwable;

/**
 * Holds the cursors of a run that left an item out.
 *
 * @spec openspec/specs/synchronization-engine/spec.md
 *
 * @SuppressWarnings(PHPMD.StaticAccess) FlowNodeSupport is the stateless run-context reader every node uses.
 */
final class ContractCursorHold {
	/**
	 * Constructor.
	 *
	 * @param SynchronizationServiceInterface $service The synchronization store.
	 * @param IncrementalCursorLedger         $ledger  The pending cursors.
	 */
	public function __construct(
		private readonly SynchronizationServiceInterface $service,
		private readonly IncrementalCursorLedger $ledger,
	) {
	}//end __construct()

	/**
	 * Hold the run's cursors when the page just secured left an item out; a dry run or a run without an id holds nothing.
	 *
	 * @param ContractTargetSecurer $targets The securer of the page.
	 * @param array                 $context The run context.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-a-flow-advances-the-incremental-cursor-only-after-a-successful-run-req-fng-001
	 */
	public function holdFor(ContractTargetSecurer $targets, array $context): void {
		$runUuid = FlowNodeSupport::runUuid(context: $context);
		if ($targets->leftOut() === 0 || $runUuid === '' || FlowNodeSupport::isDryRun(context: $context) === true) {
			return;
		}

		try {
			$synchronization = $this->service->getSynchronization(id: $targets->reference());
		} catch (Throwable) {
			// No synchronization, no cursor to hold; the match itself already failed on it.
			return;
		}

		$this->ledger->holdRun(synchronization: $synchronization, runUuid: $runUuid);
	}//end holdFor()
}//end class

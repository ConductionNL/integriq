<?php

/**
 * Proposes the incremental cursor a source-paginate read reached, for the run's end to settle.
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

use OCA\Integriq\Service\Synchronization\CursorRead;
use OCA\Integriq\Service\Synchronization\IncrementalCursor;
use OCA\Integriq\Service\Synchronization\IncrementalCursorLedger;
use OCA\Integriq\Service\SynchronizationServiceInterface;
use OCP\IL10N;
use Throwable;
use UnexpectedValueException;

/**
 * One proposal per read: the highest cursor value read, and whether the read was whole.
 *
 * Nothing is proposed for a synchronization that is not incremental, in a
 * dry run, or outside a flow run (the flow tester): those never move a cursor.
 *
 * @SuppressWarnings(PHPMD.StaticAccess) FlowNodeSupport and IncrementalCursor are the stateless
 *   helpers every flow node reads its context and its watermark through.
 */
final class SourcePaginateCursor {

	/**
	 * The failure reason of a page read that is not the last page of its read.
	 *
	 * @var string
	 */
	private const READ_CONTINUES = 'read_continues';

	/**
	 * Describe the proposer.
	 *
	 * @param SynchronizationServiceInterface $service The synchronization lookup.
	 * @param IncrementalCursorLedger         $ledger  The pending cursors.
	 * @param IL10N                           $l10n    Translations.
	 */
	public function __construct(
		private readonly SynchronizationServiceInterface $service,
		private readonly IncrementalCursorLedger $ledger,
		private readonly IL10N $l10n,
	) {
	}//end __construct()

	/**
	 * Propose what a read reached.
	 *
	 * @param SourcePaginateRead                     $read            The item's read: settings, variables and cursor key.
	 * @param array                                  $synchronization The synchronization the read used.
	 * @param array{pages: array, fetchInfo: array} $sourced         The read.
	 *
	 * @return array<string, mixed>|null The pending entry after the proposal, or null when nothing was proposed.
	 *
	 * @throws FlowNodeException When a record has no cursor field value.
	 *
	 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-a-flow-advances-the-incremental-cursor-only-after-a-successful-run-req-fng-001
	 */
	public function proposeRead(SourcePaginateRead $read, array $synchronization, array $sourced): ?array {
		if ($this->proposes(read: $read, synchronization: $synchronization) === false) {
			return null;
		}

		$records = [];
		foreach ($sourced['pages'] as $page) {
			$records = array_merge($records, (array)$page['objects']);
		}

		try {
			$watermark = IncrementalCursor::highWatermark(sourceConfig: (array)($synchronization['sourceConfig'] ?? []), records: $records);
		} catch (UnexpectedValueException $missing) {
			$this->hold(read: $read);
			throw new FlowNodeException(
				message: $this->l10n->t(
					'Synchronization "%1$s" names a cursor field that a record it read does not have: %2$s',
					[$read->reference, $missing->getMessage()]
				),
				details: ['kind' => 'cursor', 'synchronization' => $read->reference],
				previous: $missing
			);
		}

		$fetchInfo = $sourced['fetchInfo'];
		$reason = ($fetchInfo['failureReason'] ?? null);

		return $this->ledger->propose(
			synchronization: $this->service->getSynchronization(id: $read->reference),
			runUuid: FlowNodeSupport::runUuid(context: $read->context),
			read: new CursorRead(
				key: $this->keyOf(read: $read),
				watermark: $watermark,
				complete: (($fetchInfo['complete'] ?? false) === true),
				failed: ($reason !== null && $reason !== self::READ_CONTINUES)
			)
		);
	}//end proposeRead()

	/**
	 * Hold a cursor key for the rest of the run: a read of it failed.
	 *
	 * @param SourcePaginateRead $read The item's read: settings, variables and cursor key.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-a-flow-advances-the-incremental-cursor-only-after-a-successful-run-req-fng-001
	 */
	public function hold(SourcePaginateRead $read): void {
		try {
			$synchronization = $this->service->getSynchronization(id: $read->reference);
		} catch (Throwable) {
			// A synchronization that cannot be read has no cursor to hold; its read failed already.
			return;
		}

		if ($this->proposes(read: $read, synchronization: $synchronization->jsonSerialize()) === false) {
			return;
		}

		$this->ledger->propose(
			synchronization: $synchronization,
			runUuid: FlowNodeSupport::runUuid(context: $read->context),
			read: new CursorRead(key: $this->keyOf(read: $read), watermark: null, complete: false, failed: true)
		);
	}//end hold()

	/**
	 * The cursor key of a read, '' for the synchronization's own cursor.
	 *
	 * @param SourcePaginateRead $read The read.
	 *
	 * @return string The key.
	 */
	private function keyOf(SourcePaginateRead $read): string {
		return (string)$read->scope?->cursorKey;
	}//end keyOf()

	/**
	 * Whether this read proposes at all: an incremental synchronization, read in a real run.
	 *
	 * @param SourcePaginateRead $read            The step's read settings.
	 * @param array              $synchronization The synchronization.
	 *
	 * @return bool
	 */
	private function proposes(SourcePaginateRead $read, array $synchronization): bool {
		return (string)($synchronization['syncMode'] ?? 'full') === 'incremental'
			&& FlowNodeSupport::isDryRun(context: $read->context) === false
			&& FlowNodeSupport::runUuid(context: $read->context) !== '';
	}//end proposes()
}//end class

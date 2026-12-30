<?php

/**
 * Unit tests for IncrementalCursorLedger: a run's cursor proposal is applied only when the run completed.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Synchronization
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-a-flow-advances-the-incremental-cursor-only-after-a-successful-run-req-fng-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Synchronization;

use OCA\Integriq\Service\Synchronization\CursorRead;
use OCA\Integriq\Service\Synchronization\IncrementalCursorLedger;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\TestCase;

/**
 * The ledger over an in-memory synchronization store.
 */
class IncrementalCursorLedgerTest extends TestCase {

	/**
	 * The stored synchronization's data, as the store holds it.
	 *
	 * @var array<string, mixed>
	 */
	private array $stored = [];

	/**
	 * The ledger under test.
	 *
	 * @var IncrementalCursorLedger
	 */
	private IncrementalCursorLedger $ledger;

	/**
	 * Build the ledger over an object service that reads and writes `$stored`.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->stored = ['slug' => 'issues', 'syncMode' => 'incremental', 'cursorWatermark' => '2026-12-01T00:00:00Z'];
		$objects = $this->createMock(ObjectService::class);
		$objects->method('saveObject')->willReturnCallback(
			function ($object): ObjectEntity {
				$this->stored = $object;
				return $this->entity();
			}
		);
		$objects->method('findAll')->willReturnCallback(
			function (array $config): array {
				$run = $config['filters']['pendingCursorRun'];
				if (($this->stored['pendingCursorRun'] ?? null) !== $run) {
					return ['results' => []];
				}

				return ['results' => [$this->entity()]];
			}
		);

		$this->ledger = new IncrementalCursorLedger(objectService: $objects);

	}//end setUp()

	/**
	 * A completed run moves the cursor to the highest watermark its reads proposed.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#scenario-a-completed-run-advances-the-cursor
	 */
	public function testACompletedRunAdvancesTheCursor(): void {
		$this->propose(run: 'run-1', read: new CursorRead(key: '', watermark: '2026-12-05T00:00:00Z', complete: false, failed: false));
		$this->propose(run: 'run-1', read: new CursorRead(key: '', watermark: '2026-12-04T00:00:00Z', complete: true, failed: false));

		$this->assertSame('2026-12-01T00:00:00Z', $this->stored['cursorWatermark'], 'nothing moves before the run ends');

		$settled = $this->ledger->settle(runUuid: 'run-1', completed: true);

		$this->assertSame('2026-12-05T00:00:00Z', $this->stored['cursorWatermark'], 'the highest value, not the last');
		$this->assertNull($this->stored['pendingCursorRun']);
		$this->assertNull($this->stored['pendingCursor']);
		$this->assertSame([['synchronization' => 'sync-uuid', 'applied' => ['@default' => '2026-12-05T00:00:00Z']]], $settled);

	}//end testACompletedRunAdvancesTheCursor()

	/**
	 * A backfill that runs in slices proposes page by page over several processes; the cursor moves
	 * only when the run completes, and a run cancelled between slices leaves it where it was.
	 *
	 * The pages pass reads `fields.updated`; the relations pass reads the same issues with only their
	 * parent and links, so its pages carry no watermark and only move `complete` to its last page.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/tasks.md
	 */
	public function testASlicedRunMovesTheCursorOnlyWhenItCompletes(): void {
		$this->propose(run: 'backfill', read: new CursorRead(key: '', watermark: '2026-12-03T00:00:00Z', complete: false, failed: false));
		$this->propose(run: 'backfill', read: new CursorRead(key: '', watermark: '2026-12-06T00:00:00Z', complete: true, failed: false));
		$this->propose(run: 'backfill', read: new CursorRead(key: '', watermark: null, complete: false, failed: false));
		$this->assertSame('2026-12-01T00:00:00Z', $this->stored['cursorWatermark'], 'paused between slices: nothing moved');
		$this->propose(run: 'backfill', read: new CursorRead(key: '', watermark: null, complete: true, failed: false));

		$this->ledger->settle(runUuid: 'backfill', completed: true);

		$this->assertSame('2026-12-06T00:00:00Z', $this->stored['cursorWatermark']);

		$this->propose(run: 'cancelled', read: new CursorRead(key: '', watermark: '2026-12-09T00:00:00Z', complete: false, failed: false));
		$this->ledger->settle(runUuid: 'cancelled', completed: false);

		$this->assertSame('2026-12-06T00:00:00Z', $this->stored['cursorWatermark'], 'a cancelled backfill moves nothing');
	}//end testASlicedRunMovesTheCursorOnlyWhenItCompletes()

	/**
	 * A failed run leaves the cursor where it was and drops its proposal.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#scenario-a-failed-run-leaves-the-cursor
	 */
	public function testAFailedRunLeavesTheCursor(): void {
		$this->propose(run: 'run-1', read: new CursorRead(key: '', watermark: '2026-12-05T00:00:00Z', complete: true, failed: false));

		$this->ledger->settle(runUuid: 'run-1', completed: false);

		$this->assertSame('2026-12-01T00:00:00Z', $this->stored['cursorWatermark']);
		$this->assertNull($this->stored['pendingCursorRun']);

	}//end testAFailedRunLeavesTheCursor()

	/**
	 * A read that never reached its last page, or had a failed page, never moves the cursor even in a completed run.
	 *
	 * @return void
	 */
	public function testAnIncompleteOrFailedReadNeverMovesTheCursor(): void {
		$this->propose(run: 'run-1', read: new CursorRead(key: '', watermark: '2026-12-05T00:00:00Z', complete: false, failed: false));
		$this->ledger->settle(runUuid: 'run-1', completed: true);
		$this->assertSame('2026-12-01T00:00:00Z', $this->stored['cursorWatermark'], 'incomplete');

		$this->propose(run: 'run-2', read: new CursorRead(key: '', watermark: '2026-12-05T00:00:00Z', complete: false, failed: true));
		$this->propose(run: 'run-2', read: new CursorRead(key: '', watermark: '2026-12-06T00:00:00Z', complete: true, failed: false));
		$this->ledger->settle(runUuid: 'run-2', completed: true);
		$this->assertSame('2026-12-01T00:00:00Z', $this->stored['cursorWatermark'], 'a failed page holds the key for the rest of the run');

	}//end testAnIncompleteOrFailedReadNeverMovesTheCursor()

	/**
	 * A run that left an item out keeps every cursor key where it was, also when it completes.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#scenario-a-left-out-item-holds-the-cursor
	 */
	public function testAHeldRunNeverMovesAnyCursor(): void {
		$this->propose(run: 'run-1', read: new CursorRead(key: '', watermark: '2026-12-05T00:00:00Z', complete: true, failed: false));
		$this->propose(run: 'run-1', read: new CursorRead(key: 'repo-a', watermark: '2026-12-05T00:00:00Z', complete: true, failed: false));
		$this->ledger->holdRun(synchronization: $this->entity(), runUuid: 'run-1');
		$this->propose(run: 'run-1', read: new CursorRead(key: 'repo-b', watermark: '2026-12-06T00:00:00Z', complete: true, failed: false));

		$settled = $this->ledger->settle(runUuid: 'run-1', completed: true);

		$this->assertSame('2026-12-01T00:00:00Z', $this->stored['cursorWatermark']);
		$this->assertArrayNotHasKey('cursorWatermarks', $this->stored);
		$this->assertNull($this->stored['pendingCursor']);
		$this->assertSame([['synchronization' => 'sync-uuid', 'applied' => []]], $settled);

	}//end testAHeldRunNeverMovesAnyCursor()

	/**
	 * A hold belongs to its run: the next run that leaves nothing out moves the cursor again.
	 *
	 * @return void
	 */
	public function testAHoldEndsWithItsRun(): void {
		$this->ledger->holdRun(synchronization: $this->entity(), runUuid: 'run-1');
		$this->propose(run: 'run-2', read: new CursorRead(key: '', watermark: '2026-12-05T00:00:00Z', complete: true, failed: false));

		$this->ledger->settle(runUuid: 'run-2', completed: true);

		$this->assertSame('2026-12-05T00:00:00Z', $this->stored['cursorWatermark']);

	}//end testAHoldEndsWithItsRun()

	/**
	 * Each cursor key keeps its own watermark; one repository's read never moves another's.
	 *
	 * @return void
	 */
	public function testEachCursorKeyAdvancesOnItsOwn(): void {
		$this->propose(run: 'run-1', read: new CursorRead(key: 'acme/one', watermark: '2026-12-02T00:00:00Z', complete: true, failed: false));
		$this->propose(run: 'run-1', read: new CursorRead(key: 'acme/two', watermark: '2026-12-09T00:00:00Z', complete: false, failed: true));

		$this->ledger->settle(runUuid: 'run-1', completed: true);

		$this->assertSame(['acme/one' => '2026-12-02T00:00:00Z'], $this->stored['cursorWatermarks']);
		$this->assertSame('2026-12-01T00:00:00Z', $this->stored['cursorWatermark'], 'the synchronization\'s own cursor is untouched');
		$this->assertSame('2026-12-02T00:00:00Z', IncrementalCursorLedger::watermarkOf(synchronization: $this->stored, key: 'acme/one'));
		$this->assertNull(IncrementalCursorLedger::watermarkOf(synchronization: $this->stored, key: 'acme/two'));

	}//end testEachCursorKeyAdvancesOnItsOwn()

	/**
	 * A watermark never moves back, and a newer run's proposal replaces an older run's.
	 *
	 * @return void
	 */
	public function testTheCursorNeverMovesBackAndTheLatestRunOwnsTheProposal(): void {
		$this->propose(run: 'run-1', read: new CursorRead(key: '', watermark: '2026-11-01T00:00:00Z', complete: true, failed: false));
		$this->ledger->settle(runUuid: 'run-1', completed: true);
		$this->assertSame('2026-12-01T00:00:00Z', $this->stored['cursorWatermark']);

		$this->propose(run: 'run-2', read: new CursorRead(key: '', watermark: '2026-12-07T00:00:00Z', complete: true, failed: false));
		$this->propose(run: 'run-3', read: new CursorRead(key: '', watermark: '2026-12-03T00:00:00Z', complete: true, failed: false));
		$this->assertSame([], $this->ledger->settle(runUuid: 'run-2', completed: true), 'run-2 no longer owns the proposal');
		$this->ledger->settle(runUuid: 'run-3', completed: true);
		$this->assertSame('2026-12-03T00:00:00Z', $this->stored['cursorWatermark']);

	}//end testTheCursorNeverMovesBackAndTheLatestRunOwnsTheProposal()

	/**
	 * Settling is idempotent: a second terminal event for the run finds nothing.
	 *
	 * @return void
	 */
	public function testSettlingTwiceIsHarmless(): void {
		$this->propose(run: 'run-1', read: new CursorRead(key: '', watermark: '2026-12-05T00:00:00Z', complete: true, failed: false));

		$this->ledger->settle(runUuid: 'run-1', completed: true);
		$this->stored['cursorWatermark'] = 'reset by hand';

		$this->assertSame([], $this->ledger->settle(runUuid: 'run-1', completed: true));
		$this->assertSame('reset by hand', $this->stored['cursorWatermark']);
		$this->assertSame([], $this->ledger->settle(runUuid: '', completed: true));

	}//end testSettlingTwiceIsHarmless()

	/**
	 * Propose against the stored synchronization.
	 *
	 * @param string     $run  The run.
	 * @param CursorRead $read The read.
	 *
	 * @return void
	 */
	private function propose(string $run, CursorRead $read): void {
		$this->ledger->propose(synchronization: $this->entity(), runUuid: $run, read: $read);
	}//end propose()

	/**
	 * The stored synchronization as an entity.
	 *
	 * @return ObjectEntity The entity.
	 */
	private function entity(): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid('sync-uuid');
		$entity->setObject($this->stored);

		return $entity;
	}//end entity()
}//end class

<?php

/**
 * THE KEEP-RULE FOR DUPLICATE CONTRACTS.
 *
 * Deleting the wrong contract is worse than leaving the duplicate: the engine
 * would re-create the object it maps. `synchronization-engine` REQ-013 refuses
 * to do this automatically for exactly that reason, so the rule this command
 * uses has to be pinned rather than assumed.
 *
 * Survivor = a row with a `targetId` before one without, then the newest
 * `sourceLastChecked`, ties broken on uuid so a dry run and an apply always
 * choose the same row. A row that points to another target object than the
 * survivor is reported, never deleted.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Command
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Command;

use OCA\Integriq\Command\DedupeContracts;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests for the duplicate-contract keep-rule.
 */
class DedupeContractsTest extends TestCase {

	/**
	 * Build a contract payload.
	 *
	 * @param string $uuid The contract uuid.
	 * @param string $origin The origin id.
	 * @param string $checked The sourceLastChecked stamp.
	 *
	 * @return array The payload.
	 */
	private function contract(string $uuid, string $origin, string $checked): array {
		return ['uuid' => $uuid, 'originId' => $origin, 'sourceLastChecked' => $checked, 'originHash' => 'hash'];
	}//end contract()

	/**
	 * The newest sourceLastChecked survives and everything older goes. These are
	 * the timestamps actually observed on probe origin 86bee4b2, which had
	 * accumulated nine contracts, one per run.
	 *
	 * @return void
	 */
	public function testKeepsTheNewestAndDeletesTheRest(): void {
		$plan = DedupeContracts::planDeletions(
			contracts: [
				$this->contract('a', 'origin-1', '2026-08-20T02:29:34+00:00'),
				$this->contract('b', 'origin-1', '2026-08-20T11:08:02+00:00'),
				$this->contract('c', 'origin-1', '2026-08-20T08:12:01+00:00'),
			]
		);

		$this->assertSame(['origin-1' => 'b'], $plan['keep']);
		$this->assertEqualsCanonicalizing(['a', 'c'], $plan['delete']);
	}//end testKeepsTheNewestAndDeletesTheRest()

	/**
	 * Each origin is deduped independently — one survivor per origin, not one
	 * survivor per synchronization.
	 *
	 * @return void
	 */
	public function testEachOriginKeepsItsOwnSurvivor(): void {
		$plan = DedupeContracts::planDeletions(
			contracts: [
				$this->contract('a1', 'origin-1', '2026-08-20T01:00:00+00:00'),
				$this->contract('a2', 'origin-1', '2026-08-20T02:00:00+00:00'),
				$this->contract('b1', 'origin-2', '2026-08-20T03:00:00+00:00'),
			]
		);

		$this->assertSame(['origin-1' => 'a2', 'origin-2' => 'b1'], $plan['keep']);
		$this->assertSame(['a1'], $plan['delete']);
	}//end testEachOriginKeepsItsOwnSurvivor()

	/**
	 * A single contract is not a duplicate. The common case must delete NOTHING.
	 *
	 * @return void
	 */
	public function testASingleContractIsNeverDeleted(): void {
		$plan = DedupeContracts::planDeletions(
			contracts: [$this->contract('only', 'origin-1', '2026-08-20T01:00:00+00:00')]
		);

		$this->assertSame(['origin-1' => 'only'], $plan['keep']);
		$this->assertSame([], $plan['delete']);
	}//end testASingleContractIsNeverDeleted()

	/**
	 * Ties break deterministically, so a dry run predicts exactly what an apply
	 * does. Without this a re-sort could keep a different row than the one the
	 * operator was shown.
	 *
	 * @return void
	 */
	public function testTiesBreakDeterministically(): void {
		$stamp = '2026-08-20T02:00:00+00:00';

		$first = DedupeContracts::planDeletions(
			contracts: [
				$this->contract('aaa', 'origin-1', $stamp),
				$this->contract('zzz', 'origin-1', $stamp),
			]
		);
		$reordered = DedupeContracts::planDeletions(
			contracts: [
				$this->contract('zzz', 'origin-1', $stamp),
				$this->contract('aaa', 'origin-1', $stamp),
			]
		);

		$this->assertSame($first['keep'], $reordered['keep']);
		$this->assertSame($first['delete'], $reordered['delete']);
	}//end testTiesBreakDeterministically()

	/**
	 * A contract with no sourceLastChecked sorts oldest, so a row that HAS been
	 * checked always beats one that has not.
	 *
	 * @return void
	 */
	public function testAnUncheckedContractLosesToACheckedOne(): void {
		$plan = DedupeContracts::planDeletions(
			contracts: [
				['uuid' => 'never', 'originId' => 'origin-1'],
				$this->contract('checked', 'origin-1', '2026-08-20T01:00:00+00:00'),
			]
		);

		$this->assertSame(['origin-1' => 'checked'], $plan['keep']);
		$this->assertSame(['never'], $plan['delete']);
	}//end testAnUncheckedContractLosesToACheckedOne()

	/**
	 * A row carrying `id` rather than `uuid` is still identifiable — that is the
	 * shape every contract read back from OpenRegister has, and the shape whose
	 * mishandling caused the duplicates in the first place.
	 *
	 * @return void
	 */
	public function testIdIsAcceptedAsTheIdentity(): void {
		$plan = DedupeContracts::planDeletions(
			contracts: [
				['id' => 'from-id-old', 'originId' => 'origin-1', 'sourceLastChecked' => '2026-08-20T01:00:00+00:00'],
				['id' => 'from-id-new', 'originId' => 'origin-1', 'sourceLastChecked' => '2026-08-20T02:00:00+00:00'],
			]
		);

		$this->assertSame(['origin-1' => 'from-id-new'], $plan['keep']);
		$this->assertSame(['from-id-old'], $plan['delete']);
	}//end testIdIsAcceptedAsTheIdentity()

	/**
	 * A row we cannot identify, or cannot group, is LEFT ALONE. Guessing is how a
	 * cleanup deletes the wrong contract, which is the risk REQ-013 names.
	 *
	 * @return void
	 */
	public function testUnidentifiableOrUngroupableRowsAreLeftAlone(): void {
		$plan = DedupeContracts::planDeletions(
			contracts: [
				['originId' => 'origin-1', 'sourceLastChecked' => '2026-08-20T09:00:00+00:00'],
				['uuid' => 'no-origin', 'sourceLastChecked' => '2026-08-20T09:00:00+00:00'],
				$this->contract('real', 'origin-1', '2026-08-20T01:00:00+00:00'),
			]
		);

		// The uuid-less and origin-less rows are neither kept nor deleted, and the
		// one real contract for origin-1 is not treated as a duplicate of them.
		$this->assertSame(['origin-1' => 'real'], $plan['keep']);
		$this->assertSame([], $plan['delete']);
	}//end testUnidentifiableOrUngroupableRowsAreLeftAlone()

	/**
	 * The heaviest real grouping observed: 321 contracts for one pair. All but one
	 * go, and the survivor is the newest.
	 *
	 * @return void
	 */
	public function testCollapsesALargeGroupingToOne(): void {
		$contracts = [];
		for ($i = 1; $i <= 321; $i++) {
			$contracts[] = $this->contract(
				sprintf('uuid-%03d', $i),
				'origin-1',
				sprintf('2026-08-20T%02d:%02d:00+00:00', intdiv($i, 60), ($i % 60))
			);
		}

		$plan = DedupeContracts::planDeletions(contracts: $contracts);

		$this->assertCount(1, $plan['keep']);
		$this->assertCount(320, $plan['delete']);
		$this->assertSame('uuid-321', $plan['keep']['origin-1']);
		$this->assertNotContains('uuid-321', $plan['delete']);
	}//end testCollapsesALargeGroupingToOne()

	/**
	 * A contract that points to another target object than the survivor is left alone, in whatever order the rows come.
	 *
	 * @return void
	 */
	public function testAContractWithAnotherTargetIsLeftAlone(): void {
		$contracts = [
			$this->contract('engine', 'origin-1', '2026-08-20T01:00:00+00:00') + ['targetId' => 'object-1'],
			$this->contract('flow', 'origin-1', '2026-08-20T02:00:00+00:00') + ['targetId' => 'object-2'],
		];

		foreach ([$contracts, array_reverse($contracts)] as $rows) {
			$this->assertSame(
				['keep' => ['origin-1' => 'flow'], 'delete' => [], 'otherTarget' => ['engine']],
				DedupeContracts::planDeletions(contracts: $rows)
			);
		}
	}//end testAContractWithAnotherTargetIsLeftAlone()

	/**
	 * A sub-object's contract never replaces the contract of the source object with its origin id.
	 *
	 * @return void
	 */
	public function testASubObjectContractIsGroupedApart(): void {
		$source = $this->contract('source', 'origin-1', '2026-08-20T01:00:00+00:00') + ['targetId' => null, 'targetLastAction' => 'delete'];
		$subObject = ['uuid' => 'sub', 'originId' => 'origin-1', 'targetId' => 'sub-object-1'];

		$this->assertSame(
			['keep' => ['origin-1' => 'source', 'origin-1 (sub-object)' => 'sub'], 'delete' => [], 'otherTarget' => []],
			DedupeContracts::planDeletions(contracts: [$source, $subObject])
		);
	}//end testASubObjectContractIsGroupedApart()

	/**
	 * A claimed contract has no origin hash yet, but it is a source object's.
	 *
	 * @return void
	 */
	public function testAClaimedContractIsNoSubObject(): void {
		$claimed = ['uuid' => 'claimed', 'originId' => 'origin-1', 'targetId' => 'object-1', 'targetLastAction' => 'claimed'];
		$written = $this->contract('written', 'origin-1', '2026-08-20T01:00:00+00:00') + ['targetId' => 'object-1'];

		$this->assertSame(
			['keep' => ['origin-1' => 'written'], 'delete' => ['claimed'], 'otherTarget' => []],
			DedupeContracts::planDeletions(contracts: [$claimed, $written])
		);
	}//end testAClaimedContractIsNoSubObject()

	/**
	 * Of several contracts that point to the same other object, one is left alone and the rest are duplicates.
	 *
	 * @return void
	 */
	public function testOneContractPerOtherObjectIsLeftAlone(): void {
		$plan = DedupeContracts::planDeletions(
			contracts: [
				$this->contract('survivor', 'origin-1', '2026-08-20T03:00:00+00:00') + ['targetId' => 'object-x'],
				$this->contract('y-new', 'origin-1', '2026-08-20T02:00:00+00:00') + ['targetId' => 'object-y'],
				$this->contract('y-old', 'origin-1', '2026-08-20T01:00:00+00:00') + ['targetId' => 'object-y'],
			]
		);

		$this->assertSame(['keep' => ['origin-1' => 'survivor'], 'delete' => ['y-old'], 'otherTarget' => ['y-new']], $plan);
	}//end testOneContractPerOtherObjectIsLeftAlone()

	/**
	 * A contract that points to the survivor's own target object is a plain duplicate.
	 *
	 * @return void
	 */
	public function testAContractWithTheSameTargetIsDeleted(): void {
		$plan = DedupeContracts::planDeletions(
			contracts: [
				$this->contract('old', 'origin-1', '2026-08-20T01:00:00+00:00') + ['targetId' => 'object-1'],
				$this->contract('new', 'origin-1', '2026-08-20T02:00:00+00:00') + ['targetId' => 'object-1'],
			]
		);

		$this->assertSame(['keep' => ['origin-1' => 'new'], 'delete' => ['old'], 'otherTarget' => []], $plan);
	}//end testAContractWithTheSameTargetIsDeleted()

	/**
	 * A contract without a target goes, even when it was checked last.
	 *
	 * @return void
	 */
	public function testAContractWithATargetBeatsANewerOneWithout(): void {
		$plan = DedupeContracts::planDeletions(
			contracts: [
				$this->contract('mapped', 'origin-1', '2026-08-20T01:00:00+00:00') + ['targetId' => 'object-1'],
				$this->contract('emptied', 'origin-1', '2026-08-20T03:00:00+00:00') + ['targetId' => ''],
				$this->contract('null', 'origin-1', '2026-08-20T02:00:00+00:00') + ['targetId' => null],
			]
		);

		$this->assertSame(['origin-1' => 'mapped'], $plan['keep']);
		$this->assertEqualsCanonicalizing(['emptied', 'null'], $plan['delete']);
		$this->assertSame([], $plan['otherTarget']);
	}//end testAContractWithATargetBeatsANewerOneWithout()

	/**
	 * Run the command on one synchronization with a same-target duplicate (optional) and a pair with different targets.
	 *
	 * @param bool $apply Whether to pass --apply.
	 * @param bool $sameTarget Whether the same-target duplicate exists.
	 * @param string[] $removed The uuids OpenRegister reports as deleted.
	 *
	 * @return array{0: CommandTester, 1: array<int, string[]>} The finished tester and the uuid lists handed to the bulk delete.
	 */
	private function runCommand(bool $apply, bool $sameTarget = true, array $removed = ['dup-old']): array {
		$rows = [
			$this->contract('engine', 'origin-1', '2026-08-20T01:00:00+00:00') + ['targetId' => 'object-1'],
			$this->contract('flow', 'origin-1', '2026-08-20T02:00:00+00:00') + ['targetId' => 'object-2'],
			$this->contract('dup-new', 'origin-2', '2026-08-20T02:00:00+00:00') + ['targetId' => 'object-3'],
		];
		if ($sameTarget === true) {
			$rows[] = $this->contract('dup-old', 'origin-2', '2026-08-20T01:00:00+00:00') + ['targetId' => 'object-3'];
		}

		$contracts = $this->createMock(SynchronizationContractServiceInterface::class);
		$contracts->method('findAllObjects')->willReturn(
			array_map(fn (array $row) => ObjectServiceMockBuilder::objectEntity($this, $row, $row['uuid']), $rows)
		);

		$handed = [];
		$objects = $this->createMock(OrObjectService::class);
		$objects->method('deleteObjects')->willReturnCallback(
			static function (array $uuids) use (&$handed, $removed): array {
				$handed[] = $uuids;
				return ['deleted_uuids' => $removed, 'skipped_uuids' => []];
			}
		);

		$options = ['--synchronization' => 'sync-1'];
		if ($apply === true) {
			$options['--apply'] = true;
		}

		$tester = new CommandTester(new DedupeContracts($contracts, $objects));
		$tester->execute($options);

		return [$tester, $handed];
	}//end runCommand()

	/**
	 * A dry run deletes nothing and names the contract it would leave alone, with what to do about it.
	 *
	 * @return void
	 */
	public function testADryRunReportsTheContractLeftAlone(): void {
		[$tester, $handed] = $this->runCommand(apply: false);

		$this->assertSame(0, $tester->getStatusCode());
		$this->assertSame([], $handed);
		$this->assertStringContainsString('points to another target object: engine', $tester->getDisplay());
		$this->assertStringContainsString('Duplicates planned:   1', $tester->getDisplay());
		$this->assertStringContainsString('Other target, left alone: 1', $tester->getDisplay());
		$this->assertStringContainsString('A complete full sweep normally retires the extra object', $tester->getDisplay());
		$this->assertStringContainsString('Check a pair that stays by hand', $tester->getDisplay());
	}//end testADryRunReportsTheContractLeftAlone()

	/**
	 * An apply deletes the same-target duplicate only, and the contract left alone is no shortfall.
	 *
	 * @return void
	 */
	public function testAnApplyDeletesOnlyTheSameTargetDuplicate(): void {
		[$tester, $handed] = $this->runCommand(apply: true);

		$this->assertSame(0, $tester->getStatusCode());
		$this->assertSame([['dup-old']], $handed);
		$this->assertStringContainsString('Duplicates DELETED:   1', $tester->getDisplay());
		$this->assertStringContainsString('Other target, left alone: 1', $tester->getDisplay());
		$this->assertStringContainsString('A complete full sweep normally retires the extra object', $tester->getDisplay());
		$this->assertStringContainsString('Check a pair that stays by hand', $tester->getDisplay());
	}//end testAnApplyDeletesOnlyTheSameTargetDuplicate()

	/**
	 * With nothing but a pair of different targets an apply deletes nothing, reports the pair and succeeds.
	 *
	 * @return void
	 */
	public function testAnApplyWithOnlyDifferentTargetsDeletesNothing(): void {
		[$tester, $handed] = $this->runCommand(apply: true, sameTarget: false);

		$this->assertSame(0, $tester->getStatusCode());
		$this->assertSame([], $handed);
		$this->assertStringContainsString('points to another target object: engine', $tester->getDisplay());
	}//end testAnApplyWithOnlyDifferentTargetsDeletesNothing()

	/**
	 * An apply that deletes fewer contracts than planned still fails.
	 *
	 * @return void
	 */
	public function testAShortfallStillFails(): void {
		[$tester] = $this->runCommand(apply: true, removed: []);

		$this->assertSame(1, $tester->getStatusCode());
		$this->assertStringContainsString('Planned 1 deletions but OpenRegister removed 0', $tester->getDisplay());
	}//end testAShortfallStillFails()
}//end class

<?php

/**
 * Unit tests for the rules for source objects with more than one contract (REQ-027).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Synchronization
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Synchronization;

use OCA\Integriq\Service\Synchronization\ContractDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which contract to use, and which targets a deletion pass may retire.
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-contracts-are-found-under-every-identifier-of-their-synchronization-req-027
 */
class ContractDoublesTest extends TestCase {

	/**
	 * Contracts of one origin id, and the uuid of the one to use.
	 *
	 * @return array<string, array{0: array<int, array>, 1: string|null, 2: string[], 3: string|null}>
	 */
	public static function preferredContracts(): array {
		$contract = static fn (string $uuid, ?string $action, ?string $targetId = 'target'): array
			=> ['uuid' => $uuid, 'synchronizationId' => $uuid, 'originHash' => $action === 'claimed' ? null : 'hash', 'targetId' => $targetId, 'targetLastAction' => $action];
		$subObject = ['uuid' => 'sub', 'synchronizationId' => 'engine', 'targetId' => 'sub-target'];
		$engine = $contract('engine', 'update');
		$flow = $contract('flow', 'updated');
		$other = $contract('other', 'update');

		return [
			'none' => [[], 'flow', [], null],
			'first without a reference' => [[$engine, $flow], null, [], 'engine'],
			'own reference between two written' => [[$engine, $flow], 'flow', [], 'flow'],
			'written before own reference' => [[$engine, $contract('flow', 'claimed')], 'flow', [], 'engine'],
			'written before claimed' => [[$contract('engine', 'claimed'), $flow], null, [], 'flow'],
			'a new uuid after a delete is not written' => [[$contract('engine', 'delete'), $flow], null, [], 'flow'],
			'a new uuid after a purge is not written' => [[$contract('engine', 'purge'), $flow], null, [], 'flow'],
			'without a last action counts as written' => [[$contract('engine', 'claimed'), $contract('flow', null)], null, [], 'flow'],
			'claimed before emptied' => [[$contract('engine', 'delete', null), $contract('flow', 'claimed')], 'engine', [], 'flow'],
			'an empty string is no target' => [[$contract('engine', 'update', ''), $contract('flow', 'claimed')], null, [], 'flow'],
			'own reference between two emptied' => [[$contract('engine', 'delete', null), $contract('flow', 'delete', null)], 'flow', [], 'flow'],
			'emptied, claimed and written' => [
				[$contract('engine', 'delete', null), $contract('third', 'claimed'), $flow], 'engine', [], 'flow',
			],
			'own and emptied before another one written' => [[$other, $contract('engine', 'delete', null)], null, ['engine', 'flow'], 'engine'],
			'written within the own contracts' => [
				[$other, $contract('engine', 'claimed'), $flow], null, ['engine', 'flow'], 'flow',
			],
			'a source object without a target before a sub-object' => [[$subObject, $contract('engine', 'delete', null)], null, ['engine'], 'engine'],
			'a claimed source object before a sub-object' => [[$subObject, $contract('engine', 'claimed')], null, [], 'engine'],
			'written before kept and flagged' => [[$contract('engine', 'keepAndFlag'), $flow], 'engine', [], 'flow'],
			'written before ended' => [[$contract('engine', 'markEnded'), $flow], 'engine', [], 'flow'],
			'written before absent' => [[array_merge($engine, ['absentAtSource' => true]), $flow], 'engine', [], 'flow'],
			'flagged before claimed' => [[$contract('engine', 'claimed'), $contract('flow', 'keepAndFlag')], 'engine', [], 'flow'],
			'flagged when there is no other' => [[$contract('engine', 'markEnded')], null, [], 'engine'],
			'another one when there is no own contract' => [[$other], null, ['engine', 'flow'], 'other'],
		];
	}//end preferredContracts()

	/**
	 * Own contracts first, then one that is not of a sub-object, then a written object, then a claimed uuid, then the reference, then the first one.
	 *
	 * @param array<int, array> $contracts      The contracts.
	 * @param string|null       $reference      The reference to prefer.
	 * @param string[]          $ownIdentifiers The synchronization's identifiers.
	 * @param string|null       $expected       The uuid of the contract to use.
	 *
	 * @return void
	 */
	#[DataProvider('preferredContracts')]
	public function testPreferred(array $contracts, ?string $reference, array $ownIdentifiers, ?string $expected): void {
		$this->assertSame($expected, (ContractDoubles::preferred($contracts, $reference, $ownIdentifiers)['uuid'] ?? null));
	}//end testPreferred()

	/**
	 * A sub-object uses its own contract before that of a source object with the same origin id, and an own one before another's.
	 *
	 * @return void
	 */
	public function testPreferredForSubObject(): void {
		$item = ['uuid' => 'item', 'synchronizationId' => 'engine', 'originHash' => 'hash', 'targetId' => 'item-target', 'targetLastAction' => 'update'];
		$subObject = ['uuid' => 'sub', 'synchronizationId' => 'engine', 'targetId' => 'sub-target'];
		$other = array_merge($subObject, ['uuid' => 'other', 'synchronizationId' => 'other']);

		$this->assertSame('sub', ContractDoubles::preferredForSubObject([$other, $item, $subObject], ['engine'])['uuid']);
		$this->assertSame('item', ContractDoubles::preferredForSubObject([$other, $item], ['engine'])['uuid']);
		$this->assertNull(ContractDoubles::preferredForSubObject([], ['engine']));
	}//end testPreferredForSubObject()

	/**
	 * Contracts as `[target id, origin id, whether it is of a sub-object]`, what the run kept and saw, and the plan.
	 *
	 * @return array<string, array{0: array, 1: array, 2: array, 3: array}>
	 */
	public static function deletionPlans(): array {
		$double = [['a1', 'a'], ['a2', 'a']];
		$plan = static fn (array $retire, array $doubles, int $candidates, int $total): array
			=> ['retire' => $retire, 'doubles' => $doubles, 'candidates' => $candidates, 'total' => $total];

		return [
			'nothing missing' => [[['a1', 'a']], ['a1'], [], $plan([], [], 0, 1)],
			'a disappeared object' => [[['a1', 'a'], ['b1', 'b']], ['a1'], [], $plan(['b1'], [], 1, 2)],
			'a double' => [$double, ['a1'], [], $plan([], ['a2' => [['a1']]], 0, 1)],
			'two kept, one missing' => [[...$double, ['a3', 'a']], ['a1', 'a2'], [], $plan([], ['a3' => [['a1', 'a2']]], 0, 1)],
			'one kept, two missing' => [[...$double, ['a3', 'a']], ['a1'], [], $plan([], ['a2' => [['a1']], 'a3' => [['a1']]], 0, 1)],
			'seen without a kept target' => [$double, [], ['a'], $plan([], ['a1' => [[]], 'a2' => [[]]], 0, 1)],
			'a disappeared double counts once' => [$double, [], [], $plan(['a1', 'a2'], [], 1, 1)],
			'without an origin id each stands alone' => [[['x', ''], ['y', null], ['z', '']], ['x'], [], $plan(['y', 'z'], [], 2, 3)],
			'an empty seen id protects nothing' => [[['x', ''], ['y', null]], [], [''], $plan(['x', 'y'], [], 2, 2)],
			'numeric ids' => [[[12, 7], [13, 7]], ['12'], [7], $plan([], [13 => [['12']]], 0, 1)],
			'a shared target of two source objects' => [
				[['shared', 'a'], ['shared', 'b'], ['b1', 'b'], ['shared', 'c']], ['b1'], ['a'], $plan([], ['shared' => [[], ['b1']]], 1, 3),
			],
			'a sub-object next to a source object with its origin id' => [
				[['a1', 'a'], ['sub', 'a', true]], ['a1'], [], $plan([], ['sub' => [[]]], 1, 2),
			],
			'a sub-object with an origin id of its own' => [[['a1', 'a'], ['sub', 'b', true]], ['a1'], ['a'], $plan(['sub'], [], 1, 2)],
			'a sub-object and its source object both gone' => [[['a1', 'a'], ['sub', 'a', true]], [], [], $plan(['a1', 'sub'], [], 2, 2)],
			'a contract without a target does not count' => [[['', 'a'], [null, 'b'], ['c1', 'c']], [null], [], $plan(['c1'], [], 1, 1)],
		];
	}//end deletionPlans()

	/**
	 * A target of a source object that is still there is only a candidate double.
	 *
	 * @param array $contracts The contracts.
	 * @param array $kept      The kept target ids.
	 * @param array $seen      The seen origin ids.
	 * @param array $expected  The plan.
	 *
	 * @return void
	 */
	#[DataProvider('deletionPlans')]
	public function testDeletionPlan(array $contracts, array $kept, array $seen, array $expected): void {
		$contracts = array_map(
			static fn (array $contract): array
				=> ['targetId' => $contract[0], 'originId' => $contract[1], 'originHash' => isset($contract[2]) === true ? null : 'hash'],
			$contracts
		);

		$this->assertSame($expected, ContractDoubles::deletionPlan($contracts, $kept, $seen));
	}//end testDeletionPlan()

	/**
	 * The kept targets per source object, and whether the target is a duplicate when only `live` and `double` exist.
	 *
	 * @return array<string, array{0: array, 1: bool, 2?: string}>
	 */
	public static function duplicates(): array {
		return [
			'the kept target exists' => [[['live']], true],
			'the kept target is gone' => [[['gone']], false],
			'one of two kept targets exists' => [[['gone', 'live']], true],
			'no kept target' => [[[]], false],
			'one of its two source objects has no other target' => [[['live'], ['gone']], false],
			'the target itself is gone' => [[['live']], false, 'gone'],
		];
	}//end duplicates()

	/**
	 * A target is a duplicate only when it exists and every source object it belongs to has a kept target that exists.
	 *
	 * @param array  $keptPerOrigin The kept targets per source object.
	 * @param bool   $expected      Whether it is a duplicate.
	 * @param string $targetId      The target.
	 *
	 * @return void
	 */
	#[DataProvider('duplicates')]
	public function testIsDuplicate(array $keptPerOrigin, bool $expected, string $targetId = 'double'): void {
		$exists = static fn (string $id): bool => in_array($id, ['live', 'double'], true);

		$this->assertSame($expected, ContractDoubles::isDuplicate($targetId, $keptPerOrigin, $exists));
	}//end testIsDuplicate()

	/**
	 * A target without another kept target is not looked up, and neither is any other one.
	 *
	 * @return void
	 */
	public function testNothingIsLookedUpWithoutAKeptTarget(): void {
		$lookups = [];
		$exists = static function (string $id) use (&$lookups): bool {
			$lookups[] = $id;
			return true;
		};

		$this->assertFalse(ContractDoubles::isDuplicate('sub', [[]], $exists));
		$this->assertFalse(ContractDoubles::isDuplicate('shared', [['live'], []], $exists));
		$this->assertSame([], $lookups);

		$this->assertTrue(ContractDoubles::isDuplicate('double', [['live']], $exists));
		$this->assertSame(['double', 'live'], $lookups);
	}//end testNothingIsLookedUpWithoutAKeptTarget()
}//end class

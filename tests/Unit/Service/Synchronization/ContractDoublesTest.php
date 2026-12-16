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
			=> ['uuid' => $uuid, 'synchronizationId' => $uuid, 'targetId' => $targetId, 'targetLastAction' => $action];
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
			'another one when there is no own contract' => [[$other], null, ['engine', 'flow'], 'other'],
		];
	}//end preferredContracts()

	/**
	 * Own contracts first, then a written object, then a claimed uuid, then the reference, then the first one.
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
	 * Contracts as `[target id, origin id]`, what the run kept and saw, and the plan.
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
		$contracts = array_map(static fn (array $contract): array => ['targetId' => $contract[0], 'originId' => $contract[1]], $contracts);

		$this->assertSame($expected, ContractDoubles::deletionPlan($contracts, $kept, $seen));
	}//end testDeletionPlan()

	/**
	 * The kept targets per source object, and whether the target is a duplicate when only `live` exists.
	 *
	 * @return array<string, array{0: array, 1: bool}>
	 */
	public static function duplicates(): array {
		return [
			'the kept target exists' => [[['live']], true],
			'the kept target is gone' => [[['gone']], false],
			'one of two kept targets exists' => [[['gone', 'live']], true],
			'no kept target' => [[[]], false],
			'one of its two source objects has no other target' => [[['live'], ['gone']], false],
			'it belongs to no source object that is still there' => [[], true],
		];
	}//end duplicates()

	/**
	 * A target is a duplicate only when every source object it belongs to has a kept target that exists.
	 *
	 * @param array $keptPerOrigin The kept targets per source object.
	 * @param bool  $expected      Whether it is a duplicate.
	 *
	 * @return void
	 */
	#[DataProvider('duplicates')]
	public function testIsDuplicate(array $keptPerOrigin, bool $expected): void {
		$this->assertSame($expected, ContractDoubles::isDuplicate($keptPerOrigin, static fn (string $targetId): bool => $targetId === 'live'));
	}//end testIsDuplicate()
}//end class

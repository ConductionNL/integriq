<?php

/**
 * Rules for source objects that have more than one synchronization contract.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Synchronization
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Synchronization;

use OCA\Integriq\Service\Ownership\DisappearancePolicy;

/**
 * Decides which of several contracts for one origin id to use, and which of their targets a deletion pass may retire.
 *
 * Pure: it reads only what it is given. The choice is shared by the synchronization
 * engine and the flow contract step, and it does not depend on the order the lookup
 * returns contracts in, so both settle on the same object without a deletion pass.
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-contracts-are-found-under-every-identifier-of-their-synchronization-req-027
 */
class ContractDoubles {

	/**
	 * The `targetLastAction` values of a contract whose `targetId` names an object that is not written.
	 *
	 * `claimed` is a new contract before its first write. A deletion empties the
	 * `targetId`, so a contract that has both one and a deletion as its last action
	 * got a new uuid for an object that is still to be written.
	 *
	 * @var string[]
	 */
	private const UNWRITTEN_ACTIONS = ['claimed', DisappearancePolicy::DELETE, DisappearancePolicy::PURGE];

	/**
	 * The `targetLastAction` values of a contract whose object is kept, but marked as gone from the source.
	 *
	 * @var string[]
	 */
	private const ABSENT_ACTIONS = [DisappearancePolicy::MARK_ENDED, DisappearancePolicy::KEEP_AND_FLAG];

	/**
	 * The contract to use for one origin id.
	 *
	 * In this order: a contract of the synchronization itself, a contract that is
	 * not of a sub-object, a contract whose object is written, one whose object is
	 * marked as gone from the source, a contract that only has a target uuid; then
	 * the oldest contract, and the smallest uuid. The last two make the choice the
	 * same whatever order the contracts come in, so the engine and a flow step that
	 * see the same contracts pick the same one.
	 *
	 * @param array<int, array> $contracts      The contract payloads of one origin id.
	 * @param string[]          $ownIdentifiers Every identifier of the synchronization; only needed when $contracts can hold another one's.
	 *
	 * @return array|null The contract to use, or null when there is none.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-contracts-are-found-under-every-identifier-of-their-synchronization-req-027
	 */
	public static function preferred(array $contracts, array $ownIdentifiers = []): ?array {
		return self::highest(
			contracts: $contracts,
			score: static fn (array $contract): array => [
				(int)in_array((string)($contract['synchronizationId'] ?? ''), $ownIdentifiers, true),
				(int)(self::isSubObject(contract: $contract) === false),
				self::targetRank(contract: $contract),
			]
		);
	}//end preferred()

	/**
	 * The contract to use for a sub-object inside a source object.
	 *
	 * A sub-object can have the same origin id as a source object, so its own
	 * contract goes before that of the source object.
	 *
	 * @param array<int, array> $contracts      The contract payloads of one origin id.
	 * @param string[]          $ownIdentifiers Every identifier of the synchronization.
	 *
	 * @return array|null The contract to use, or null when there is none.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-contracts-are-found-under-every-identifier-of-their-synchronization-req-027
	 */
	public static function preferredForSubObject(array $contracts, array $ownIdentifiers): ?array {
		return self::highest(
			contracts: $contracts,
			score: static fn (array $contract): array => [
				(int)in_array((string)($contract['synchronizationId'] ?? ''), $ownIdentifiers, true),
				(int)self::isSubObject(contract: $contract),
				self::targetRank(contract: $contract),
			]
		);
	}//end preferredForSubObject()

	/**
	 * What a deletion pass does with every target that was not kept.
	 *
	 * A source object is still there when one of its contracts was kept or the run
	 * saw it. Every target of a source object that is not there any more goes. A
	 * target of one that is still there may be the only live object, so it goes only
	 * when {@see self::isDuplicate()} says so at the moment it would be retired.
	 *
	 * The numbers count source objects, so a source object with several contracts
	 * weighs the same as one with a single contract. The contract of a sub-object is
	 * no duplicate of a source object with the same origin id: it counts on its own.
	 * Only what the pass retires counts as disappeared, so a sub-object whose origin
	 * id is still there (it is spared) does not push the ratio guard over its limit.
	 *
	 * @param array<int, array> $contracts     The synchronization's contracts.
	 * @param array             $keptTargetIds The target ids the run kept.
	 * @param array             $seenOriginIds The origin ids the run saw in the source.
	 *
	 * @return array{retire: string[], doubles: array<array-key, array<int, string[]>>, candidates: int, total: int} The targets to retire, the
	 *         targets to check first with, per source object they belong to, its kept targets, and the number of source objects and
	 *         sub-objects the pass retires and of those that have a target.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-deletion-is-gated-on-fetch-completeness-and-a-configurable-deletion-ratio-guard-req-010
	 */
	public static function deletionPlan(array $contracts, array $keptTargetIds, array $seenOriginIds): array {
		$origins = self::targetsByOrigin(contracts: $contracts, keptTargetIds: $keptTargetIds);
		$keptOrigins = array_filter($origins, static fn (array $origin): bool => $origin['kept'] !== []);
		$isThere = array_fill_keys(array_map('strval', [...$seenOriginIds, ...array_column($keptOrigins, 'originId')]), true);
		// An empty id names no source object, so it says nothing about contracts without an origin id.
		unset($isThere['']);

		$retire = [];
		$doubles = [];
		$candidates = 0;
		foreach ($origins as $origin) {
			if ($origin['missing'] === []) {
				continue;
			}

			$isGone = (isset($isThere[$origin['originId']]) === false);
			$candidates += (int)$isGone;
			if ($isGone === true) {
				$retire[] = $origin['missing'];
				continue;
			}

			foreach (array_unique($origin['missing']) as $targetId) {
				$doubles[$targetId][] = $origin['kept'];
			}
		}

		return [
			// Two source objects can share a target; the one that is still there decides.
			'retire' => array_values(array_diff(array_unique(array_merge(...$retire)), array_map('strval', array_keys($doubles)))),
			'doubles' => $doubles,
			'candidates' => $candidates,
			'total' => count($origins),
		];
	}//end deletionPlan()

	/**
	 * Whether a target may go: it exists, and every source object it belongs to has another, kept target that exists.
	 *
	 * @param string                 $targetId      The target.
	 * @param array<int, string[]>   $keptPerOrigin Per source object the target belongs to, its kept target ids.
	 * @param callable(string): bool $targetExists  Whether a target really exists in the target register and schema.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-deletion-is-gated-on-fetch-completeness-and-a-configurable-deletion-ratio-guard-req-010
	 */
	public static function isDuplicate(string $targetId, array $keptPerOrigin, callable $targetExists): bool {
		// Without another kept target it can never go, so nothing needs to be looked up.
		if (in_array([], $keptPerOrigin, true) === true || $targetExists($targetId) === false) {
			return false;
		}

		foreach ($keptPerOrigin as $keptTargetIds) {
			if (self::anyExists(targetIds: $keptTargetIds, targetExists: $targetExists) === false) {
				return false;
			}
		}

		return true;
	}//end isDuplicate()

	/**
	 * Group the targets of a synchronization's contracts by source object, kept and missing apart.
	 *
	 * A contract without an origin id cannot be matched to another one and stands alone, and so does that of a sub-object.
	 *
	 * @param array<int, array> $contracts     The contract payloads.
	 * @param array             $keptTargetIds The target ids the run kept.
	 *
	 * @return array<string, array{originId: string, isSubObject: bool, kept: string[], missing: string[]}> The targets.
	 */
	private static function targetsByOrigin(array $contracts, array $keptTargetIds): array {
		$isKept = array_fill_keys(array_map('strval', $keptTargetIds), true);
		$origins = [];
		foreach ($contracts as $contract) {
			$targetId = (string)($contract['targetId'] ?? '');
			if ($targetId === '') {
				continue;
			}

			$originId = (string)($contract['originId'] ?? '');
			$isSubObject = self::isSubObject(contract: $contract);
			$key = 'origin|' . $originId;
			if ($originId === '' || $isSubObject === true) {
				$key = 'target|' . $targetId;
			}

			$origins[$key] ??= ['originId' => $originId, 'isSubObject' => $isSubObject, 'kept' => [], 'missing' => []];
			$side = match (isset($isKept[$targetId])) {
				true => 'kept',
				false => 'missing',
			};
			$origins[$key][$side][] = $targetId;
		}

		return $origins;
	}//end targetsByOrigin()

	/**
	 * Whether at least one of the targets exists.
	 *
	 * @param string[]               $targetIds    The target ids.
	 * @param callable(string): bool $targetExists Whether a target exists.
	 *
	 * @return bool
	 */
	private static function anyExists(array $targetIds, callable $targetExists): bool {
		foreach ($targetIds as $targetId) {
			if ($targetExists($targetId) === true) {
				return true;
			}
		}

		return false;
	}//end anyExists()

	/**
	 * The contract with the highest score, the first one on a tie.
	 *
	 * @param array<int, array>           $contracts The contract payloads.
	 * @param callable(array): array<int> $score     The score of a contract, a list compared from the first value to the last.
	 *
	 * @return array|null The contract, or null when there is none.
	 */
	private static function highest(array $contracts, callable $score): ?array {
		$highest = null;
		$highestScore = [];
		foreach ($contracts as $contract) {
			$contractScore = $score($contract);
			if ($highest === null || $contractScore > $highestScore
				|| ($contractScore === $highestScore && self::isOlder(contract: $contract, than: $highest) === true)
			) {
				$highest = $contract;
				$highestScore = $contractScore;
			}
		}

		return $highest;
	}//end highest()

	/**
	 * Whether a contract goes before another one with the same score: the oldest, then the smallest uuid.
	 *
	 * A contract without a creation time goes after one with it. The uuid makes the
	 * order total, so the choice never depends on the order of the lookup.
	 *
	 * @param array $contract The contract.
	 * @param array $than     The contract it is compared with.
	 *
	 * @return bool True when $contract goes first.
	 */
	private static function isOlder(array $contract, array $than): bool {
		return self::tieKey(contract: $contract) < self::tieKey(contract: $than);
	}//end isOlder()

	/**
	 * The tie-break key of a contract: whether it lacks a creation time, its creation time, its uuid.
	 *
	 * @param array $contract The contract.
	 *
	 * @return array{0: int, 1: string, 2: string} The key; the smallest goes first.
	 */
	private static function tieKey(array $contract): array {
		$created = (string)($contract['created'] ?? ($contract['@self']['created'] ?? ''));

		return [(int)($created === ''), $created, (string)($contract['uuid'] ?? ($contract['@self']['id'] ?? ''))];
	}//end tieKey()

	/**
	 * Whether a contract belongs to a sub-object (`sourceConfig.subObjects`) and not to a source object.
	 *
	 * The contract of a source object has an `originHash` from its first write on, and
	 * is `claimed` before that. That of a sub-object never gets an `originHash`.
	 *
	 * @param array $contract The contract payload.
	 *
	 * @return bool
	 */
	private static function isSubObject(array $contract): bool {
		return (string)($contract['originHash'] ?? '') === '' && ($contract['targetLastAction'] ?? null) !== 'claimed';
	}//end isSubObject()

	/**
	 * How sure a contract is of its target object: 3 written, 2 marked as gone from the source, 1 only a uuid, 0 none.
	 *
	 * @param array $contract The contract payload.
	 *
	 * @return int The rank.
	 */
	private static function targetRank(array $contract): int {
		if ((string)($contract['targetId'] ?? '') === '') {
			return 0;
		}

		if (in_array(($contract['targetLastAction'] ?? null), self::UNWRITTEN_ACTIONS, true) === true) {
			return 1;
		}

		if (in_array(($contract['targetLastAction'] ?? null), self::ABSENT_ACTIONS, true) === true || empty($contract['absentAtSource']) === false) {
			return 2;
		}

		return 3;
	}//end targetRank()
}//end class

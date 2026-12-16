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
 * engine and the flow contract step, so both settle on the same object.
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
	 * The contract to use for one origin id.
	 *
	 * In this order: a contract of the synchronization itself, a contract whose
	 * object is written, a contract that only has a target uuid, the contract under
	 * $reference, the first one.
	 *
	 * @param array<int, array> $contracts      The contract payloads of one origin id.
	 * @param string|null       $reference      The synchronization reference to prefer, if any.
	 * @param string[]          $ownIdentifiers Every identifier of the synchronization; only needed when $contracts can hold another one's.
	 *
	 * @return array|null The contract to use, or null when there is none.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-contracts-are-found-under-every-identifier-of-their-synchronization-req-027
	 */
	public static function preferred(array $contracts, ?string $reference = null, array $ownIdentifiers = []): ?array {
		$preferred = null;
		$preferredScore = [];
		foreach ($contracts as $contract) {
			$storedUnder = (string)($contract['synchronizationId'] ?? '');
			$score = [
				(int)in_array($storedUnder, $ownIdentifiers, true),
				self::targetRank(contract: $contract),
				(int)($storedUnder === $reference),
			];
			// PHP compares lists of equal length from the first value to the last.
			if ($preferred === null || $score > $preferredScore) {
				$preferred = $contract;
				$preferredScore = $score;
			}
		}

		return $preferred;
	}//end preferred()

	/**
	 * What a deletion pass does with every target that was not kept.
	 *
	 * A source object is still there when one of its contracts was kept or the run
	 * saw it. Every target of a source object that is not there any more goes. A
	 * target of one that is still there may be the only live object, so it goes only
	 * when {@see self::isDuplicate()} says so at the moment it would be retired.
	 *
	 * The numbers count source objects, so a source object with several contracts
	 * weighs the same as one with a single contract.
	 *
	 * @param array<int, array> $contracts     The synchronization's contracts; only `targetId` and `originId` are read.
	 * @param array             $keptTargetIds The target ids the run kept.
	 * @param array             $seenOriginIds The origin ids the run saw in the source.
	 *
	 * @return array{retire: string[], doubles: array<array-key, array<int, string[]>>, candidates: int, total: int} The targets to retire, the
	 *         targets to check first with, per source object they belong to, its kept targets, and the number of source objects that
	 *         disappeared and that have a target.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-deletion-is-gated-on-fetch-completeness-and-a-configurable-deletion-ratio-guard-req-010
	 */
	public static function deletionPlan(array $contracts, array $keptTargetIds, array $seenOriginIds): array {
		$origins = self::targetsByOrigin(contracts: $contracts, keptTargetIds: $keptTargetIds);
		$isSeen = array_fill_keys(array_map('strval', $seenOriginIds), true);
		// An empty id names no source object, so it says nothing about contracts without an origin id.
		unset($isSeen['']);

		$retire = [];
		$doubles = [];
		$candidates = 0;
		foreach ($origins as $origin) {
			if ($origin['missing'] === []) {
				continue;
			}

			if ($origin['kept'] === [] && isset($isSeen[$origin['originId']]) === false) {
				$candidates++;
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
	 * Whether a target may go: every source object it belongs to has another, kept target that exists.
	 *
	 * @param array<int, string[]>   $keptPerOrigin Per source object the target belongs to, its kept target ids.
	 * @param callable(string): bool $targetExists  Whether a target really exists.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-deletion-is-gated-on-fetch-completeness-and-a-configurable-deletion-ratio-guard-req-010
	 */
	public static function isDuplicate(array $keptPerOrigin, callable $targetExists): bool {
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
	 * A contract without an origin id cannot be matched to another one and stands alone.
	 *
	 * @param array<int, array> $contracts     The contract payloads.
	 * @param array             $keptTargetIds The target ids the run kept.
	 *
	 * @return array<string, array{originId: string, kept: string[], missing: string[]}> The targets.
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
			$key = match ($originId) {
				'' => 'target|' . $targetId,
				default => 'origin|' . $originId,
			};
			$origins[$key] ??= ['originId' => $originId, 'kept' => [], 'missing' => []];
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
	 * How sure a contract is of its target object: 2 written, 1 only a uuid, 0 none.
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

		return 2;
	}//end targetRank()
}//end class

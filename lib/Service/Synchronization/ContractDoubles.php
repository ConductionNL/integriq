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
 * Decides which of several contracts for one origin id to use.
 *
 * Pure: it reads only what it is given. Shared by the synchronization engine and
 * the flow contract step, so both settle on the same object.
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

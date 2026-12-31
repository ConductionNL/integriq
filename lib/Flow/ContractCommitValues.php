<?php

/**
 * Integriq ContractCommitValues.
 *
 * The values a contract-commit step reads off an item: the target id the
 * object was written under and the hash of the mapped object.
 *
 * @category Flow
 * @package  OCA\Integriq\Flow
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
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

/**
 * Reads the target id and target hash a contract records.
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
 *
 * @SuppressWarnings(PHPMD.StaticAccess) FlowTemplate::lookup() is the shared, pure item reader every node uses.
 */
final class ContractCommitValues {

	/**
	 * The target id the object was actually WRITTEN under, else the decision's planned one.
	 *
	 * The written uuid wins: on an OpenRegister that still picks a random uuid,
	 * recording the planned one would point the contract at an object that does
	 * not exist, and every next run would create one.
	 *
	 * @param array $decision The decision block.
	 * @param array $json The item's record.
	 * @param string $targetIdPosition Dot-path to the written object's uuid.
	 *
	 * @return string The target id, empty when neither source names one.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public static function writtenTargetId(array $decision, array $json, string $targetIdPosition): string {
		$raw = FlowTemplate::lookup(path: $targetIdPosition, json: $json);
		if (is_scalar($raw) === true && trim((string)$raw) !== '') {
			return trim((string)$raw);
		}

		return trim((string)($decision['targetId'] ?? ''));
	}//end writtenTargetId()

	/**
	 * Hash the mapped object the authored path names, the legacy engine's way.
	 *
	 * Returns null — leaving the key off the payload entirely rather than
	 * storing an empty one — when no path is authored, or when the path does
	 * not resolve to an array. A hash of `null` would be a constant that every
	 * item shares, which is worse than no hash at all: it would make the match
	 * step skip objects it has never seen agree.
	 *
	 * The value is hashed AS IT STANDS. `originHash` recursively key-sorts
	 * first; this deliberately does not, because
	 * `SynchronizationService::updateTarget()` does not either, and a contract
	 * must compare equal whichever engine wrote it.
	 *
	 * @param array $json The item's record.
	 * @param string $targetHashPosition Dot-path to the mapped object, or empty.
	 *
	 * @return string|null The target hash, or null when there is none to store.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public static function targetHash(array $json, string $targetHashPosition): ?string {
		if ($targetHashPosition === '') {
			return null;
		}

		$mapped = FlowTemplate::lookup(path: $targetHashPosition, json: $json);
		if (is_array($mapped) === false) {
			return null;
		}

		return md5(serialize($mapped));
	}//end targetHash()

	/**
	 * Null for an empty string, the value otherwise.
	 *
	 * @param string $value The value.
	 *
	 * @return string|null The value, or null when empty.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public static function nullIfEmpty(string $value): ?string {
		if ($value === '') {
			return null;
		}

		return $value;
	}//end nullIfEmpty()

}//end class

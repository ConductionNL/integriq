<?php

/**
 * The source's owner never travels into an OpenRegister target write.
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

/**
 * An object read from another OpenRegister carries that register's `@self`
 * block, owner included. A pass-through mapping (or none) forwards it, and
 * OpenRegister refuses every save that sets an owner ("use the ownership
 * endpoint"), so one source field made every item invalid while the run
 * said Success (#4619). Dropping it loses nothing: such a save is never
 * accepted. Ownership of a synchronised object stays OpenRegister's to set.
 */
final class TargetOwnerField {
	/**
	 * The object to write, without `@self.owner`.
	 *
	 * @param array $object The mapped object.
	 *
	 * @return array The object without an owner in its `@self` block.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md
	 */
	public static function strip(array $object): array {
		if (isset($object['@self']) === false || is_array($object['@self']) === false) {
			return $object;
		}

		unset($object['@self']['owner']);

		return $object;
	}//end strip()
}//end class

<?php

/**
 * The uuids in an OpenRegister findAll() answer.
 *
 * @category Repair
 * @package  OCA\Integriq\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Repair;

use OCA\OpenRegister\Db\ObjectEntity;

/**
 * Used by a repair step that walks every source: OpenRegister answers
 * `{results, total}` or a bare list, of arrays or entities.
 *
 * @spec openspec/specs/http-call-engine/spec.md#requirement-logins-in-deprecated-fields-are-moved-into-configuration-req-sdl-002
 */
final class FoundObjectUuids {
	/**
	 * The non-empty uuids of the objects found, in order.
	 *
	 * @param mixed $found What findAll() answered.
	 *
	 * @return string[] The uuids.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-logins-in-deprecated-fields-are-moved-into-configuration-req-sdl-002
	 */
	public function uuids(mixed $found): array {
		if (is_array($found['results'] ?? null) === true) {
			$found = $found['results'];
		}

		$uuids = [];
		foreach ((array) $found as $object) {
			$uuid = $this->uuidOf(object: $object);
			if ($uuid !== '') {
				$uuids[] = $uuid;
			}
		}

		return $uuids;
	}//end uuids()

	/**
	 * One object's uuid: `id`, else `uuid`, of an array; the entity's uuid; '' otherwise.
	 *
	 * @param mixed $object An array or an entity (an entity is not array-accessible).
	 *
	 * @return string The uuid, or ''.
	 */
	private function uuidOf(mixed $object): string {
		$uuid = null;
		if (is_array($object) === true) {
			$uuid = ($object['id'] ?? ($object['uuid'] ?? null));
		}

		if ($object instanceof ObjectEntity) {
			$uuid = $object->getUuid();
		}

		if (is_string($uuid) === false) {
			return '';
		}

		return $uuid;
	}//end uuidOf()
}//end class

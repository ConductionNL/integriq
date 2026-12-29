<?php

/**
 * The stored fields of an entity, for the configuration handlers.
 *
 * @category Service
 * @package  OCA\Integriq\Service\ConfigurationHandlers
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

namespace OCA\Integriq\Service\ConfigurationHandlers;

use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Db\Entity;

/**
 * An OpenRegister object keeps its fields in `getObject()`; any other entity
 * serialises them.
 *
 * @spec openspec/specs/configuration-export-import/spec.md
 */
trait ReadsEntityFields {

	/**
	 * The stored fields of an entity, id and uuid included.
	 *
	 * @param Entity $entity The entity to read.
	 *
	 * @return array The entity's fields.
	 */
	private function entityFields(Entity $entity): array {
		if ($entity instanceof ObjectEntity) {
			return $entity->getObject();
		}

		return $entity->jsonSerialize();
	}//end entityFields()
}//end trait

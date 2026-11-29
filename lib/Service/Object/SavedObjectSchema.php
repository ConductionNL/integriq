<?php

/**
 * Integriq SavedObjectSchema.
 *
 * The object an OpenRegister creating or updating event saves, and whether it
 * belongs to a given register and schema. The two questions every save guard
 * asks before it judges a row.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Object
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Object;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\EventDispatcher\Event;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reads the saved object off a save event and resolves its slugs.
 *
 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-a-governance-body-is-bound-to-its-national-organisation-identifier-req-woom-005
 */
class SavedObjectSchema {

	/**
	 * Constructor.
	 *
	 * @param RegisterMapper  $registerMapper Resolves a register id to its slug.
	 * @param SchemaMapper    $schemaMapper   Resolves a schema id to its slug.
	 * @param LoggerInterface $logger         Logger.
	 */
	public function __construct(
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * The object a creating or updating event saves; null for any other event.
	 *
	 * @param Event $event The event.
	 *
	 * @return ObjectEntity|null
	 *
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-a-governance-body-is-bound-to-its-national-organisation-identifier-req-woom-005
	 */
	public function savedBy(Event $event): ?ObjectEntity {
		if ($event instanceof ObjectCreatingEvent) {
			return $event->getObject();
		}

		if ($event instanceof ObjectUpdatingEvent) {
			return $event->getNewObject();
		}

		return null;

	}//end savedBy()

	/**
	 * Whether the object lives in the register and schema with these slugs.
	 *
	 * An object whose register or schema cannot be resolved is not in it, so
	 * a guard never refuses a save it cannot place.
	 *
	 * @param ObjectEntity $object   The object.
	 * @param string       $register The register slug.
	 * @param string       $schema   The schema slug.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-a-governance-body-is-bound-to-its-national-organisation-identifier-req-woom-005
	 */
	public function isIn(ObjectEntity $object, string $register, string $schema): bool {
		try {
			return $this->registerMapper->find($object->getRegister())->getSlug() === $register
				&& $this->schemaMapper->find($object->getSchema())->getSlug() === $schema;
		} catch (Throwable $failure) {
			$this->logger->debug('[integriq] could not resolve the saved object\'s register or schema: ' . $failure->getMessage());
			return false;
		}

	}//end isIn()
}//end class

<?php

/**
 * Integriq SavedObjectSchema.
 *
 * The object an OpenRegister creating or updating event saves, and whether it
 * belongs to a given register and schema. The two questions every save guard
 * asks before it judges a row.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Publication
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

namespace OCA\Integriq\Service\Publication;

use OCA\OpenRegister\Db\ObjectEntity;
use OCP\EventDispatcher\Event;

/**
 * Reads the saved object off a save event and resolves its slugs.
 *
 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-a-governance-body-is-bound-to-its-national-organisation-identifier-req-woom-005
 */
class SavedObjectSchema {

	/**
	 * Constructor.
	 *
	 * @param \OCA\OpenRegister\Db\RegisterMapper $registerMapper Resolves a register id to its slug.
	 * @param \OCA\OpenRegister\Db\SchemaMapper   $schemaMapper   Resolves a schema id to its slug.
	 * @param \Psr\Log\LoggerInterface             $logger         Logger.
	 */
	public function __construct(
		private readonly \OCA\OpenRegister\Db\RegisterMapper $registerMapper,
		private readonly \OCA\OpenRegister\Db\SchemaMapper $schemaMapper,
		private readonly \Psr\Log\LoggerInterface $logger,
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
		if ($event instanceof \OCA\OpenRegister\Event\ObjectCreatingEvent) {
			return $event->getObject();
		}

		if ($event instanceof \OCA\OpenRegister\Event\ObjectUpdatingEvent) {
			return $event->getNewObject();
		}

		return null;

	}//end savedBy()

	/**
	 * Refuse the save the event carries, with the given errors.
	 *
	 * Does nothing for an event that is not a creating or updating event.
	 *
	 * @param Event               $event  The save event.
	 * @param array<string,mixed> $errors The errors: code, message, status and any detail.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-a-governance-body-is-bound-to-its-national-organisation-identifier-req-woom-005
	 */
	public function refuse(Event $event, array $errors): void {
		if ($event instanceof \OCA\OpenRegister\Event\ObjectCreatingEvent || $event instanceof \OCA\OpenRegister\Event\ObjectUpdatingEvent) {
			$event->setErrors($errors);
			$event->stopPropagation();
		}

	}//end refuse()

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
		} catch (\Throwable $failure) {
			$this->logger->debug('[integriq] could not resolve the saved object\'s register or schema: ' . $failure->getMessage());
			return false;
		}

	}//end isIn()
}//end class

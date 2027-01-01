<?php

/**
 * Synchronization configuration handler.
 *
 * Handler for exporting and importing synchronization configurations,
 * translating source/target ids, mappings, actions, followUps and conditions
 * between numeric ids and stable slugs for portability.
 *
 * @category Service
 * @package  OCA\Integriq\Service\ConfigurationHandlers
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Service\ConfigurationHandlers;

use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Db\Entity;
use Symfony\Component\Uid\Uuid;

/**
 * Handler for exporting and importing synchronization configurations.
 *
 * @spec openspec/specs/configuration-export-import/spec.md#requirement-req-005--redact-source-credentials-from-exported-configurations
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.CyclomaticComplexity)
 * @SuppressWarnings(PHPMD.NPathComplexity)
 * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
 * @SuppressWarnings(PHPMD.ShortVariable)
 * @SuppressWarnings(PHPMD.LongVariable)
 * @SuppressWarnings(PHPMD.MissingImport)
 * @SuppressWarnings(PHPMD.StaticAccess)
 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
 */
class SynchronizationHandler implements ConfigurationHandlerInterface {
	use ReadsEntityFields;


	/**
	 * The id lists of a synchronization and the mapping type their ids translate by.
	 *
	 * @var array<string, string>
	 */
	private const ID_LIST_TYPES = ['actions' => 'rule', 'followUps' => 'synchronization', 'conditions' => 'rule'];

	/**
	 * Constructor.
	 *
	 * @param OrObjectService $orObjectService The OR object service.
	 * @param SensitiveFieldRegistry $sensitiveFieldRegistry Shared secret-name detection/redaction registry (secret-hygiene).
	 */
	public function __construct(
		private readonly OrObjectService $orObjectService,
		private readonly SensitiveFieldRegistry $sensitiveFieldRegistry,
	) {

	}//end __construct()

	/**
	 * Export a synchronization entity to its serialised configuration form.
	 *
	 * @param Entity|ObjectEntity $entity The synchronization entity to export.
	 * @param array<string,mixed> $mappings The global mappings for ID/slug conversion.
	 *                                      Shape: `[$type => ['idToSlug' => array, 'slugToId' => array]]` where `$type`
	 *                                      is one of `register|schema|source|mapping|action|followUp|condition`. The
	 *                                      inner idToSlug/slugToId arrays are looked up by both int and string keys
	 *                                      at runtime, so the value type is intentionally relaxed to `mixed` for
	 *                                      static-analysis purposes.
	 * @param array<int, int|string> $mappingIds Collected mapping ids (out param).
	 *
	 * @return array The serialised synchronization configuration.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md#requirement-req-005--redact-source-credentials-from-exported-configurations
	 */
	public function export(Entity|ObjectEntity $entity, array $mappings, array &$mappingIds = []): array {
		$syncArray = $this->entityFields(entity: $entity);

		unset($syncArray['id'], $syncArray['uuid']);

		$syncArray = $this->withSlug(syncArray: $syncArray, entity: $entity);

		// Redact secret-shaped values from the nested configuration array (secret-hygiene).
		// Redact every field, not one block: the schema may hold secrets outside `configuration`.
		$syncArray = $this->sensitiveFieldRegistry->redactConfiguration(data: $syncArray);

		$lookup    = $this->directionOf(mappings: $mappings, direction: 'idToSlug');
		$syncArray = $this->translateEndpoints(data: $syncArray, lookup: $lookup);

		$syncArray = $this->exportMappingIds(syncArray: $syncArray, idToSlug: $lookup['mapping']);

		return $this->exportIdLists(syncArray: $syncArray, lookup: $lookup);
	}//end export()

	/**
	 * Ensure the slug is set: an object entity without one takes its uuid.
	 *
	 * @param array  $syncArray The serialised synchronization.
	 * @param Entity $entity    The synchronization entity.
	 *
	 * @return array
	 */
	private function withSlug(array $syncArray, Entity $entity): array {
		if (empty($syncArray['slug']) === true && $entity instanceof ObjectEntity) {
			$syncArray['slug'] = $entity->getUuid();
		}

		return $syncArray;
	}//end withSlug()

	/**
	 * The rule and synchronization id lists exported as their slugs.
	 *
	 * @param array               $syncArray The synchronization configuration.
	 * @param array<string,mixed> $lookup    The id-to-slug lookup, per type.
	 *
	 * @return array
	 */
	private function exportIdLists(array $syncArray, array $lookup): array {
		foreach (self::ID_LIST_TYPES as $arrayKey => $type) {
			if (isset($syncArray[$arrayKey]) === true && is_array($syncArray[$arrayKey]) === true) {
				$syncArray[$arrayKey] = $this->exportIdList(ids: $syncArray[$arrayKey], idToSlug: $lookup[$type]);
			}
		}

		return $syncArray;
	}//end exportIdLists()

	/**
	 * Import a synchronization configuration into a synchronization entity.
	 *
	 * @param array $data The serialised synchronization configuration.
	 * @param array<string,mixed> $mappings The global mappings for ID/slug conversion.
	 *                                      See {@see self::export()} for the runtime shape.
	 *
	 * @return Entity The imported synchronization entity.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	public function import(array $data, array $mappings): Entity {
		$data = $this->sensitiveFieldRegistry->withoutRedactedValues(data: $data);

		$lookup = $this->directionOf(mappings: $mappings, direction: 'slugToId');
		$data   = $this->translateEndpoints(data: $data, lookup: $lookup);

		$data = $this->importMappingSlugs(data: $data, slugToId: $lookup['mapping']);

		foreach (self::ID_LIST_TYPES as $arrayKey => $type) {
			if (isset($data[$arrayKey]) === true && is_array($data[$arrayKey]) === true) {
				$data[$arrayKey] = $this->importSlugList(slugs: $data[$arrayKey], slugToId: $lookup[$type]);
			}
		}

		// Check if synchronization with this slug already exists.
		$slug = $data['slug'] ?? null;
		if ($slug !== null && isset($lookup['synchronization'][$slug]) === true) {
			// Update existing synchronization.
			return $this->orObjectService->saveObject(
				object: $data,
				options: RegisterSave::options(register: 'integriq', schema: 'synchronization', uuid: $lookup['synchronization'][$slug])
			);
		}

		// Create new synchronization.
		return $this->orObjectService->saveObject(
			object: $data,
			options: RegisterSave::options(register: 'integriq', schema: 'synchronization')
		);
	}//end import()

	/**
	 * One direction of the global mappings, per type: `idToSlug` for export, `slugToId` for import.
	 *
	 * @param array<string,mixed> $mappings  The global mappings for ID/slug conversion.
	 * @param string              $direction 'idToSlug' or 'slugToId'.
	 *
	 * @return array<string,mixed> The lookup per type; a type without mappings looks up nothing.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function directionOf(array $mappings, string $direction): array {
		$lookup = [];
		foreach (['source', 'register', 'schema', 'mapping', 'rule', 'synchronization'] as $type) {
			$lookup[$type] = ($mappings[$type][$direction] ?? []);
		}

		return $lookup;
	}//end directionOf()

	/**
	 * Translate the source and target references by their type.
	 *
	 * An api or database endpoint is a source; a register/schema endpoint is a
	 * `register/schema` pair whose parts translate on their own, each falling
	 * back to itself.
	 *
	 * @param array               $data   The synchronization configuration.
	 * @param array<string,mixed> $lookup One direction of the mappings, per type.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function translateEndpoints(array $data, array $lookup): array {
		$translator = EndpointReferenceTranslator::withLookup(lookup: $lookup);
		foreach (['sourceId' => 'sourceType', 'targetId' => 'targetType'] as $idField => $typeField) {
			if (isset($data[$idField]) === true && isset($data[$typeField]) === true) {
				$data[$idField] = $translator->translate(type: $data[$typeField], reference: $data[$idField]);
			}
		}

		return $data;
	}//end translateEndpoints()

	/**
	 * The source-target mapping id exported as its slug, read as an integer.
	 *
	 * A stored `targetSourceMapping` is left out: the field is retired (#2172),
	 * a synchronization runs one way and sending changes back is a flow.
	 *
	 * @param array $syncArray The synchronization configuration.
	 * @param mixed $idToSlug  The mapping id-to-slug lookup.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function exportMappingIds(array $syncArray, mixed $idToSlug): array {
		unset($syncArray['targetSourceMapping']);
		// The mapping map is keyed by uuid; an (int) cast turned every uuid into a wrong or missing key.
		$mapping = ($syncArray['sourceTargetMapping'] ?? null);
		if (self::isLookupKey(value: $mapping) === true && isset($idToSlug[$mapping]) === true) {
			$syncArray['sourceTargetMapping'] = $idToSlug[$mapping];
		}

		return $syncArray;
	}//end exportMappingIds()

	/**
	 * The source-target mapping slug imported as its id.
	 *
	 * An older export's `targetSourceMapping` is dropped: the field is retired (#2172).
	 *
	 * @param array $data     The synchronization configuration.
	 * @param mixed $slugToId The mapping slug-to-id lookup.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function importMappingSlugs(array $data, mixed $slugToId): array {
		unset($data['targetSourceMapping']);
		$slug = ($data['sourceTargetMapping'] ?? null);
		if ($slug !== null && self::isLookupKey(value: $slug) === true && isset($slugToId[$slug]) === true) {
			$data['sourceTargetMapping'] = $slugToId[$slug];
		}

		return $data;
	}//end importMappingSlugs()

	/**
	 * Exported ids of a list: a numeric or UUID id becomes its slug when it has one.
	 *
	 * @param array $ids      The ids.
	 * @param mixed $idToSlug The id-to-slug lookup of the list's type.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function exportIdList(array $ids, mixed $idToSlug): array {
		return array_map(
			function ($id) use ($idToSlug) {
				// Check for valid id, must be numeric or uuid.
				if (is_scalar($id) === false
					|| (is_numeric($id) === false && Uuid::isValid($id) === false)
				) {
					return $id;
				}

				if (self::isLookupKey(value: $id) === true && isset($idToSlug[$id]) === true) {
					return $idToSlug[$id];
				}

				return $id;
			},
			$ids
		);
	}//end exportIdList()

	/**
	 * Imported ids of a list: a scalar slug becomes its id when it has one.
	 *
	 * @param array $slugs    The slugs.
	 * @param mixed $slugToId The slug-to-id lookup of the list's type.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private function importSlugList(array $slugs, mixed $slugToId): array {
		return array_map(
			function ($slug) use ($slugToId) {
				// Skip non-scalar entries (nested arrays, objects) — can't be slugs.
				if (self::isLookupKey(value: $slug) === true && isset($slugToId[$slug]) === true) {
					return $slugToId[$slug];
				}

				return $slug;
			},
			$slugs
		);
	}//end importSlugList()

	/**
	 * Whether a value can be looked up as a key as it is. PHP turns a float
	 * or bool array key into an int (2.5 and true become 2 and 1), so such a
	 * value would be answered with the slug or id of a different entry.
	 * Only an int or a string is looked up; anything else passes through.
	 *
	 * @param mixed $value The id or slug.
	 *
	 * @return bool True for an int or a string.
	 *
	 * @spec openspec/changes/archive/2026-11-29-stop-cloudevent-recursion/tasks.md
	 * @spec openspec/specs/configuration-export-import/spec.md
	 */
	private static function isLookupKey(mixed $value): bool {
		return is_int($value) === true || is_string($value) === true;
	}//end isLookupKey()

	/**
	 * Get the entity type this handler is responsible for.
	 *
	 * @return string The entity type identifier.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md#requirement-req-003--import-an-oas-document-in-dependency-order
	 */
	public function getEntityType(): string {
		return 'synchronization';
	}//end getEntityType()
}//end class

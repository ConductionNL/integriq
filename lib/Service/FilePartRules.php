<?php

/**
 * Integriq FilePartRules.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The work of the `fileparts_create` and `filepart_upload` rules: split an
 * object's upload into parts (one stored part object each), and write one part.
 * Shared by the endpoint rule pipeline and the `openconnector.fileparts-create`
 * / `openconnector.filepart-upload` flow nodes, so the two cannot drift. Moved
 * out of EndpointService unchanged; the endpoint passes its URL rewriting of the
 * stored parts as `$present`.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://Integriq.app
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use Adbar\Dot;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\OpenRegister\Exception\ValidationException;
use OCP\AppFramework\Http\JSONResponse;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;

/**
 * Creates and writes file parts.
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 */
class FilePartRules {

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService Reaches OpenRegister's object store.
	 * @param MappingService $mappingService Maps parts in and out.
	 * @param StorageService $storageService Creates the upload and writes parts.
	 * @param ContainerInterface $containerInterface Resolves OpenRegister's FileService.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly MappingService $mappingService,
		private readonly StorageService $storageService,
		private readonly ContainerInterface $containerInterface,
	) {

	}//end __construct()

	/**
	 * Split an object's upload into parts and store one part object per part.
	 *
	 * @param array $config The rule's `fileparts_create` configuration.
	 * @param array $data The record carrying the size and file name.
	 * @param string $objectId The object the file belongs to.
	 * @param string $registerId The object's register.
	 * @param string $superSchemaId The object's schema.
	 * @param callable $present How a stored part is returned: (mapper, ObjectEntity) => array.
	 *
	 * @return array|JSONResponse The record with its parts, or the validation answer of the first part refused.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) RegisterSave::options() is the shared, pure save-options builder every write uses.
	 */
	public function createParts(
		array $config,
		array $data,
		string $objectId,
		string $registerId,
		string $superSchemaId,
		callable $present
	): array|JSONResponse {
		$mapping      = $this->partMapping(config: $config);
		$openRegister = $this->scopedOpenRegister(register: $registerId, schema: $superSchemaId);
		$location     = $this->objectFolder(object: $openRegister->find(id: $objectId));
		if ($location === null) {
			return new JSONResponse(['message' => 'OpenRegister is not available.'], 503);
		}

		$dataDot   = new Dot($data);
		$fileParts = $this->saveFileParts(
			fileParts: $this->startUpload(config: $config, record: $dataDot, target: [$location, $objectId]),
			context: $this->partContext(config: $config, mapping: $mapping, register: $registerId, present: fn ($saved) => $present($openRegister, $saved))
		);

		$error = $this->firstErrorResponse(parts: $fileParts);
		if ($error !== null) {
			return $error;
		}

		$this->saveSuperRecord(openRegister: $openRegister, config: $config, record: $dataDot, saved: [$registerId, $superSchemaId, $objectId, $fileParts]);

		return $dataDot->jsonSerialize();
	}//end createParts()

	/**
	 * Create the upload for the file the record describes.
	 *
	 * @param array $config The rule's `fileparts_create` configuration.
	 * @param Dot   $record The record carrying the size and file name.
	 * @param array $target The folder path and the object id the upload belongs to.
	 *
	 * @return array The created upload parts.
	 */
	private function startUpload(array $config, Dot $record, array $target): array {
		[$location, $objectId] = $target;

		return $this->storageService->createUpload(
			$location,
			$record[$config['filenameLocation'] ?? 'filename'],
			$record[$config['sizeLocation']],
			$objectId
		);

	}//end startUpload()

	/**
	 * The OpenRegister object service scoped to one register and schema.
	 *
	 * @param string $register The register id.
	 * @param string $schema   The schema id.
	 *
	 * @return object
	 */
	private function scopedOpenRegister(string $register, string $schema): object {
		$openRegister = $this->objectService->getOpenRegisters();
		$openRegister->setRegister($register);
		$openRegister->setSchema($schema);

		return $openRegister;

	}//end scopedOpenRegister()

	/**
	 * The mapping the rule names for its parts, or null.
	 *
	 * @param array $config The rule's `fileparts_create` configuration.
	 *
	 * @return mixed The mapping, or null.
	 */
	private function partMapping(array $config): mixed {
		if (isset($config['mappingId']) === true) {
			return $this->mappingService->getMapping($config['mappingId']);
		}

		return null;

	}//end partMapping()

	/**
	 * The save context of the parts: the mapping, the register and the part schema.
	 *
	 * @param array    $config   The rule's `fileparts_create` configuration.
	 * @param mixed    $mapping  The mapping the rule names, or null.
	 * @param string   $register The register the parts are saved in.
	 * @param callable $present  How a stored part is returned.
	 *
	 * @return array
	 */
	private function partContext(array $config, mixed $mapping, string $register, callable $present): array {
		return [
			'mapping'  => $mapping,
			'register' => $register,
			'schema'   => $config['schemaId'],
			'present'  => $present,
		];

	}//end partContext()

	/**
	 * Update the record in place with the ids of its parts instead of the parts themselves.
	 *
	 * @param object $openRegister The OpenRegister object service.
	 * @param array  $config       The rule's `fileparts_create` configuration.
	 * @param Dot    $record       The record; the parts are set on it, so the caller returns them too.
	 * @param array  $saved        The register, schema and uuid the record is saved under, then its parts.
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) RegisterSave::options() is the shared, pure save-options builder every write uses.
	 */
	private function saveSuperRecord(object $openRegister, array $config, Dot $record, array $saved): void {
		[$register, $schema, $uuid, $fileParts] = $saved;
		$partsLocation = $config['filePartLocation'] ?? 'fileParts';
		$record[$partsLocation] = $fileParts;

		$saveObject = clone $record;
		$saveObject[$partsLocation] = array_map(static fn ($filePart) => $filePart['id'], $record[$partsLocation]);

		// The record itself lives in the super schema: update it in place
		// (its own schema and uuid), not as a new object of the part schema.
		$openRegister->saveObject(
			object: $saveObject->jsonSerialize(),
			options: RegisterSave::options(register: $register, schema: $schema, uuid: $uuid)
		);

	}//end saveSuperRecord()

	/**
	 * The folder path of an object's files, or null when OpenRegister's file service is not available.
	 *
	 * @param mixed $object The object entity.
	 *
	 * @return string|null
	 */
	private function objectFolder(mixed $object): ?string {
		try {
			$fileService = $this->containerInterface->get('OCA\OpenRegister\Service\FileService');
		} catch (ContainerExceptionInterface) {
			return null;
		}

		return $fileService->getObjectFolder($object)->getPath();

	}//end objectFolder()

	/**
	 * Save every upload part, mapped when a mapping is given.
	 *
	 * @param array $fileParts The created upload parts.
	 * @param array $context   The mapping (or null) under `mapping`, the register and part schema ids under
	 *                         `register` and `schema`, and the callable that presents a saved object under `present`.
	 *
	 * @return array The presented parts, or JSONResponse entries for failed ones.
	 */
	private function saveFileParts(array $fileParts, array $context): array {
		return array_map(
			fn ($filePart) => $this->saveFilePart(filePart: $filePart, context: $context),
			$fileParts
		);
	}//end saveFileParts()

	/**
	 * Save one upload part, mapped when a mapping is given.
	 *
	 * @param array $filePart The created upload part.
	 * @param array $context  See saveFileParts().
	 *
	 * @return mixed The presented part, or the JSONResponse of a refused one.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) RegisterSave::options() is the shared, pure save-options builder every write uses.
	 */
	private function saveFilePart(array $filePart, array $context): mixed {
		$formatted = $filePart;
		if ($context['mapping'] !== null) {
			$formatted = $this->mappingService->executeMapping(mapping: $context['mapping'], input: $filePart);
		}

		try {
			$options = RegisterSave::options(register: $context['register'], schema: $context['schema'], uuid: $formatted['id']);
			$object  = $this->objectService->getOpenRegisters()->saveObject(object: $formatted, options: $options);
			return ($context['present'])($object);
		} catch (ValidationException $exception) {
			return $this->objectService->getOpenRegisters()->handleValidationException($exception);
		}
	}//end saveFilePart()

	/**
	 * The first error response among the saved parts, if any.
	 *
	 * @param array $parts The saved parts.
	 *
	 * @return JSONResponse|null The first error response, or null.
	 */
	private function firstErrorResponse(array $parts): ?JSONResponse {
		foreach ($parts as $part) {
			if ($part instanceof JSONResponse) {
				return $part;
			}
		}

		return null;
	}//end firstErrorResponse()

	/**
	 * Write one part and store its outcome on the part object.
	 *
	 * @param array $config The rule's `filepart_upload` configuration.
	 * @param array $data The record carrying `order`, `id` and `data`.
	 * @param string|null $objectId The part object.
	 *
	 * @return array The record without its data, the part outcome under `body`.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function uploadPart(array $config, array $data, ?string $objectId): array {
		$mappedData = $this->mapPart(mappingId: $config['mappingId'] ?? null, part: $data);

		$mappedData['successful'] = $this->storageService->writePart(
			partId: $mappedData['order'],
			partUuid: $mappedData['id'],
			data: $mappedData['data']
		);

		unset($data['data']);

		$mappedData = $this->mapPartWithoutData(mappingId: $config['mappingOutId'] ?? null, part: $mappedData);

		$object = $this->objectService->getOpenRegisters()->getMapper('objectEntity')->find($objectId);
		$object->setObject($mappedData);
		$this->objectService->getOpenRegisters()->getMapper('objectEntity')->update($object);

		$data['body'] = $mappedData;

		return $data;
	}//end uploadPart()

	/**
	 * Run a part through a mapping, or return it unchanged without one.
	 *
	 * @param mixed $mappingId The mapping to run, or null.
	 * @param array $part      The part record.
	 *
	 * @return array The mapped part, or the part as it was.
	 */
	private function mapPart(mixed $mappingId, array $part): array {
		if (isset($mappingId) === true) {
			return $this->mappingService->executeMapping(mapping: $this->mappingService->getMapping(mappingId: $mappingId), input: $part);
		}

		return $part;

	}//end mapPart()

	/**
	 * Run a part through a mapping; without one, drop its raw bytes.
	 *
	 * The chunk is written to storage; the part object and the answer carry
	 * its outcome, not the raw (base64) bytes.
	 *
	 * @param mixed $mappingId The mapping to run, or null.
	 * @param array $part      The part record.
	 *
	 * @return array The mapped part, or the part without `data`.
	 */
	private function mapPartWithoutData(mixed $mappingId, array $part): array {
		if (isset($mappingId) === true) {
			return $this->mapPart(mappingId: $mappingId, part: $part);
		}

		unset($part['data']);

		return $part;

	}//end mapPartWithoutData()
}//end class

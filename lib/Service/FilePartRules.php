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
		$sizeLocation = $config['sizeLocation'];
		$schemaId = $config['schemaId'];
		$filenameLocation = $config['filenameLocation'] ?? 'filename';
		$filePartLocation = $config['filePartLocation'] ?? 'fileParts';

		$mapping = null;
		if (isset($config['mappingId']) === true) {
			$mapping = $this->mappingService->getMapping($config['mappingId']);
		}

		$openRegister = $this->objectService->getOpenRegisters();
		$openRegister->setRegister($registerId);
		$openRegister->setSchema($superSchemaId);

		$object = $openRegister->find(id: $objectId);
		// $location = $object->getFolder();
		$location = $this->objectFolder(object: $object);
		if ($location === null) {
			return new JSONResponse(['message' => 'OpenRegister is not available.'], 503);
		}

		$dataDot = new Dot($data);
		$size = $dataDot[$sizeLocation];
		$filename = $dataDot[$filenameLocation];

		$fileParts = $this->storageService->createUpload($location, $filename, $size, $objectId);

		$fileParts = $this->saveFileParts(
			fileParts: $fileParts,
			context: [
				'mapping'  => $mapping,
				'register' => $registerId,
				'schema'   => $schemaId,
				'present'  => fn ($saved) => $present($openRegister, $saved),
			]
		);

		$error = $this->firstErrorResponse(parts: $fileParts);
		if ($error !== null) {
			return $error;
		}

		$dataDot[$filePartLocation] = $fileParts;

		$filepartIds = array_map(
			function ($filePart) {
				return $filePart['id'];
			},
			$fileParts
		);

		$saveObject = clone $dataDot;
		$saveObject[$filePartLocation] = $filepartIds;

		// The record itself lives in the super schema: update it in place
		// (its own schema and uuid), not as a new object of the part schema.
		$openRegister->saveObject(
			object: $saveObject->jsonSerialize(),
			options: RegisterSave::options(register: $registerId, schema: $superSchemaId, uuid: $objectId)
		);

		return $dataDot->jsonSerialize();
	}//end createParts()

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
		$mappedData = $data;

		if (isset($config['mappingId']) === true) {
			$mapping = $this->mappingService->getMapping($config['mappingId']);
			$mappedData = $this->mappingService->executeMapping(mapping: $mapping, input: $mappedData);
		}

		$mappedData['successful'] = $this->storageService->writePart(
			partId: $mappedData['order'],
			partUuid: $mappedData['id'],
			data: $mappedData['data']
		);

		unset($data['data']);

		if (isset($config['mappingOutId']) === false) {
			// The chunk is written to storage; the part object and the answer
			// carry its outcome, not the raw (base64) bytes.
			unset($mappedData['data']);
		}

		if (isset($config['mappingOutId']) === true) {
			$mappedData = $this->mappingService->executeMapping(
				mapping: $this->mappingService->getMapping(mappingId: $config['mappingOutId']),
				input: $mappedData
			);
		}

		$object = $this->objectService->getOpenRegisters()->getMapper('objectEntity')->find($objectId);
		$object->setObject($mappedData);
		$this->objectService->getOpenRegisters()->getMapper('objectEntity')->update($object);

		$data['body'] = $mappedData;

		return $data;
	}//end uploadPart()
}//end class

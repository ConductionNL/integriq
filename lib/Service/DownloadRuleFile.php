<?php

/**
 * Integriq DownloadRuleFile.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Which file of an object a `download` rule serves. Shared by the endpoint rule
 * pipeline (which answers it as a download response) and the
 * `openconnector.download` flow node (which attaches it to the item), so the
 * two cannot drift on how the file is chosen.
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
use Exception;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\FileService as ORFileService;
use OCP\Files\File;

/**
 * Picks the file a download rule serves.
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 */
class DownloadRuleFile {

	/**
	 * Constructor.
	 *
	 * @param ORFileService $files OpenRegister's file service.
	 */
	public function __construct(
		private readonly ORFileService $files,
	) {

	}//end __construct()

	/**
	 * The file to serve.
	 *
	 * The name comes from, in order: the rule's `filenamePosition` on the
	 * object, the request's `filename` parameter, the object's only file. With
	 * none of those it fails rather than guessing between several files.
	 *
	 * @param ObjectEntity $object The object holding the file.
	 * @param array $config The rule's configuration.
	 * @param array $parameters The request parameters (`filename`).
	 *
	 * @return File The file.
	 *
	 * @throws Exception When the file cannot be determined or is not there.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function find(ObjectEntity $object, array $config, array $parameters): File {
		$filename = null;
		if (isset($parameters['filename']) === true) {
			$filename = $parameters['filename'];
		}

		if (isset($config['filenamePosition']) === true) {
			$filename = (new Dot($object->jsonSerialize()))->get($config['filenamePosition']);
		}

		// Listed up front, as the endpoint always did (the rule-processor golden records the call order).
		$found = $this->files->getFiles(object: $object, sharedFilesOnly: false);

		$objectFiles = (array)($object->getFiles() ?? []);
		if ($filename === null && count($objectFiles) === 1) {
			$filename = $objectFiles[0]['title'] ?? null;
		}

		if ($filename === null && count($found) === 1) {
			$filename = $found[0]->getName();
		}

		if (is_string($filename) === false || $filename === '') {
			throw new Exception('File could not be determined');
		}

		// OpenRegister's FileService::getFile() takes no version, so a requested
		// `version` / `versie` serves the current file, as it always did.
		$file = $this->files->getFile(object: $object, file: $filename);
		if ($file instanceof File === false) {
			throw new Exception('File "' . $filename . '" was not found on the object');
		}

		return $file;

	}//end find()
}//end class

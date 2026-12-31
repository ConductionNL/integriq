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
	 * The file-name picker.
	 *
	 * @var DownloadRuleFileName
	 */
	private readonly DownloadRuleFileName $names;

	/**
	 * Constructor.
	 *
	 * @param ORFileService            $files OpenRegister's file service.
	 * @param DownloadRuleFileName|null $names Picks the file name (defaults to a new picker).
	 */
	public function __construct(
		private readonly ORFileService $files,
		?DownloadRuleFileName $names = null,
	) {
		$this->names = ($names ?? new DownloadRuleFileName());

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
		$filename = $this->names->requested(object: $object, lookup: $this->names->lookupFor(config: $config, parameters: $parameters));

		// Listed up front, as the endpoint always did (the rule-processor golden records the call order).
		$found = $this->files->getFiles(object: $object, sharedFilesOnly: false);

		$filename ??= $this->names->onlyFileName(object: $object, found: $found);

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

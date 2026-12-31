<?php

/**
 * Integriq DownloadRuleFileName.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Which file name a `download` rule asks for. Split from DownloadRuleFile so
 * that class keeps to choosing the file and this one to reading the name.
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
use OCA\OpenRegister\Db\ObjectEntity;

/**
 * Reads the file name a download rule or request names.
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 */
class DownloadRuleFileName {

	/**
	 * The file name the rule or the request asks for: the configured object path wins over `filename`.
	 *
	 * @param ObjectEntity                            $object The object holding the file.
	 * @param array{position: mixed, filename: mixed} $lookup As lookupFor() returns it.
	 *
	 * @return mixed The requested name, or null when neither names one.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function requested(ObjectEntity $object, array $lookup): mixed {
		if ($lookup['position'] !== null) {
			return (new Dot($object->jsonSerialize()))->get($lookup['position']);
		}

		return $lookup['filename'];

	}//end requestedName()

	/**
	 * Where the rule or the request says the file name comes from.
	 *
	 * @param array $config     The rule's configuration.
	 * @param array $parameters The request parameters (`filename`).
	 *
	 * @return array{position: mixed, filename: mixed} The configured object path (null when unset) and the `filename` parameter.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function lookupFor(array $config, array $parameters): array {
		return [
			'position' => $config['filenamePosition'] ?? null,
			'filename' => $parameters['filename'] ?? null,
		];

	}//end lookupFor()

	/**
	 * The name of the object's only file, from its file list first and the stored files second.
	 *
	 * @param ObjectEntity $object The object holding the file.
	 * @param array        $found  The files stored for the object.
	 *
	 * @return mixed The name, or null when the object has no single file.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function onlyFileName(ObjectEntity $object, array $found): mixed {
		$objectFiles = (array)($object->getFiles() ?? []);
		$filename    = null;
		if (count($objectFiles) === 1) {
			$filename = $objectFiles[0]['title'] ?? null;
		}

		if ($filename === null && count($found) === 1) {
			$filename = $found[0]->getName();
		}

		return $filename;

	}//end onlyFileName()
}//end class

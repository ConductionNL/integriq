<?php

/**
 * Where one submission's attachments are written: the created object,
 * through OpenRegister's FileService, behind its upload malware check.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @category Service
 * @package  OCA\Integriq\Service\OpenFormulieren
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#scenario-an-attachment-is-scanned-before-it-is-stored
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\OpenFormulieren;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\UploadMalwareCheckInterface;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\File\FileTarget;
use OCA\OpenRegister\Service\File\FileUpload;
use RuntimeException;

/**
 * Scans an attachment's bytes, writes them onto the created object and keeps the verdict.
 *
 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#scenario-an-attachment-is-scanned-before-it-is-stored
 */
final class AttachmentDestination {
	/**
	 * Constructor.
	 *
	 * @param FileService                      $files   OpenRegister's FileService.
	 * @param UploadMalwareCheckInterface|null $scanner OpenRegister's upload malware check; null when unavailable.
	 * @param ObjectEntity                     $object  The object the submission created.
	 */
	public function __construct(
		public readonly FileService $files,
		public readonly ?UploadMalwareCheckInterface $scanner,
		public readonly ObjectEntity $object,
	) {
	}//end __construct()

	/**
	 * Whether a malware scan can be made, so anything may be written at all.
	 *
	 * @return bool True when the upload malware check is available.
	 *
	 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#scenario-an-attachment-is-scanned-before-it-is-stored
	 */
	public function canScan(): bool {
		return $this->scanner !== null;
	}//end canScan()

	/**
	 * Scan the bytes, write them only when the scan passed, then record the verdict on the file.
	 *
	 * @param string       $fileName The file name on the object.
	 * @param string       $content  The bytes.
	 * @param list<string> $tags     The tags the file carries.
	 *
	 * @return int The stored file's id.
	 *
	 * @throws RuntimeException When no scan can be made; the scanner's own refusal when the bytes are not clean.
	 *
	 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#scenario-an-attachment-is-scanned-before-it-is-stored
	 */
	public function write(string $fileName, string $content, array $tags): int {
		if ($this->scanner === null) {
			throw new RuntimeException(SubmissionAttachmentFetcher::NO_SCAN);
		}

		$verdict = $this->scanner->scanBytes(fileName: $fileName, bytes: $content);
		$file    = $this->files->addFile(
			target: new FileTarget(object: $this->object),
			upload: new FileUpload(fileName: $fileName, content: $content, share: false, tags: $tags)
		);
		$fileId  = (int)$file->getId();
		$this->scanner->record(fileId: $fileId, verdict: $verdict);

		return $fileId;
	}//end write()
}//end class

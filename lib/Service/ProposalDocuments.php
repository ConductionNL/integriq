<?php

/**
 * Integriq proposal documents
 *
 * Reads the voorstel and its bijlagen for a push to a raadsinformatiesysteem:
 * from a Nextcloud file or from inline content, converting a DOCX voorstel to PDF.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#requirement-collegevoorstel-push-to-ibabs-req-ris-002
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use InvalidArgumentException;
use OCP\Files\Conversion\IConversionManager;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use RuntimeException;

/**
 * Turns a document entry of a proposal into the name and bytes to upload.
 *
 * An entry is either `{fileId}` (a Nextcloud file) or `{name, content}` with an
 * optional `mimeType`. A DOCX entry asked for as PDF is converted through
 * Nextcloud's conversion manager, which needs the entry to be a Nextcloud file.
 *
 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#requirement-collegevoorstel-push-to-ibabs-req-ris-002
 */
class ProposalDocuments {

	/**
	 * The MIME type of a Word (DOCX) document.
	 *
	 * @var string
	 */
	public const DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

	/**
	 * The path of a file in a user's own files: `/<user>/files/...`. App data,
	 * other mounts outside a user's files and folders are refused, as in
	 * UserFilePayloadReader.
	 *
	 * @var string
	 */
	private const USER_FILES_PATH = '#^/[^/]+/files/.+#';

	/**
	 * The MIME type of a PDF document.
	 *
	 * @var string
	 */
	public const PDF_MIME = 'application/pdf';

	/**
	 * ProposalDocuments constructor.
	 *
	 * @param IRootFolder        $rootFolder  Nextcloud root folder, to read files by id.
	 * @param IConversionManager $conversions Nextcloud's document conversion manager.
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#requirement-collegevoorstel-push-to-ibabs-req-ris-002
	 */
	public function __construct(
		private readonly IRootFolder $rootFolder,
		private readonly IConversionManager $conversions,
	) {

	}//end __construct()

	/**
	 * The name and bytes of one document entry.
	 *
	 * @param mixed $entry The entry: `{fileId}` or `{name, content, mimeType?}`.
	 * @param bool  $asPdf Whether a DOCX entry is converted to PDF first.
	 *
	 * @return array{name: string, content: string} The document to upload.
	 *
	 * @throws InvalidArgumentException When the entry names no usable document.
	 * @throws RuntimeException         When a DOCX cannot be converted.
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-convert-docx-to-pdf-before-push
	 */
	public function read(mixed $entry, bool $asPdf): array {
		if (is_array($entry) === false) {
			throw new InvalidArgumentException('A document entry must be an object');
		}

		if (isset($entry['fileId']) === true) {
			return $this->fromFile(file: $this->file(fileId: $entry['fileId']), asPdf: $asPdf);
		}

		$document = $this->inline(entry: $entry);
		if ($asPdf === true && $this->isDocx(name: $document['name'], mimeType: $entry['mimeType'] ?? null) === true) {
			throw new RuntimeException('DOCX document ' . $document['name'] . ' must be a Nextcloud file to be converted to PDF');
		}

		return $document;

	}//end read()

	/**
	 * The name and bytes of a Nextcloud file, a DOCX converted to PDF when asked.
	 *
	 * @param File $file  The file.
	 * @param bool $asPdf Whether a DOCX is converted to PDF first.
	 *
	 * @return array{name: string, content: string} The document to upload.
	 *
	 * @throws RuntimeException When a DOCX cannot be converted.
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-convert-docx-to-pdf-before-push
	 */
	private function fromFile(File $file, bool $asPdf): array {
		if ($asPdf === true && $file->getMimeType() === self::DOCX_MIME) {
			return $this->convertToPdf(file: $file);
		}

		return [
			'name' => $file->getName(),
			'content' => $file->getContent(),
		];

	}//end fromFile()

	/**
	 * The name and content of an inline entry.
	 *
	 * @param array $entry The entry.
	 *
	 * @return array{name: string, content: string} The document to upload.
	 *
	 * @throws InvalidArgumentException When the name or content is missing.
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#requirement-collegevoorstel-push-to-ibabs-req-ris-002
	 */
	private function inline(array $entry): array {
		$name = $entry['name'] ?? null;
		$content = $entry['content'] ?? null;
		if (is_string($name) === false || $name === '' || is_string($content) === false) {
			throw new InvalidArgumentException('A document entry needs a fileId, or a name and content');
		}

		return [
			'name' => $name,
			'content' => $content,
		];

	}//end inline()

	/**
	 * The Nextcloud file with the given id, if it is in a user's own files.
	 *
	 * @param mixed $fileId The file id.
	 *
	 * @return File The file.
	 *
	 * @throws InvalidArgumentException When no file in a user's files has that id.
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#requirement-collegevoorstel-push-to-ibabs-req-ris-002
	 */
	private function file(mixed $fileId): File {
		if (is_numeric($fileId) === false) {
			throw new InvalidArgumentException('A document fileId must be a number');
		}

		$node = $this->rootFolder->getFirstNodeById((int) $fileId);
		if (($node instanceof File) === false || preg_match(self::USER_FILES_PATH, $node->getPath()) !== 1) {
			throw new InvalidArgumentException('No file in a user\'s files with id ' . $fileId);
		}

		return $node;

	}//end file()

	/**
	 * Whether an inline entry is a DOCX document, by its MIME type or extension.
	 *
	 * @param string $name     The file name.
	 * @param mixed  $mimeType The MIME type the entry gives, if any.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-convert-docx-to-pdf-before-push
	 */
	private function isDocx(string $name, mixed $mimeType): bool {
		if (is_string($mimeType) === true && $mimeType !== '') {
			return $mimeType === self::DOCX_MIME;
		}

		return strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'docx';

	}//end isDocx()

	/**
	 * The PDF rendering of a DOCX file.
	 *
	 * The conversion manager writes the PDF next to the source file; it is read
	 * and then deleted, so a push leaves the zaak folder as it was.
	 *
	 * @param File $file The DOCX file.
	 *
	 * @return array{name: string, content: string} The PDF to upload.
	 *
	 * @throws RuntimeException When no converter is installed or the conversion fails.
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-convert-docx-to-pdf-before-push
	 */
	private function convertToPdf(File $file): array {
		$pdf = $this->convertedFile(file: $file);
		$content = $pdf->getContent();
		$pdf->delete();

		return [
			'name' => pathinfo($file->getName(), PATHINFO_FILENAME) . '.pdf',
			'content' => $content,
		];

	}//end convertToPdf()

	/**
	 * The PDF the conversion manager writes for a DOCX file.
	 *
	 * @param File $file The DOCX file.
	 *
	 * @return File The converted PDF.
	 *
	 * @throws RuntimeException When no converter is installed or the conversion fails.
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-convert-docx-to-pdf-before-push
	 */
	private function convertedFile(File $file): File {
		if ($this->conversions->hasProviders() === false) {
			throw new RuntimeException('No document converter is installed to turn ' . $file->getName() . ' into PDF');
		}

		try {
			$pdf = $this->rootFolder->get($this->conversions->convert($file, self::PDF_MIME));
		} catch (\Exception $e) {
			throw new RuntimeException('Converting ' . $file->getName() . ' to PDF failed: ' . $e->getMessage(), 0, $e);
		}

		if (($pdf instanceof File) === false) {
			throw new RuntimeException('Converting ' . $file->getName() . ' to PDF gave no file');
		}

		return $pdf;

	}//end convertedFile()
}//end class

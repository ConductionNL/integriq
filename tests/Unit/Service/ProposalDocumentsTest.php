<?php

/**
 * Tests for ProposalDocuments.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Integriq\Service\ProposalDocuments;
use OCP\Files\Conversion\IConversionManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests for reading a proposal's documents and converting a DOCX voorstel to PDF.
 *
 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-convert-docx-to-pdf-before-push
 */
class ProposalDocumentsTest extends TestCase {

	/**
	 * @var IRootFolder|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $rootFolder;

	/**
	 * @var IConversionManager|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $conversions;

	private ProposalDocuments $documents;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->conversions = $this->createMock(IConversionManager::class);
		$this->documents = new ProposalDocuments($this->rootFolder, $this->conversions);

	}//end setUp()

	/**
	 * A file of the given name, MIME type and content.
	 *
	 * @param string $name     The file name.
	 * @param string $mimeType The MIME type.
	 * @param string $content  The content.
	 * @param string $path     The absolute path; a file in alice's files by default.
	 *
	 * @return File|\PHPUnit\Framework\MockObject\MockObject
	 */
	private function file(string $name, string $mimeType, string $content = '', string $path = '') {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn($name);
		$file->method('getPath')->willReturn($path !== '' ? $path : '/alice/files/zaak/' . $name);
		$file->method('getMimeType')->willReturn($mimeType);
		$file->method('getContent')->willReturn($content);
		return $file;

	}//end file()

	/**
	 * An inline entry is returned as given.
	 *
	 * @return void
	 */
	public function testAnInlineEntryIsReturnedAsGiven(): void {
		$this->assertSame(
			['name' => 'tekening.pdf', 'content' => 'bytes'],
			$this->documents->read(['name' => 'tekening.pdf', 'content' => 'bytes'], true)
		);

	}//end testAnInlineEntryIsReturnedAsGiven()

	/**
	 * A file entry reads the file's name and bytes.
	 *
	 * @return void
	 */
	public function testAFileEntryReadsTheFile(): void {
		$this->rootFolder->method('getFirstNodeById')->with(12)->willReturn($this->file('advies.pdf', 'application/pdf', '%PDF'));
		$this->conversions->expects($this->never())->method('convert');

		$this->assertSame(['name' => 'advies.pdf', 'content' => '%PDF'], $this->documents->read(['fileId' => '12'], true));

	}//end testAFileEntryReadsTheFile()

	/**
	 * A DOCX bijlage (not asked for as PDF) is uploaded as DOCX.
	 *
	 * @return void
	 */
	public function testADocxIsKeptWhenNoPdfIsAskedFor(): void {
		$this->rootFolder->method('getFirstNodeById')->willReturn($this->file('notitie.docx', ProposalDocuments::DOCX_MIME, 'PK'));
		$this->conversions->expects($this->never())->method('convert');

		$this->assertSame(['name' => 'notitie.docx', 'content' => 'PK'], $this->documents->read(['fileId' => 3], false));

	}//end testADocxIsKeptWhenNoPdfIsAskedFor()

	/**
	 * A DOCX file asked for as PDF is converted; the converted copy is read and deleted.
	 *
	 * @return void
	 */
	public function testADocxFileIsConvertedToPdf(): void {
		$docx = $this->file('raadsvoorstel.v2.docx', ProposalDocuments::DOCX_MIME, 'PK');
		$pdf = $this->file('raadsvoorstel.v2.pdf', 'application/pdf', '%PDF-1.7');
		$pdf->expects($this->once())->method('delete');
		$this->rootFolder->method('getFirstNodeById')->willReturn($docx);
		$this->conversions->method('hasProviders')->willReturn(true);
		$this->conversions->method('convert')->with($docx, 'application/pdf')->willReturn('/u/files/raadsvoorstel.v2.pdf');
		$this->rootFolder->method('get')->with('/u/files/raadsvoorstel.v2.pdf')->willReturn($pdf);

		$this->assertSame(
			['name' => 'raadsvoorstel.v2.pdf', 'content' => '%PDF-1.7'],
			$this->documents->read(['fileId' => 9], true)
		);

	}//end testADocxFileIsConvertedToPdf()

	/**
	 * A failing conversion names the file.
	 *
	 * @return void
	 */
	public function testAFailingConversionNamesTheFile(): void {
		$this->rootFolder->method('getFirstNodeById')->willReturn($this->file('voorstel.docx', ProposalDocuments::DOCX_MIME));
		$this->conversions->method('hasProviders')->willReturn(true);
		$this->conversions->method('convert')->willThrowException(new \Exception('converter down'));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Converting voorstel.docx to PDF failed: converter down');
		$this->documents->read(['fileId' => 9], true);

	}//end testAFailingConversionNamesTheFile()

	/**
	 * A conversion that lands on a folder is refused.
	 *
	 * @return void
	 */
	public function testAConversionThatGivesNoFileIsRefused(): void {
		$this->rootFolder->method('getFirstNodeById')->willReturn($this->file('voorstel.docx', ProposalDocuments::DOCX_MIME));
		$this->conversions->method('hasProviders')->willReturn(true);
		$this->conversions->method('convert')->willReturn('/u/files/x');
		$this->rootFolder->method('get')->willReturn($this->createMock(Folder::class));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('gave no file');
		$this->documents->read(['fileId' => 9], true);

	}//end testAConversionThatGivesNoFileIsRefused()

	/**
	 * An inline DOCX asked for as PDF cannot be converted and says so.
	 *
	 * @return void
	 */
	public function testAnInlineDocxCannotBeConverted(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('must be a Nextcloud file');
		$this->documents->read(['name' => 'Voorstel.DOCX', 'content' => 'PK'], true);

	}//end testAnInlineDocxCannotBeConverted()

	/**
	 * The given MIME type decides over the extension for an inline entry.
	 *
	 * @return void
	 */
	public function testTheGivenMimeTypeDecidesOverTheExtension(): void {
		$entry = ['name' => 'scan.docx', 'content' => '%PDF', 'mimeType' => 'application/pdf'];
		$this->assertSame(['name' => 'scan.docx', 'content' => '%PDF'], $this->documents->read($entry, true));

	}//end testTheGivenMimeTypeDecidesOverTheExtension()

	/**
	 * Unusable entries are refused with a reason.
	 *
	 * @return void
	 */
	public function testUnusableEntriesAreRefused(): void {
		foreach ([
			'not an object' => ['entry' => 'advies.pdf', 'message' => 'must be an object'],
			'no content'    => ['entry' => ['name' => 'a.pdf'], 'message' => 'needs a fileId, or a name and content'],
			'empty name'    => ['entry' => ['name' => '', 'content' => 'x'], 'message' => 'needs a fileId, or a name and content'],
			'bad file id'   => ['entry' => ['fileId' => 'abc'], 'message' => 'must be a number'],
		] as $case => $expected) {
			try {
				$this->documents->read($expected['entry'], false);
				$this->fail($case . ': no exception');
			} catch (InvalidArgumentException $e) {
				$this->assertStringContainsString($expected['message'], $e->getMessage(), $case);
			}
		}

	}//end testUnusableEntriesAreRefused()

	/**
	 * A file id that names a folder, or nothing, is refused.
	 *
	 * @return void
	 */
	public function testAFileIdWithoutAFileIsRefused(): void {
		$this->rootFolder->method('getFirstNodeById')->willReturn(null);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage("No file in a user's files with id 404");
		$this->documents->read(['fileId' => 404], false);

	}//end testAFileIdWithoutAFileIsRefused()

	/**
	 * A file id outside a user's own files (app data, the root, a bare user folder) is refused and never read.
	 *
	 * @return void
	 */
	public function testAFileOutsideAUsersFilesIsRefused(): void {
		foreach (['/appdata_oc123/integriq/secret.pdf', '/alice/files_trashbin/files/x.pdf', '/alice/cache/x.pdf', '/secret.pdf'] as $path) {
			$rootFolder = $this->createMock(IRootFolder::class);
			$file = $this->createMock(File::class);
			$file->method('getPath')->willReturn($path);
			$file->method('getMimeType')->willReturn(ProposalDocuments::DOCX_MIME);
			$file->expects($this->never())->method('getContent');
			$rootFolder->method('getFirstNodeById')->willReturn($file);
			$conversions = $this->createMock(IConversionManager::class);
			$conversions->expects($this->never())->method('convert');

			try {
				(new ProposalDocuments($rootFolder, $conversions))->read(['fileId' => 7], true);
				$this->fail($path . ': no exception');
			} catch (InvalidArgumentException $e) {
				$this->assertSame("No file in a user's files with id 7", $e->getMessage(), $path);
			}
		}

	}//end testAFileOutsideAUsersFilesIsRefused()
}//end class

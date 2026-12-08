<?php

/**
 * Unit tests for AttachmentDestination.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\OpenFormulieren
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#scenario-an-attachment-is-scanned-before-it-is-stored
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\OpenFormulieren;

use OCA\Integriq\Service\OpenFormulieren\AttachmentDestination;
use OCA\Integriq\Service\OpenFormulieren\SubmissionAttachmentFetcher;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\UploadMalwareCheckInterface;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\File\FileTarget;
use OCA\OpenRegister\Service\File\FileUpload;
use OCP\Files\File;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Scan first, write only on a clean scan, then keep the verdict.
 */
#[CoversClass(AttachmentDestination::class)]
class AttachmentDestinationTest extends TestCase {

	/**
	 * The order of calls across scanner and FileService.
	 *
	 * @var list<string>
	 */
	private array $calls = [];

	/**
	 * A FileService that records each write and answers file 7.
	 *
	 * @return FileService The double.
	 */
	private function files(): FileService {
		$files = $this->getMockBuilder(className: FileService::class)->disableOriginalConstructor()->getMock();
		$files->method('addFile')->willReturnCallback(
			function (FileTarget $target, FileUpload $upload): File {
				$this->calls[] = 'write ' . $upload->fileName . ' ' . implode(',', $upload->tags) . ' on ' . $target->object->getUuid();
				$file = $this->createMock(originalClassName: File::class);
				$file->method('getId')->willReturn(7);
				return $file;
			}
		);

		return $files;
	}//end files()

	/**
	 * The created object.
	 *
	 * @return ObjectEntity The case.
	 */
	private function object(): ObjectEntity {
		$case = new ObjectEntity();
		$case->setUuid('case-1');
		return $case;
	}//end object()

	/**
	 * A clean scan comes before the write, and its verdict is recorded on the stored file.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#scenario-an-attachment-is-scanned-before-it-is-stored
	 */
	public function testACleanScanIsWrittenAndRecorded(): void {
		$scanner = $this->createMock(originalClassName: UploadMalwareCheckInterface::class);
		$scanner->method('scanBytes')->willReturnCallback(
			function (string $fileName, string $bytes): array {
				$this->calls[] = 'scan ' . $fileName . ' ' . $bytes;
				return ['verdict' => 'clean', 'engine' => 'test', 'scannedAt' => '2026-12-08T11:00:00Z', 'members' => 0];
			}
		);
		$scanner->method('record')->willReturnCallback(
			function (int $fileId, array $verdict): bool {
				$this->calls[] = 'record ' . $fileId . ' ' . $verdict['verdict'];
				return true;
			}
		);
		$destination = new AttachmentDestination(files: $this->files(), scanner: $scanner, object: $this->object());

		$this->assertTrue(condition: $destination->canScan());
		$this->assertSame(expected: 7, actual: $destination->write(fileName: 'plan.pdf', content: 'PDF', tags: ['open-formulieren-bijlage']));
		$this->assertSame(
			expected: ['scan plan.pdf PDF', 'write plan.pdf open-formulieren-bijlage on case-1', 'record 7 clean'],
			actual: $this->calls
		);
	}//end testACleanScanIsWrittenAndRecorded()

	/**
	 * A refused scan writes nothing and the refusal reaches the caller.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#scenario-an-attachment-is-scanned-before-it-is-stored
	 */
	public function testARefusedScanWritesNothing(): void {
		$scanner = $this->createMock(originalClassName: UploadMalwareCheckInterface::class);
		$scanner->method('scanBytes')->willThrowException(new RuntimeException(message: 'malware found'));
		$scanner->expects($this->never())->method('record');
		$destination = new AttachmentDestination(files: $this->files(), scanner: $scanner, object: $this->object());

		try {
			$destination->write(fileName: 'virus.pdf', content: 'EICAR', tags: []);
			$this->fail(message: 'The refusal must reach the caller.');
		} catch (RuntimeException $refusal) {
			$this->assertSame(expected: 'malware found', actual: $refusal->getMessage());
		}

		$this->assertSame(expected: [], actual: $this->calls);
	}//end testARefusedScanWritesNothing()

	/**
	 * Without a malware check nothing can be written.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#scenario-an-attachment-is-scanned-before-it-is-stored
	 */
	public function testWithoutAScannerNothingIsWritten(): void {
		$destination = new AttachmentDestination(files: $this->files(), scanner: null, object: $this->object());

		$this->assertFalse(condition: $destination->canScan());
		$this->expectExceptionMessage(message: SubmissionAttachmentFetcher::NO_SCAN);
		try {
			$destination->write(fileName: 'a.pdf', content: 'x', tags: []);
		} finally {
			$this->assertSame(expected: [], actual: $this->calls);
		}
	}//end testWithoutAScannerNothingIsWritten()
}//end class

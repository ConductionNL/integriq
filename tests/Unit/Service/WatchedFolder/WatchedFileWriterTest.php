<?php

/**
 * Unit tests for WatchedFileWriter and the WatchedFolder value it reads.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\WatchedFolder
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\WatchedFolder;

use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\WatchedFolder\WatchedFileWriter;
use OCA\Integriq\Service\WatchedFolder\WatchedFolder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\File\FileTarget;
use OCA\OpenRegister\Service\File\FileUpload;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\ObjectService;
use OCP\Files\File;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * A text file carries its content into the object; a save without a uuid attaches nothing.
 */
#[CoversClass(WatchedFileWriter::class)]
#[CoversClass(WatchedFolder::class)]
final class WatchedFileWriterTest extends TestCase {

	/**
	 * A file double.
	 *
	 * @param string $mimetype The mimetype.
	 *
	 * @return File
	 */
	private function file(string $mimetype): File {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(7);
		$file->method('getName')->willReturn('orders.csv');
		$file->method('getPath')->willReturn('/alice/files/inbox/orders.csv');
		$file->method('getMimetype')->willReturn($mimetype);
		$file->method('getSize')->willReturn(12);
		$file->method('getMTime')->willReturn(1700000000);
		$file->method('getContent')->willReturn("id,name\n1,a\n");

		return $file;
	}//end file()

	/**
	 * A watched folder without a mapping, owned by alice.
	 *
	 * @return WatchedFolder
	 */
	private function watched(): WatchedFolder {
		return new WatchedFolder(['id' => 'sync-1'], ['configuration' => ['ownerUid' => 'alice']]);
	}//end watched()

	public function testATextFileIsSavedWithItsContentAndAttached(): void {
		$saved = null;
		$entity = new ObjectEntity();
		$entity->setUuid('obj-1');
		$objects = $this->createMock(ObjectService::class);
		$objects->expects($this->once())->method('saveObject')->willReturnCallback(
			function (array $object) use (&$saved, $entity): ObjectEntity {
				$saved = $object;
				return $entity;
			}
		);
		$attached = null;
		$files = $this->getMockBuilder(FileService::class)->disableOriginalConstructor()->onlyMethods(['addFile'])->getMock();
		$files->expects($this->once())->method('addFile')->willReturnCallback(
			function (FileTarget $target, FileUpload $upload) use (&$attached): File {
				$attached = [$target->object, $upload->fileName];
				return $this->createMock(File::class);
			}
		);
		$mappings = $this->createMock(MappingService::class);
		$mappings->expects($this->never())->method('executeMapping');

		$writer = new WatchedFileWriter($mappings, $objects, $files, new NullLogger());
		$uuid = $writer->write($this->watched(), $this->file('text/csv'), ['register' => 'r', 'schema' => 's']);

		self::assertSame('obj-1', $uuid);
		self::assertSame("id,name\n1,a\n", $saved['content']);
		self::assertSame('alice', $saved['owner']);
		self::assertSame(7, $saved['fileId']);
		self::assertSame(['obj-1', 'orders.csv'], $attached);
	}//end testATextFileIsSavedWithItsContentAndAttached()

	public function testASaveWithoutAUuidAttachesNothing(): void {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('saveObject')->willReturnCallback(
			static function (array $object): ObjectEntity {
				self::assertArrayNotHasKey('content', $object, 'a PDF is not read into the object');
				return new ObjectEntity();
			}
		);
		$files = $this->getMockBuilder(FileService::class)->disableOriginalConstructor()->onlyMethods(['addFile'])->getMock();
		$files->expects($this->never())->method('addFile');

		$writer = new WatchedFileWriter($this->createMock(MappingService::class), $objects, $files, new NullLogger());

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('saved no object for "orders.csv"');
		$writer->write($this->watched(), $this->file('application/pdf'), ['register' => 'r', 'schema' => 's']);
	}//end testASaveWithoutAUuidAttachesNothing()

	public function testTheFolderReadsItsDefaultsWhenTheConfigurationIsNoObject(): void {
		$bare = new WatchedFolder(['sourceConfig' => 'not an object'], ['configuration' => 'not an object']);

		self::assertSame('*', $bare->pattern());
		self::assertSame(60, $bare->stableSeconds());
		self::assertSame('', $bare->ownerUid());

		$set = new WatchedFolder(['sourceConfig' => ['pattern' => '*.csv']], []);
		self::assertSame('*.csv', $set->pattern());
	}//end testTheFolderReadsItsDefaultsWhenTheConfigurationIsNoObject()
}//end class

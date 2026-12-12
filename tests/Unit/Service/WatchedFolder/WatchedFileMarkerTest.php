<?php

/**
 * WatchedFileMarker: existing folders, name collisions and missing tags.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\WatchedFolder
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\WatchedFolder;

use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\NextcloudFolderFiles;
use OCA\Integriq\Service\WatchedFolder\WatchedFileMarker;
use OCA\Integriq\Service\WatchedFolder\WatchedFolder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;
use OCP\SystemTag\TagNotFoundException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The branches the ingest job tests do not reach.
 */
#[CoversClass(WatchedFileMarker::class)]
final class WatchedFileMarkerTest extends TestCase {

	/**
	 * An existing processed folder is reused, and a file whose name is taken there keeps both.
	 *
	 * @return void
	 */
	public function testAnExistingFolderIsReusedAndANameCollisionKeepsBoth(): void {
		$processed = $this->createMock(Folder::class);
		$processed->method('nodeExists')->with('report.csv')->willReturn(true);
		$processed->method('getPath')->willReturn('/admin/files/inbox/done');

		$root = $this->createMock(Folder::class);
		$root->method('nodeExists')->with('done')->willReturn(true);
		$root->method('get')->with('done')->willReturn($processed);
		$root->expects($this->never())->method('newFolder');

		$files = $this->createMock(NextcloudFolderFiles::class);
		$files->method('folder')->willReturn($root);

		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn('report.csv');
		$file->method('getId')->willReturn(42);
		$file->expects($this->once())->method('move')->with('/admin/files/inbox/done/42-report.csv');

		$marker = new WatchedFileMarker(
			files: $files,
			tags: $this->createMock(ISystemTagManager::class),
			tagMapper: $this->createMock(ISystemTagObjectMapper::class),
			logger: $this->createMock(LoggerInterface::class)
		);
		$marker->succeeded(watched: new WatchedFolder(synchronization: ['sourceConfig' => ['processedPath' => '/done/']], source: []), file: $file);
	}//end testAnExistingFolderIsReusedAndANameCollisionKeepsBoth()

	/**
	 * A tag that does not exist yet is made, and the failed file gets it.
	 *
	 * @return void
	 */
	public function testAMissingTagIsMade(): void {
		$tag = $this->createMock(ISystemTag::class);
		$tag->method('getId')->willReturn('7');
		$tags = $this->createMock(ISystemTagManager::class);
		$tags->method('getTag')->willThrowException(new TagNotFoundException());
		$tags->expects($this->once())->method('createTag')->with(WatchedFileMarker::TAG_FAILED, true, false)->willReturn($tag);

		$mapper = $this->createMock(ISystemTagObjectMapper::class);
		$mapper->expects($this->once())->method('assignTags')->with('42', 'files', ['7']);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with('integriq: watched file "a.csv" was not written: bad row', ['synchronization' => 's-1']);

		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn('a.csv');
		$file->method('getId')->willReturn(42);

		$marker = new WatchedFileMarker(files: $this->createMock(NextcloudFolderFiles::class), tags: $tags, tagMapper: $mapper, logger: $logger);
		$marker->failed(
			watched: new WatchedFolder(synchronization: ['id' => 's-1', 'sourceConfig' => ['after' => 'tag']], source: []),
			file: $file,
			reason: 'bad row'
		);
	}//end testAMissingTagIsMade()
}//end class

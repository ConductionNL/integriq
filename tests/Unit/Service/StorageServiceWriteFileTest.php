<?php

/**
 * StorageService::writeFile writes in the Integriq system user's folder.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\StorageService;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\InvalidPathException;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for StorageService::writeFile.
 */
#[CoversClass(StorageService::class)]
class StorageServiceWriteFileTest extends TestCase {

	/**
	 * The service over a root folder whose system user folder holds $uploadFolder at /uploads.
	 *
	 * @param Node $uploadFolder The node at the path.
	 *
	 * @return StorageService
	 */
	private function service(Node $uploadFolder): StorageService {
		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('get')->with('/uploads')->willReturn($uploadFolder);

		$root = $this->createMock(IRootFolder::class);
		$root->expects($this->once())->method('getUserFolder')->with(StorageService::APP_USER)->willReturn($userFolder);

		return new StorageService(
			rootFolder: $root,
			config: $this->createMock(IAppConfig::class),
			cacheFactory: $this->createMock(ICacheFactory::class),
			userManager: $this->createMock(IUserManager::class),
		);
	}//end service()

	/**
	 * An existing file is overwritten in the system user's folder.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/storage-uploads/spec.md#scenario-overwrite-existing-file
	 */
	public function testAnExistingFileIsOverwritten(): void {
		$file = $this->createMock(File::class);
		$file->expects($this->once())->method('putContent')->with('hello');

		$folder = $this->createMock(Folder::class);
		$folder->method('get')->with('a.txt')->willReturn($file);
		$folder->expects($this->never())->method('newFile');

		$this->assertSame($file, $this->service(uploadFolder: $folder)->writeFile(path: '/uploads', fileName: 'a.txt', content: 'hello'));
	}//end testAnExistingFileIsOverwritten()

	/**
	 * A missing file is created in the system user's folder.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/storage-uploads/spec.md#scenario-create-new-file
	 */
	public function testAMissingFileIsCreated(): void {
		$file = $this->createMock(File::class);

		$folder = $this->createMock(Folder::class);
		$folder->method('get')->with('a.txt')->willThrowException(new NotFoundException());
		$folder->expects($this->once())->method('newFile')->with('a.txt', 'hello')->willReturn($file);

		$this->assertSame($file, $this->service(uploadFolder: $folder)->writeFile(path: '/uploads', fileName: 'a.txt', content: 'hello'));
	}//end testAMissingFileIsCreated()

	/**
	 * A path that holds a file, not a folder, is refused and nothing is written.
	 *
	 * @return void
	 */
	public function testAPathThatIsNotAFolderIsRefused(): void {
		$notAFolder = $this->createMock(File::class);
		$notAFolder->expects($this->never())->method('putContent');

		$this->expectException(InvalidPathException::class);
		$this->expectExceptionMessage('The upload target /uploads is not a folder');

		$this->service(uploadFolder: $notAFolder)->writeFile(path: '/uploads', fileName: 'a.txt', content: 'hello');
	}//end testAPathThatIsNotAFolderIsRefused()

	/**
	 * A folder where the file should go is refused, and nothing is created beside it.
	 *
	 * @return void
	 */
	public function testAFolderWhereTheFileShouldGoIsRefused(): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('get')->with('a.txt')->willReturn($this->createMock(Folder::class));
		$folder->expects($this->never())->method('newFile');

		$this->expectException(InvalidPathException::class);
		$this->expectExceptionMessage('The upload file a.txt is not a file');

		$this->service(uploadFolder: $folder)->writeFile(path: '/uploads', fileName: 'a.txt', content: 'hello');
	}//end testAFolderWhereTheFileShouldGoIsRefused()
}//end class

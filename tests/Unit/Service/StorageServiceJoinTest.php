<?php

/**
 * StorageService joining parts when a sub folder is listed after them.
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
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for StorageService::writePart joining the parts.
 */
#[CoversClass(StorageService::class)]
class StorageServiceJoinTest extends TestCase {

	/**
	 * A part file in the parts folder.
	 *
	 * @param string $name    Its name.
	 * @param string $content Its content.
	 * @param Folder $folder  Its parent.
	 *
	 * @return File
	 */
	private function part(string $name, string $content, Folder $folder): File {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn($name);
		$file->method('getParent')->willReturn($folder);
		$file->method('getContent')->willReturn($content);
		$file->expects($this->once())->method('delete');
		return $file;
	}//end part()

	/**
	 * The last part joins every part in name order; a sub folder listed after the parts is skipped, not read or deleted.
	 *
	 * @return void
	 */
	public function testLastPartJoinsThePartsAndSkipsASubFolder(): void {
		$partsFolder = $this->createMock(Folder::class);
		$partsFolder->method('getPath')->willReturn('/up/doc.txt_parts');
		$first  = $this->part(name: '1.part.txt', content: 'abc', folder: $partsFolder);
		$second = $this->part(name: '2.part.txt', content: 'def', folder: $partsFolder);
		$sub    = $this->createMock(Folder::class);
		$sub->method('getName')->willReturn('sub');
		$sub->expects($this->never())->method('delete');

		$partsFolder->expects($this->once())->method('newFile')->with('2.part.txt', 'def')->willReturn($second);
		$partsFolder->method('getDirectoryListing')->willReturnOnConsecutiveCalls([$first, $second, $sub], []);
		$partsFolder->expects($this->once())->method('delete');

		$target = $this->createMock(File::class);
		$target->method('getExtension')->willReturn('txt');
		$target->expects($this->once())->method('putContent')->with('abcdef');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getFirstNodeById')->with(7)->willReturn($target);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturn($userFolder);
		$root->method('get')->with('/up/doc.txt_parts')->willReturn($partsFolder);

		$cache = $this->createMock(ICache::class);
		$cache->method('get')->with('upload_p')->willReturn(
			['upload-target-id' => 7, 'upload-target-path' => '/up/doc.txt_parts', 'number-of-parts' => 2]
		);
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->willReturn($cache);

		$service = new StorageService(
			rootFolder: $root,
			config: $this->createMock(IAppConfig::class),
			cacheFactory: $factory,
			userManager: $this->createMock(IUserManager::class)
		);

		$this->assertTrue($service->writePart(partId: 2, partUuid: 'p', data: 'def'));
	}//end testLastPartJoinsThePartsAndSkipsASubFolder()
}//end class

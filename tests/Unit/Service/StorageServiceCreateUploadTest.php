<?php

/**
 * StorageService::createUpload with the part size the spec names (one million bytes).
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
 *
 * @spec openspec/specs/storage-uploads/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\StorageService;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

/**
 * Initialising an upload hands out the parts and caches what each part needs.
 */
class StorageServiceCreateUploadTest extends TestCase {

	/**
	 * The cache's entries, by key.
	 *
	 * @var array<string,mixed>
	 */
	private array $cached = [];

	/**
	 * A service over the root folder given, with the spec's default part size.
	 *
	 * @param IRootFolder $root The root folder.
	 *
	 * @return StorageService
	 */
	private function service(IRootFolder $root): StorageService {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueInt')->with('integriq', 'part-size', 1000000)->willReturn(1000000);

		$cache = $this->createMock(ICache::class);
		$cache->method('set')->willReturnCallback(
			function (string $key, $value): bool {
				$this->cached[$key] = $value;
				return true;
			}
		);
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->willReturn($cache);

		return new StorageService(
			rootFolder: $root,
			config: $config,
			cacheFactory: $factory,
			userManager: $this->createMock(IUserManager::class)
		);
	}//end service()

	/**
	 * A 2.5 MB upload at a part size of one million bytes is three parts, each cached with the target and the parts folder.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/storage-uploads/spec.md#scenario-25-mb-upload-at-default-1-mb-part-size-produces-3-parts
	 */
	public function testTwoAndAHalfMegabytesMakeThreeParts(): void {
		$target = $this->createMock(File::class);
		$target->method('getId')->willReturn(42);
		$partsFolder = $this->createMock(Folder::class);
		$partsFolder->method('getPath')->willReturn('/Uploads/big.bin_parts');
		$uploads = $this->createMock(Folder::class);
		$uploads->expects($this->once())->method('newFile')->with('big.bin')->willReturn($target);
		$uploads->expects($this->once())->method('newFolder')->with('big.bin_parts')->willReturn($partsFolder);
		$root = $this->createMock(IRootFolder::class);
		$root->method('get')->with('/Uploads')->willReturn($uploads);

		$parts = $this->service(root: $root)->createUpload(path: '/Uploads', fileName: 'big.bin', size: 2500000, objectId: 'obj-1');

		$this->assertSame(expected: [1000000, 1000000, 500000], actual: array_column($parts, 'size'));
		$this->assertSame(expected: [1, 2, 3], actual: array_column($parts, 'order'));
		$this->assertSame(expected: ['obj-1', 'obj-1', 'obj-1'], actual: array_column($parts, 'object'));
		$this->assertSame(expected: [false, false, false], actual: array_column($parts, 'successful'));
		$this->assertCount(3, $this->cached);
		foreach ($parts as $part) {
			$entry = $this->cached['upload_' . $part['id']];
			$this->assertSame(expected: 42, actual: $entry[StorageService::UPLOAD_TARGET_ID]);
			$this->assertSame(expected: '/Uploads/big.bin_parts', actual: $entry[StorageService::UPLOAD_TARGET_PATH]);
			$this->assertEquals(expected: 3, actual: $entry[StorageService::NUMBER_OF_PARTS]);
		}
	}//end testTwoAndAHalfMegabytesMakeThreeParts()

	/**
	 * A target path that does not exist raises NotFoundException and writes nothing to the cache.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/storage-uploads/spec.md#scenario-missing-target-path-raises-notfoundexception
	 */
	public function testAMissingTargetPathRaisesNotFoundAndCachesNothing(): void {
		$root = $this->createMock(IRootFolder::class);
		$root->method('get')->with('/Uploads')->willThrowException(new NotFoundException());

		try {
			$this->service(root: $root)->createUpload(path: '/Uploads', fileName: 'x.bin', size: 100);
			$this->fail('createUpload should have thrown NotFoundException');
		} catch (NotFoundException) {
			$this->assertSame(expected: [], actual: $this->cached);
		}
	}//end testAMissingTargetPathRaisesNotFoundAndCachesNothing()

}//end class

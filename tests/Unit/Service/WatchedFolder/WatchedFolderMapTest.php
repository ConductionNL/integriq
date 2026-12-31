<?php

/**
 * The watched-folder map is cached for a minute and rebuilt when the entry is gone.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\WatchedFolder
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-a-folder-in-nextcloud-files-is-a-watched-source-req-sftp-003
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\WatchedFolder;

use OCA\Integriq\Service\WatchedFolder\WatchedFolderMap;
use OCA\Integriq\Service\WatchedFolder\WatchedFolders;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Cache hit, cache miss and queueing of the folder map.
 */
#[CoversClass(WatchedFolderMap::class)]
final class WatchedFolderMapTest extends TestCase {

	// phpcs:disable PEAR.Commenting.FunctionComment.Missing -- arrange/act/assert PHPUnit conventions.

	/**
	 * The cache double.
	 *
	 * @var ICache&MockObject
	 */
	private ICache&MockObject $cache;

	/**
	 * The folders double.
	 *
	 * @var WatchedFolders&MockObject
	 */
	private WatchedFolders&MockObject $folders;

	/**
	 * The map under test.
	 *
	 * @var WatchedFolderMap
	 */
	private WatchedFolderMap $map;

	protected function setUp(): void {
		$this->cache = $this->createMock(type: ICache::class);
		$this->folders = $this->createMock(type: WatchedFolders::class);
		$factory = $this->createStub(type: ICacheFactory::class);
		$factory->method('createDistributed')->willReturn($this->cache);
		$this->map = new WatchedFolderMap(folders: $this->folders, cacheFactory: $factory);
	}//end setUp()

	public function testACachedMapAnswersWithoutReadingTheFolders(): void {
		$this->cache->method('get')->willReturn([7 => ['sync-a', 'sync-b']]);
		$this->folders->expects($this->never())->method('map');

		$this->assertSame(expected: ['sync-a', 'sync-b'], actual: $this->map->watching(folderId: 7));
	}//end testACachedMapAnswersWithoutReadingTheFolders()

	public function testAMissingEntryRebuildsTheMapAndCachesItForAMinute(): void {
		$built = [7 => ['sync-a']];
		$this->cache->method('get')->willReturn(null);
		$this->folders->expects($this->once())->method('map')->willReturn($built);
		$this->cache->expects($this->once())->method('set')->with('watched-folder-map', $built, 60);

		$this->assertSame(expected: ['sync-a'], actual: $this->map->watching(folderId: 7));
	}//end testAMissingEntryRebuildsTheMapAndCachesItForAMinute()

	public function testAFolderNobodyWatchesHasNoSynchronizations(): void {
		$this->cache->method('get')->willReturn([7 => ['sync-a']]);

		$this->assertSame(expected: [], actual: $this->map->watching(folderId: 99));
	}//end testAFolderNobodyWatchesHasNoSynchronizations()

	public function testTheSynchronizationIdsAreReturnedAsAList(): void {
		$this->cache->method('get')->willReturn([7 => [3 => 'sync-a', 9 => 'sync-b']]);

		$this->assertSame(expected: ['sync-a', 'sync-b'], actual: $this->map->watching(folderId: 7));
	}//end testTheSynchronizationIdsAreReturnedAsAList()

	public function testQueueingPassesTheFileAndSynchronizationOnAndReturnsTheAnswer(): void {
		$this->folders->expects($this->once())->method('queue')
			->with(fileId: 12, synchronizationId: 'sync-a')
			->willReturn(true);

		$this->assertTrue(condition: $this->map->queue(fileId: 12, synchronizationId: 'sync-a'));
	}//end testQueueingPassesTheFileAndSynchronizationOnAndReturnsTheAnswer()
}//end class

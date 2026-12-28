<?php

/**
 * Unit tests for the OpenRegister lookups of WatchedFolders: an empty id, a
 * missing source, a lookup that throws and a listing that is not a list.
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
 *
 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-a-folder-in-nextcloud-files-is-a-watched-source-req-sftp-003
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\WatchedFolder;

use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\NextcloudFolderFiles;
use OCA\Integriq\Service\WatchedFolder\WatchedFolders;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(\OCA\Integriq\Service\WatchedFolder\WatchedFolders::class)]
#[UsesClass(\OCA\Integriq\Service\WatchedFolder\WatchedFolder::class)]
final class WatchedFoldersLookupTest extends TestCase {

	/**
	 * The OpenRegister double.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService $objects;

	/**
	 * Build the double.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->objects = $this->createMock(originalClassName: ObjectService::class);
	}//end setUp()

	/**
	 * An empty id is not looked up at all.
	 *
	 * @return void
	 */
	public function testAnEmptyIdIsNotLookedUp(): void {
		$this->objects->expects($this->never())->method('find');

		$this->assertNull(actual: $this->folders()->byId(synchronizationId: ''));
	}//end testAnEmptyIdIsNotLookedUp()

	/**
	 * A lookup that throws reads as not found.
	 *
	 * @return void
	 */
	public function testAThrowingLookupIsNotFound(): void {
		$this->objects->expects($this->once())->method('find')->willThrowException(new RuntimeException('db down'));

		$this->assertNull(actual: $this->folders()->byId(synchronizationId: 'sync-1'));
	}//end testAThrowingLookupIsNotFound()

	/**
	 * A folder synchronization whose source cannot be found watches nothing.
	 *
	 * @return void
	 */
	public function testASynchronizationWithoutItsSourceWatchesNothing(): void {
		$this->objects->method('find')->willReturnCallback(
			fn ($id): ?ObjectEntity => $id === 'sync-1'
				? $this->entity(id: 'sync-1', data: ['sourceType' => 'nextcloud-folder', 'sourceId' => 'src-missing'])
				: null
		);

		$this->assertNull(actual: $this->folders()->byId(synchronizationId: 'sync-1'));
	}//end testASynchronizationWithoutItsSourceWatchesNothing()

	/**
	 * A synchronization without a source id watches nothing and looks up no source.
	 *
	 * @return void
	 */
	public function testASynchronizationWithoutASourceIdWatchesNothing(): void {
		$this->objects->expects($this->once())->method('find')
			->willReturn($this->entity(id: 'sync-1', data: ['sourceType' => 'nextcloud-folder']));

		$this->assertNull(actual: $this->folders()->byId(synchronizationId: 'sync-1'));
	}//end testASynchronizationWithoutASourceIdWatchesNothing()

	/**
	 * A listing that throws, or that is not a list, gives no watched folders.
	 *
	 * @return void
	 */
	public function testAFailedOrMalformedListingGivesNoFolders(): void {
		$this->objects->method('findAll')->willThrowException(new RuntimeException('db down'));
		$this->assertSame(expected: [], actual: $this->folders()->all());

		$this->setUp();
		$this->objects->method('findAll')->willReturn(['results' => 'not a list']);
		$this->objects->expects($this->never())->method('find');
		$this->assertSame(expected: [], actual: $this->folders()->all());
	}//end testAFailedOrMalformedListingGivesNoFolders()

	/**
	 * A listing without a results key is the list itself; non-entities are dropped.
	 *
	 * @return void
	 */
	public function testABareListingIsTheListItself(): void {
		$this->objects->method('findAll')->willReturn(
			[
				'junk',
				$this->entity(id: 'sync-1', data: ['sourceType' => 'nextcloud-folder', 'sourceId' => 'src-1']),
			]
		);
		$this->objects->method('find')->willReturn($this->entity(id: 'src-1', data: ['type' => 'nextcloud-folder']));

		$all = $this->folders()->all();

		$this->assertCount(expectedCount: 1, haystack: $all);
		$this->assertSame(expected: 'sync-1', actual: $all[0]->synchronizationId());
	}//end testABareListingIsTheListItself()

	/**
	 * An entity.
	 *
	 * @param string               $id   The uuid.
	 * @param array<string, mixed> $data The object data.
	 *
	 * @return ObjectEntity
	 */
	private function entity(string $id, array $data): ObjectEntity {
		$object = new ObjectEntity();
		$object->setUuid($id);
		$object->setObject(['id' => $id] + $data);

		return $object;
	}//end entity()

	/**
	 * The folders over the doubles.
	 *
	 * @return WatchedFolders
	 */
	private function folders(): WatchedFolders {
		return new WatchedFolders(
			objects: $this->objects,
			files: $this->createMock(originalClassName: NextcloudFolderFiles::class),
			jobs: $this->createMock(originalClassName: IJobList::class),
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);
	}//end folders()
}//end class

<?php

/**
 * Unit tests for the watched-folder sweep: a file no event announced is
 * queued once, and a synchronization whose target does not resolve stops
 * before any file is read.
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

use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\Integriq\Service\WatchedFolder\WatchedFileMarker;
use OCA\Integriq\Service\WatchedFolder\WatchedFileDelivery;
use OCA\Integriq\Service\WatchedFolder\WatchedFolder;
use OCA\Integriq\Service\WatchedFolder\WatchedFolderTargetCheck;
use OCA\Integriq\Service\WatchedFolder\WatchedFolders;
use OCA\Integriq\Service\WatchedFolderService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Service\WatchedFolderService::class)]
#[CoversClass(\OCA\Integriq\Service\WatchedFolder\WatchedFolder::class)]
final class WatchedFolderSweepTest extends TestCase {

	/**
	 * The jobs queued, as `fileId@synchronizationId`.
	 *
	 * @var list<string>
	 */
	private array $queued = [];

	/**
	 * The synchronizations whose folder was listed.
	 *
	 * @var list<string>
	 */
	private array $listings = [];

	/**
	 * A file without a contract is queued; a file with one is not; a file already queued is not counted again.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/data-infra-connectors/spec.md#scenario-a-file-the-upload-event-missed-is-found-by-the-sweep
	 */
	public function testAnUnannouncedFileIsQueued(): void {
		$watched = [$this->watched(id: 'sync-1', targetId: 'opencatalogi/publication')];

		$result = $this->service(watched: $watched, listed: ['sync-1' => [41, 42, 43]], alreadyQueued: [43])->sweep();

		$this->assertSame(expected: ['queued' => 1, 'stopped' => []], actual: $result);
		$this->assertSame(expected: ['42@sync-1'], actual: $this->queued);
	}//end testAnUnannouncedFileIsQueued()

	/**
	 * A synchronization whose target names no register and schema is stopped before its folder is listed,
	 * and the next one still runs.
	 *
	 * @return void
	 */
	public function testAnUnresolvedTargetStopsBeforeAnyFile(): void {
		$watched = [$this->watched(id: 'sync-bad', targetId: ''), $this->watched(id: 'sync-2', targetId: 'opencatalogi/publication')];

		$result = $this->service(watched: $watched, listed: ['sync-2' => []], alreadyQueued: [])->sweep();

		$this->assertSame(expected: ['queued' => 0, 'stopped' => ['sync-bad']], actual: $result);
		$this->assertSame(expected: ['sync-2'], actual: $this->listings, message: 'the stopped synchronization was not listed');
	}//end testAnUnresolvedTargetStopsBeforeAnyFile()

	/**
	 * An intake synchronization is swept too, whatever its target register: its files go to an app.
	 *
	 * @return void
	 */
	public function testAnIntakeSynchronizationIsSwept(): void {
		$intake = new WatchedFolder(
			synchronization: ['id' => 'sync-intake', 'sourceConfig' => ['target' => 'intake', 'intakeApp' => 'filinq']],
			source: []
		);

		$result = $this->service(watched: [$intake], listed: ['sync-intake' => [44]], alreadyQueued: [])->sweep();

		$this->assertSame(expected: ['queued' => 1, 'stopped' => []], actual: $result);
		$this->assertSame(expected: ['44@sync-intake'], actual: $this->queued);
	}//end testAnIntakeSynchronizationIsSwept()

	/**
	 * One watched folder.
	 *
	 * @param string $id       The synchronization id.
	 * @param string $targetId The synchronization's target.
	 *
	 * @return WatchedFolder
	 */
	private function watched(string $id, string $targetId): WatchedFolder {
		return new WatchedFolder(
			synchronization: ['id' => $id, 'sourceType' => 'nextcloud-folder', 'targetId' => $targetId, 'sourceConfig' => ['pattern' => '*.pdf']],
			source: ['type' => 'nextcloud-folder', 'configuration' => ['ownerUid' => 'alice', 'rootPath' => '/Inbox']]
		);
	}//end watched()

	/**
	 * The service over the doubles. Contract `nextcloud-file:41` exists for sync-1.
	 *
	 * @param list<WatchedFolder>      $watched       The watched folders.
	 * @param array<string, list<int>> $listed        The file ids in each folder.
	 * @param list<int>                $alreadyQueued Files whose job is already queued.
	 * @param WatchedFolderTargetCheck|null $targets The target check, or none.
	 *
	 * @return WatchedFolderService
	 */
	private function service(array $watched, array $listed, array $alreadyQueued, ?WatchedFolderTargetCheck $targets=null): WatchedFolderService {
		$folders = $this->createMock(WatchedFolders::class);
		$folders->method('all')->willReturn($watched);
		$folders->method('listed')->willReturnCallback(
			function (WatchedFolder $folder) use ($listed): array {
				$this->listings[] = $folder->synchronizationId();
				return $listed[$folder->synchronizationId()] ?? [];
			}
		);
		$folders->method('queue')->willReturnCallback(
			function (int $fileId, string $synchronizationId) use ($alreadyQueued): bool {
				if (in_array($fileId, $alreadyQueued, true) === true) {
					return false;
				}

				$this->queued[] = $fileId . '@' . $synchronizationId;
				return true;
			}
		);

		$contracts = $this->createMock(SynchronizationContractServiceInterface::class);
		$contracts->method('findAllObjects')->willReturnCallback(
			static fn (array $filters): array => [
				['synchronizationId' => $filters['synchronizationId'], 'originId' => 'nextcloud-file:41'],
				['synchronizationId' => 'another', 'originId' => 'nextcloud-file:42'],
			]
		);

		return new WatchedFolderService(
			folders: $folders,
			contracts: $contracts,
			delivery: $this->createMock(WatchedFileDelivery::class),
			marker: $this->createMock(WatchedFileMarker::class),
			targets: $targets
		);
	}//end service()

	/**
	 * A well-formed target whose schema does not exist here stops before its folder is listed;
	 * the next synchronization still runs.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/data-infra-connectors/spec.md#scenario-opencatalogi-is-not-installed
	 */
	public function testATargetSchemaThatDoesNotExistStopsBeforeAnyFile(): void {
		$targets = $this->createMock(WatchedFolderTargetCheck::class);
		$targets->method('resolves')->willReturnCallback(
			static fn (array $target): bool => $target !== ['register' => 'opencatalogi', 'schema' => 'publication']
		);
		$watched = [$this->watched(id: 'sync-woo', targetId: 'opencatalogi/publication'), $this->watched(id: 'sync-2', targetId: 'integriq/document')];

		$result = $this->service(watched: $watched, listed: ['sync-woo' => [51, 52], 'sync-2' => [61]], alreadyQueued: [], targets: $targets)->sweep();

		$this->assertSame(expected: ['queued' => 1, 'stopped' => ['sync-woo']], actual: $result);
		$this->assertSame(expected: ['sync-2'], actual: $this->listings, message: 'the stopped synchronization was not listed');
		$this->assertSame(expected: ['61@sync-2'], actual: $this->queued, message: 'no file of the stopped synchronization was queued');
	}//end testATargetSchemaThatDoesNotExistStopsBeforeAnyFile()

	/**
	 * A contract the store returns as an entity counts as known, like an array one.
	 *
	 * @return void
	 */
	public function testAContractEntityCountsAsKnown(): void {
		$folders = $this->createMock(WatchedFolders::class);
		$folders->method('all')->willReturn([$this->watched(id: 'sync-1', targetId: 'opencatalogi/publication')]);
		$folders->method('listed')->willReturn([41, 42]);
		$folders->expects($this->once())->method('queue')->with(42, 'sync-1')->willReturn(true);

		$entity = new class implements \JsonSerializable {
			public function jsonSerialize(): array {
				return ['synchronizationId' => 'sync-1', 'originId' => 'nextcloud-file:41'];
			}
		};
		$contracts = $this->createMock(SynchronizationContractServiceInterface::class);
		$contracts->method('findAllObjects')->willReturn([$entity]);

		$service = new WatchedFolderService(
			folders: $folders,
			contracts: $contracts,
			delivery: $this->createMock(WatchedFileDelivery::class),
			marker: $this->createMock(WatchedFileMarker::class)
		);

		$this->assertSame(expected: ['queued' => 1, 'stopped' => []], actual: $service->sweep());
	}//end testAContractEntityCountsAsKnown()

	/**
	 * Ingest answers `unwatched` for an unknown synchronization and `gone` for a vanished file, writing nothing.
	 *
	 * @return void
	 */
	public function testIngestOfAnUnwatchedSyncOrAVanishedFileWritesNothing(): void {
		$watched = $this->watched(id: 'sync-1', targetId: 'opencatalogi/publication');
		$folders = $this->createMock(WatchedFolders::class);
		$folders->method('byId')->willReturnCallback(
			static fn (string $synchronizationId): ?WatchedFolder => ($synchronizationId === 'sync-1' ? $watched : null)
		);
		$folders->method('fileIn')->willReturn(null);

		$contracts = $this->createMock(SynchronizationContractServiceInterface::class);
		$contracts->method('findBySyncAndOrigin')->willReturn(null);
		$contracts->expects($this->never())->method('createFromArray');
		$delivery = $this->createMock(WatchedFileDelivery::class);
		$delivery->expects($this->never())->method('deliver');

		$service = new WatchedFolderService(
			folders: $folders,
			contracts: $contracts,
			delivery: $delivery,
			marker: $this->createMock(WatchedFileMarker::class)
		);

		$this->assertSame(expected: 'unwatched', actual: $service->ingest(synchronizationId: 'sync-x', fileId: 7));
		$this->assertSame(expected: 'gone', actual: $service->ingest(synchronizationId: 'sync-1', fileId: 7));
	}//end testIngestOfAnUnwatchedSyncOrAVanishedFileWritesNothing()
}//end class

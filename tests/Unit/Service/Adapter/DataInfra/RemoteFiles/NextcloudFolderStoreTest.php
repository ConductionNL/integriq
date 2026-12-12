<?php

/**
 * A picked-up file lands in the user's Files, never over an existing file.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Adapter\DataInfra\RemoteFiles
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-29-sources-sftp-adapter/specs/data-infra-connectors/spec.md#requirement-new-files-are-picked-up-and-archived-after-a-safe-local-write-req-sftp-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Adapter\DataInfra\RemoteFiles;

use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\NextcloudFolderStore;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteFileException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Covers NextcloudFolderStore.
 */
#[CoversClass(NextcloudFolderStore::class)]
final class NextcloudFolderStoreTest extends TestCase {

	/**
	 * A store over the given user folder.
	 *
	 * @param Folder $userFolder The user's Files root.
	 *
	 * @return NextcloudFolderStore
	 */
	private function store(Folder $userFolder): NextcloudFolderStore {
		$root = $this->createMock(originalClassName: IRootFolder::class);
		$root->method('getUserFolder')->with('pickup-user')->willReturn($userFolder);

		return new NextcloudFolderStore(rootFolder: $root, userId: 'pickup-user');

	}//end store()

	/**
	 * A missing folder is created, an existing one reused, and the file gets a free name.
	 *
	 * @return void
	 */
	public function testFoldersAreWalkedAndTheFileGetsAFreeName(): void {
		$stream = fopen('php://memory', 'r');

		$file = $this->createMock(originalClassName: File::class);
		$file->method('getPath')->willReturn('/pickup-user/files/in/partner/report (2).csv');

		$partner = $this->createMock(originalClassName: Folder::class);
		$partner->expects($this->once())->method('getNonExistingName')->with('report.csv')->willReturn('report (2).csv');
		$partner->expects($this->once())->method('newFile')->with('report (2).csv', $stream)->willReturn($file);

		$in = $this->createMock(originalClassName: Folder::class);
		$in->method('nodeExists')->with('partner')->willReturn(false);
		$in->expects($this->once())->method('newFolder')->with('partner')->willReturn($partner);

		$userFolder = $this->createMock(originalClassName: Folder::class);
		$userFolder->method('nodeExists')->with('in')->willReturn(true);
		$userFolder->method('get')->with('in')->willReturn($in);
		$userFolder->expects($this->never())->method('newFolder');

		$path = $this->store(userFolder: $userFolder)->store(folder: '/in/./partner/', name: 'report.csv', stream: $stream);

		$this->assertSame(expected: '/pickup-user/files/in/partner/report (2).csv', actual: $path);

	}//end testFoldersAreWalkedAndTheFileGetsAFreeName()

	/**
	 * A folder path climbing out with ".." is refused.
	 *
	 * @return void
	 */
	public function testAParentSegmentIsRefused(): void {
		$userFolder = $this->createMock(originalClassName: Folder::class);
		$userFolder->expects($this->never())->method('newFile');
		$userFolder->expects($this->never())->method('newFolder');

		$this->expectException(exception: RemoteFileException::class);
		$this->expectExceptionMessage(message: 'may not contain ".."');

		$this->store(userFolder: $userFolder)->store(folder: '../etc', name: 'x.csv', stream: fopen('php://memory', 'r'));

	}//end testAParentSegmentIsRefused()

	/**
	 * A segment taken by a file is refused, naming it.
	 *
	 * @return void
	 */
	public function testASegmentTakenByAFileIsRefused(): void {
		$userFolder = $this->createMock(originalClassName: Folder::class);
		$userFolder->method('nodeExists')->with('in')->willReturn(true);
		$userFolder->method('get')->with('in')->willReturn($this->createMock(originalClassName: File::class));

		$this->expectException(exception: RemoteFileException::class);
		$this->expectExceptionMessage(message: '"in" in the pickup folder is a file, not a folder.');

		$this->store(userFolder: $userFolder)->store(folder: 'in', name: 'x.csv', stream: fopen('php://memory', 'r'));

	}//end testASegmentTakenByAFileIsRefused()

}//end class

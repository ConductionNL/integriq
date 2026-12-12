<?php

/**
 * Tail unit tests for NextcloudFolderFiles.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Adapter\DataInfra\RemoteFiles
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

namespace OCA\Integriq\Tests\Unit\Service\Adapter\DataInfra\RemoteFiles;

use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\NextcloudFolderFiles;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteFileException;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemotePath;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * An empty pattern, a path naming a file, unopenable Files and a bad configuration.
 *
 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-a-folder-in-nextcloud-files-is-a-watched-source-req-sftp-003
 */
#[CoversClass(NextcloudFolderFiles::class)]
#[UsesClass(RemotePath::class)]
class NextcloudFolderFilesTail2Test extends TestCase {

	/**
	 * The adapter over a root folder.
	 *
	 * @param IRootFolder $root The root folder.
	 *
	 * @return NextcloudFolderFiles
	 */
	private function files(IRootFolder $root): NextcloudFolderFiles {
		return new NextcloudFolderFiles(rootFolder: $root, l10n: $this->createMock(originalClassName: IL10N::class));

	}//end files()

	/**
	 * A root folder whose owner's Files are the given folder.
	 *
	 * @param Folder $userFolder The owner's Files.
	 *
	 * @return IRootFolder
	 */
	private function root(Folder $userFolder): IRootFolder {
		$root = $this->createMock(originalClassName: IRootFolder::class);
		$root->method('getUserFolder')->with('alice')->willReturn($userFolder);

		return $root;

	}//end root()

	/**
	 * A file node.
	 *
	 * @param string $name The name.
	 *
	 * @return File
	 */
	private function file(string $name): File {
		$file = $this->createMock(originalClassName: File::class);
		$file->method('getName')->willReturn($name);
		$file->method('getId')->willReturn(7);
		$file->method('getMimetype')->willReturn('text/plain');
		$file->method('getSize')->willReturn(3);
		$file->method('getMTime')->willReturn(100);

		return $file;

	}//end file()

	/**
	 * An empty pattern lists every file.
	 *
	 * @return void
	 */
	public function testEmptyPatternListsEveryFile(): void {
		$userFolder = $this->createMock(originalClassName: Folder::class);
		$userFolder->method('getDirectoryListing')->willReturn([$this->file(name: 'b.xml'), $this->file(name: 'a.pdf')]);

		$listed = $this->files(root: $this->root(userFolder: $userFolder))->listFiles(
			['configuration' => ['ownerUid' => 'alice', 'rootPath' => '/']],
			'',
			''
		);

		$this->assertSame(['a.pdf', 'b.xml'], array_column($listed, 'name'));

	}//end testEmptyPatternListsEveryFile()

	/**
	 * A folder path that names a file is refused.
	 *
	 * @return void
	 */
	public function testFolderPathNamingAFileIsRefused(): void {
		$userFolder = $this->createMock(originalClassName: Folder::class);
		$userFolder->method('get')->with('in/report.pdf')->willReturn($this->file(name: 'report.pdf'));

		$this->expectException(RemoteFileException::class);
		$this->expectExceptionMessage('"/in/report.pdf" is a file, not a folder.');

		$this->files(root: $this->root(userFolder: $userFolder))->folder(
			['configuration' => ['ownerUid' => 'alice', 'rootPath' => '/in']],
			'report.pdf'
		);

	}//end testFolderPathNamingAFileIsRefused()

	/**
	 * Files that cannot be opened are reported with the owner and cause.
	 *
	 * @return void
	 */
	public function testUnopenableFilesAreReported(): void {
		$root = $this->createMock(originalClassName: IRootFolder::class);
		$root->method('getUserFolder')->willThrowException(new RuntimeException('no such user'));

		$this->expectException(RemoteFileException::class);
		$this->expectExceptionMessage('The Files of user "alice" cannot be opened: no such user');

		$this->files(root: $root)->fetch(['configuration' => ['ownerUid' => 'alice']], 'a.pdf');

	}//end testUnopenableFilesAreReported()

	/**
	 * A configuration that is not an object names no owner.
	 *
	 * @return void
	 */
	public function testNonArrayConfigurationNamesNoOwner(): void {
		$root = $this->createMock(originalClassName: IRootFolder::class);
		$root->expects($this->never())->method('getUserFolder');

		$this->expectException(RemoteFileException::class);
		$this->expectExceptionMessage('A folder source needs configuration.ownerUid');

		$this->files(root: $root)->listFiles(['configuration' => 'alice']);

	}//end testNonArrayConfigurationNamesNoOwner()
}//end class

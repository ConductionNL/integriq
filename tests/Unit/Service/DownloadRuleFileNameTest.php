<?php

/**
 * Unit tests for DownloadRuleFileName: where a download rule's file name comes from.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\DownloadRuleFileName;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\Files\File;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The object's own file list wins; the stored files are the fallback.
 */
#[CoversClass(DownloadRuleFileName::class)]
final class DownloadRuleFileNameTest extends TestCase {

	/**
	 * With no file list on the object, the one stored file names it.
	 *
	 * @return void
	 */
	public function testTheOnlyStoredFileNamesIt(): void {
		$stored = $this->createMock(File::class);
		$stored->method('getName')->willReturn('besluit.pdf');

		$this->assertSame('besluit.pdf', (new DownloadRuleFileName())->onlyFileName(object: new ObjectEntity(), found: [$stored]));
	}//end testTheOnlyStoredFileNamesIt()

	/**
	 * Two stored files and no file list name nothing.
	 *
	 * @return void
	 */
	public function testTwoStoredFilesNameNothing(): void {
		$found = [$this->createMock(File::class), $this->createMock(File::class)];

		$this->assertNull((new DownloadRuleFileName())->onlyFileName(object: new ObjectEntity(), found: $found));
	}//end testTwoStoredFilesNameNothing()

	/**
	 * The configured object path is read before the `filename` parameter.
	 *
	 * @return void
	 */
	public function testTheLookupKeepsPositionAndFilename(): void {
		$lookup = (new DownloadRuleFileName())->lookupFor(config: ['filenamePosition' => 'name'], parameters: ['filename' => 'x.pdf']);

		$this->assertSame(['position' => 'name', 'filename' => 'x.pdf'], $lookup);
		$this->assertSame('y.pdf', (new DownloadRuleFileName())->requested(object: new ObjectEntity(), lookup: ['position' => null, 'filename' => 'y.pdf']));
	}//end testTheLookupKeepsPositionAndFilename()
}//end class

<?php

/**
 * Unit tests for DownloadRuleFile: the only file found on the object is served
 * when nothing names one.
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

use OCA\Integriq\Service\DownloadRuleFile;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\FileService as ORFileService;
use OCP\Files\File;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The file name falls back to the one file the file service lists.
 */
#[CoversClass(DownloadRuleFile::class)]
final class DownloadRuleFileTest extends TestCase {

	/**
	 * Without a configured or requested name, and with no file list on the
	 * object, the single listed file's name is served.
	 *
	 * @return void
	 */
	public function testTheOnlyListedFileIsServed(): void {
		$object = new ObjectEntity();
		$listed = $this->createMock(File::class);
		$listed->method('getName')->willReturn('besluit.pdf');
		$served = $this->createMock(File::class);

		$files = $this->createMock(ORFileService::class);
		$files->method('getFiles')->willReturn([$listed]);
		$files->expects($this->once())->method('getFile')->with($object, 'besluit.pdf')->willReturn($served);

		$this->assertSame($served, (new DownloadRuleFile(files: $files))->find(object: $object, config: [], parameters: []));
	}//end testTheOnlyListedFileIsServed()
}//end class

<?php

/**
 * A member that cannot be unpacked stops the read.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Synchronization
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Synchronization;

use OCA\Integriq\Service\Synchronization\ZipArchiveMembers;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZipArchive;

/**
 * Pins the error for a member the archive lists but will not hand out.
 *
 *
 * @spec openspec/changes/archive/2026-12-05-native-data-gathering-provider/tasks.md
 */
#[CoversClass(\OCA\Integriq\Service\Synchronization\ZipArchiveMembers::class)]
class ZipArchiveMembersTail2Test extends TestCase {

	/**
	 * A password-protected member cannot be read and the error names it.
	 *
	 * @return void
	 */
	public function testAnEncryptedMemberIsReportedByName(): void {
		$path = tempnam(sys_get_temp_dir(), 'zip-tail-');
		$zip = new ZipArchive();
		$zip->open($path, ZipArchive::OVERWRITE);
		$zip->addFromString('open.json', '{"a":1}');
		$zip->addFromString('locked.json', '{"b":2}');
		if ($zip->setEncryptionName('locked.json', ZipArchive::EM_AES_256, 'secret') === false) {
			$zip->close();
			unlink($path);
			$this->markTestSkipped('libzip without AES encryption');
		}

		$zip->close();
		$bytes = (string)file_get_contents($path);
		unlink($path);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('member locked.json could not be read');

		(new ZipArchiveMembers())->read($bytes);
	}//end testAnEncryptedMemberIsReportedByName()
}//end class

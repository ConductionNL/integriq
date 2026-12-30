<?php

/**
 * Unit tests for MtlsMaterializedFiles.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Mtls
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Mtls;

use OCA\Integriq\Service\Mtls\MtlsMaterializedFiles;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Integriq\Service\Mtls\MtlsMaterializedFiles
 */
class MtlsMaterializedFilesTest extends TestCase {

	public function testListsCertificateKeyAndCaBundleForCleanup(): void {
		$files = new MtlsMaterializedFiles('/tmp/c.pem', '/tmp/k.pem', '/tmp/ca.pem');

		$this->assertSame(['/tmp/c.pem', '/tmp/k.pem', '/tmp/ca.pem'], $files->allPaths());
	}//end testListsCertificateKeyAndCaBundleForCleanup()

	public function testNoCaBundleLeavesANullEntryForTheCleanupToSkip(): void {
		$files = new MtlsMaterializedFiles('/tmp/c.pem', '/tmp/k.pem');

		$this->assertNull($files->caBundlePath);
		$this->assertSame(['/tmp/c.pem', '/tmp/k.pem', null], $files->allPaths());
	}//end testNoCaBundleLeavesANullEntryForTheCleanupToSkip()
}//end class

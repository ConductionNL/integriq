<?php

/**
 * CallService::getCertificate: which config entries are written to files, and under which name.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/http-call-engine/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\CallService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Pins the file name prefix and the list handling of the certificate writer.
 */
class CallServiceCertificateFilesTest extends TestCase
{
	/**
	 * Certificate, key and CA bundle are written under their own prefix; a list keeps its tail.
	 *
	 * @return void
	 */
	public function testEachEntryIsWrittenUnderItsOwnName(): void {
		$service = (new ReflectionClass(CallService::class))->newInstanceWithoutConstructor();
		$config  = ['cert' => ['PEM-CERT', 'secret'], 'ssl_key' => 'PEM-KEY', 'verify' => 'PEM-CA', 'timeout' => 5];

		$service->getCertificate($config);

		$this->assertStringContainsString('oc_certificate_', $config['cert'][0]);
		$this->assertSame('secret', $config['cert'][1]);
		$this->assertStringContainsString('oc_privateKey_', $config['ssl_key']);
		$this->assertStringContainsString('oc_verify_', $config['verify']);
		$this->assertSame(5, $config['timeout']);
		$this->assertSame('PEM-CERT', file_get_contents($config['cert'][0]));

		$files = [$config['cert'][0], $config['ssl_key'], $config['verify']];
		foreach ($files as $file) {
			@unlink($file);
		}
	}//end testEachEntryIsWrittenUnderItsOwnName()

	/**
	 * A list under the CA bundle key is not written, and non-string contents are left alone.
	 *
	 * @return void
	 */
	public function testAListUnderVerifyAndNonStringContentsAreLeftAlone(): void {
		$service = (new ReflectionClass(CallService::class))->newInstanceWithoutConstructor();
		$config  = ['verify' => ['a'], 'cert' => true, 'ssl_key' => null];

		$service->getCertificate($config);

		$this->assertSame(['verify' => ['a'], 'cert' => true, 'ssl_key' => null], $config);
	}//end testAListUnderVerifyAndNonStringContentsAreLeftAlone()
}//end class

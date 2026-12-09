<?php

/**
 * Unit tests for BerichtenboxSourceSettings::describe() certificate summaries.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\DigitalPost
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\DigitalPost;

use OCA\Integriq\Exception\MtlsConfigurationException;
use OCA\Integriq\Service\DigitalPost\BerichtenboxSourceSettings;
use OCA\Integriq\Service\Mtls\MtlsConfigResolver;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The certificate summary of a described source.
 */
#[CoversClass(BerichtenboxSourceSettings::class)]
class BerichtenboxSourceSettingsDescribeTest extends TestCase {

	/**
	 * A stored certificate that cannot be resolved is described as unusable, with the reason.
	 *
	 * @return void
	 */
	public function testAnUnresolvableCertificateIsDescribedUnusable(): void {
		$resolver = $this->createMock(MtlsConfigResolver::class);
		$resolver->expects($this->once())->method('resolve')
			->willThrowException(new MtlsConfigurationException(message: 'The certificate has expired.', errorCode: 'expired'));
		$settings = new BerichtenboxSourceSettings(
			$resolver,
			$this->createMock(ICrypto::class),
			$this->createMock(IL10N::class),
			$this->createMock(IAppConfig::class)
		);

		$described = $settings->describe(['slug' => 'bb', 'configuration' => ['authentication' => ['mtls' => ['encryptedCertificate' => 'x']]]]);

		$this->assertSame('bb', $described['slug']);
		$this->assertSame(['configured' => true, 'usable' => false, 'error' => 'The certificate has expired.'], $described['certificate']);
		$this->assertFalse($described['adapterToken']);
	}//end testAnUnresolvableCertificateIsDescribedUnusable()

	/**
	 * A source without an mTLS block has no certificate configured, and nothing is resolved.
	 *
	 * @return void
	 */
	public function testASourceWithoutMtlsHasNoCertificate(): void {
		$resolver = $this->createMock(MtlsConfigResolver::class);
		$resolver->expects($this->never())->method('resolve');
		$settings = new BerichtenboxSourceSettings(
			$resolver,
			$this->createMock(ICrypto::class),
			$this->createMock(IL10N::class),
			$this->createMock(IAppConfig::class)
		);

		$described = $settings->describe(['configuration' => ['authentication' => ['encryptedToken' => 't']]]);

		$this->assertSame(['configured' => false], $described['certificate']);
		$this->assertTrue($described['adapterToken']);
	}//end testASourceWithoutMtlsHasNoCertificate()
}//end class

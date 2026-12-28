<?php

/**
 * Unit tests for AppSecret: a stored secret is read, an absent one is minted
 * once, stored sensitive and then kept.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Outbound\Identity
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Outbound\Identity;

use OCA\Integriq\Outbound\Identity\AppSecret;
use OCP\IAppConfig;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for minting and keeping the secret.
 */
#[CoversClass(\OCA\Integriq\Outbound\Identity\AppSecret::class)]
class AppSecretTest extends TestCase {

	/**
	 * A secret already in app config is answered as is and nothing is minted.
	 *
	 * @return void
	 */
	public function testAStoredSecretIsReadAndNothingIsMinted(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->once())->method('getValueString')
			->with('integriq', 'opt_out_key', '')->willReturn('stored-secret');
		$appConfig->expects($this->never())->method('setValueString');
		$random = $this->createMock(ISecureRandom::class);
		$random->expects($this->never())->method('generate');

		$secret = new AppSecret(appConfig: $appConfig, random: $random, configKey: 'opt_out_key');

		$this->assertSame('stored-secret', $secret->value());
		$this->assertSame('stored-secret', $secret->value());
	}//end testAStoredSecretIsReadAndNothingIsMinted()

	/**
	 * An absent secret is minted once, stored as a sensitive value under the
	 * key, and the same secret is answered on the next read.
	 *
	 * @return void
	 */
	public function testAnAbsentSecretIsMintedOnceStoredSensitiveAndKept(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->once())->method('getValueString')->willReturn('  ');
		$appConfig->expects($this->once())->method('setValueString')
			->with('integriq', 'opt_out_key', 'minted-secret', false, true);
		$random = $this->createMock(ISecureRandom::class);
		$random->expects($this->once())->method('generate')
			->with(64, ISecureRandom::CHAR_ALPHANUMERIC)->willReturn('minted-secret');

		$secret = new AppSecret(appConfig: $appConfig, random: $random, configKey: 'opt_out_key');

		$this->assertSame('minted-secret', $secret->value());
		$this->assertSame('minted-secret', $secret->value());
	}//end testAnAbsentSecretIsMintedOnceStoredSensitiveAndKept()
}//end class

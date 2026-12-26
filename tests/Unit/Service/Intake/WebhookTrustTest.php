<?php

/**
 * What a webhook source shows about its trust settings, and what an edit keeps.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Intake
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Intake;

use OCA\Integriq\Service\Intake\WebhookProfile;
use OCA\Integriq\Service\Intake\WebhookTrust;
use OCA\Integriq\Service\WebhookSignatureServiceInterface;
use PHPUnit\Framework\TestCase;

/**
 * Tests for WebhookTrust.
 */
final class WebhookTrustTest extends TestCase {

	private function profile(): WebhookProfile {
		return new WebhookProfile(
			authorizationType: 'webhook',
			channel: 'intake',
			label: 'Intake',
			schema: 'intake',
			defaultHeader: 'X-Profile-Signature',
			defaultScheme: 'profile-scheme'
		);

	}//end profile()

	public function testDescribeFallsBackToProfileDefaultsWhenTrustIsNotAnArray(): void {
		$described = WebhookTrust::describe(profile: $this->profile(), trust: 'garbage');

		self::assertSame('profile-scheme', $described['scheme']);
		self::assertSame('X-Profile-Signature', $described['header']);
		self::assertFalse($described['secretConfigured']);
		self::assertSame(WebhookSignatureServiceInterface::DEFAULT_TOLERANCE_SECONDS, $described['toleranceSeconds']);

	}//end testDescribeFallsBackToProfileDefaultsWhenTrustIsNotAnArray()

	public function testDescribeReportsASecretOrAReferenceAsConfiguredWithoutExposingIt(): void {
		$withSecret = WebhookTrust::describe(profile: $this->profile(), trust: ['secret' => 's3cret']);
		$withRef    = WebhookTrust::describe(profile: $this->profile(), trust: ['credentialRef' => 'cred-1']);

		self::assertTrue($withSecret['secretConfigured']);
		self::assertTrue($withRef['secretConfigured']);
		self::assertArrayNotHasKey('secret', $withSecret);
		self::assertArrayNotHasKey('credentialRef', $withRef);

	}//end testDescribeReportsASecretOrAReferenceAsConfiguredWithoutExposingIt()

	public function testDescribeUsesTheStoredSchemeHeaderAndTolerance(): void {
		$described = WebhookTrust::describe(
			profile: $this->profile(),
			trust: ['scheme' => 'hmac', 'header' => 'X-Sig', 'toleranceSeconds' => '60']
		);

		self::assertSame('hmac', $described['scheme']);
		self::assertSame('X-Sig', $described['header']);
		self::assertSame(60, $described['toleranceSeconds']);

	}//end testDescribeUsesTheStoredSchemeHeaderAndTolerance()

	public function testKeptKeepsTheStoredSecretWhenTheEditLeavesItBlank(): void {
		$kept = WebhookTrust::kept(trust: ['secret' => '', 'scheme' => 'hmac'], stored: ['secret' => 'old']);

		self::assertSame('old', $kept['secret']);
		self::assertSame('hmac', $kept['scheme']);

	}//end testKeptKeepsTheStoredSecretWhenTheEditLeavesItBlank()

	public function testKeptDoesNotOverwriteANewSecret(): void {
		$kept = WebhookTrust::kept(trust: ['secret' => 'new'], stored: ['secret' => 'old']);

		self::assertSame('new', $kept['secret']);

	}//end testKeptDoesNotOverwriteANewSecret()

	public function testKeptCarriesTheStoredCredentialReferenceOnlyWhenOneExists(): void {
		$with    = WebhookTrust::kept(trust: ['secret' => 'x'], stored: ['credentialRef' => 'cred-9']);
		$without = WebhookTrust::kept(trust: ['secret' => 'x'], stored: ['credentialRef' => '']);

		self::assertSame('cred-9', $with['credentialRef']);
		self::assertArrayNotHasKey('credentialRef', $without);

	}//end testKeptCarriesTheStoredCredentialReferenceOnlyWhenOneExists()
}//end class

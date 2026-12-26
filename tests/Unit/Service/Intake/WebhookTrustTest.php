<?php

/**
 * Unit tests for WebhookTrust
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\Intake
 *
 * @author    Conduction B.V. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Intake;

use OCA\Integriq\Service\Intake\WebhookProfile;
use OCA\Integriq\Service\Intake\WebhookTrust;
use PHPUnit\Framework\TestCase;

/**
 * Describing the stored trust of a webhook source and keeping its secret on save.
 */
class WebhookTrustTest extends TestCase {

	private function profile(): WebhookProfile {
		return new WebhookProfile(authorizationType: 'hmac', channel: 'intake', label: 'Intake', schema: 'intake', defaultHeader: 'X-Sig', defaultScheme: 'github');
	}

	public function testMissingTrustFallsBackToTheProfileDefaults(): void {
		$described = WebhookTrust::describe($this->profile(), null);

		$this->assertSame('github', $described['scheme']);
		$this->assertSame('X-Sig', $described['header']);
		$this->assertFalse($described['secretConfigured']);
		$this->assertSame(300, $described['toleranceSeconds']);
	}

	public function testStoredValuesWinAndASecretOrCredentialRefCountsAsConfigured(): void {
		$withSecret = WebhookTrust::describe($this->profile(), ['scheme' => 'stripe', 'header' => 'Stripe-Signature', 'secret' => 's3', 'toleranceSeconds' => '60']);
		$this->assertSame('stripe', $withSecret['scheme']);
		$this->assertSame('Stripe-Signature', $withSecret['header']);
		$this->assertTrue($withSecret['secretConfigured']);
		$this->assertSame(60, $withSecret['toleranceSeconds']);

		$withRef = WebhookTrust::describe($this->profile(), ['credentialRef' => 'cred-1']);
		$this->assertTrue($withRef['secretConfigured']);
	}

	public function testDescribeNeverReturnsTheSecretItself(): void {
		$described = WebhookTrust::describe($this->profile(), ['secret' => 'top-secret']);

		$this->assertStringNotContainsString('top-secret', json_encode($described));
	}

	public function testAnEmptySecretOnSaveKeepsTheStoredOne(): void {
		$kept = WebhookTrust::kept(['secret' => '', 'scheme' => 'github'], ['secret' => 'stored']);

		$this->assertSame('stored', $kept['secret']);
		$this->assertSame('github', $kept['scheme']);
	}

	public function testANewSecretReplacesTheStoredOne(): void {
		$kept = WebhookTrust::kept(['secret' => 'fresh'], ['secret' => 'stored']);

		$this->assertSame('fresh', $kept['secret']);
	}

	public function testAStoredCredentialRefIsAlwaysKept(): void {
		$kept = WebhookTrust::kept(['secret' => 'fresh'], ['credentialRef' => 'cred-1']);

		$this->assertSame('cred-1', $kept['credentialRef']);
	}
}

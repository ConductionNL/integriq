<?php

/**
 * Unit tests for UserApiOriginPolicy.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\UserApiOriginPolicy;
use OCA\Integriq\Tests\Support\FunctionShadow;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Only an allow-listed Origin is granted.
 */
#[CoversClass(UserApiOriginPolicy::class)]
final class UserApiOriginPolicyTest extends TestCase {

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * The policy over this allow-list setting.
	 *
	 * @param string $allowed The `user_api_allowed_origins` value.
	 *
	 * @return UserApiOriginPolicy
	 */
	private function policy(string $allowed): UserApiOriginPolicy {
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->with('integriq', 'user_api_allowed_origins', '')->willReturn($allowed);
		return new UserApiOriginPolicy($config);
	}//end policy()

	/**
	 * A listed origin is granted, case-insensitively and without its trailing slash; others are not.
	 *
	 * @return void
	 */
	public function testOnlyAListedOriginIsGranted(): void {
		$policy = $this->policy(allowed: "https://a.example/, https://B.example\nhttps://c.example:8443");

		$this->assertSame('https://a.example', $policy->grantFor(origin: ' https://a.example '));
		$this->assertSame('https://b.example', $policy->grantFor(origin: 'https://b.example'));
		$this->assertSame('https://c.example:8443', $policy->grantFor(origin: 'https://c.example:8443'));
		$this->assertNull($policy->grantFor(origin: 'https://evil.example'));
		$this->assertNull($policy->grantFor(origin: '   '));
		$this->assertNull($this->policy(allowed: '')->grantFor(origin: 'https://a.example'));
	}//end testOnlyAListedOriginIsGranted()

	/**
	 * An allow-list that cannot be split grants nothing.
	 *
	 * @return void
	 */
	public function testAnUnsplittableAllowListGrantsNothing(): void {
		$policy = $this->policy(allowed: 'https://a.example');
		$this->assertSame('https://a.example', $policy->grantFor(origin: 'https://a.example'));
		FunctionShadow::override('preg_split', static fn (): bool => false);

		$this->assertNull($policy->grantFor(origin: 'https://a.example'));
	}//end testAnUnsplittableAllowListGrantsNothing()
}//end class

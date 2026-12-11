<?php

/**
 * Tail unit tests for EgressGuard: the real resolver path.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Security
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-20-events-async-api-products/design.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Security;

use OCA\Integriq\Exception\EgressRefusedException;
use OCA\Integriq\Service\Security\EgressGuard;
use OCA\Integriq\Tests\Support\FunctionShadow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Exercises the unstubbed resolver: `localhost` resolves through the hosts
 * file, so no network is needed.
 *
 * @spec openspec/changes/archive/2026-11-20-events-async-api-products/design.md
 */
#[CoversClass(EgressGuard::class)]
class EgressGuardTail2Test extends TestCase {

	/**
	 * A name whose A record is loopback is refused by the real resolver.
	 *
	 * @return void
	 */
	public function testLocalhostResolvedThroughHostsFileIsRefused(): void {
		if (gethostbynamel('localhost') === false) {
			$this->markTestSkipped('localhost does not resolve here.');
		}

		$this->expectException(EgressRefusedException::class);
		$this->expectExceptionMessage('"localhost" resolves to a loopback, private or reserved address');

		(new EgressGuard())->assertAllowed('https://localhost/hook');

	}//end testLocalhostResolvedThroughHostsFileIsRefused()

	/**
	 * A name that resolves to nothing is not refused here.
	 *
	 * @return void
	 */
	public function testUnresolvableNameIsNotRefused(): void {
		(new EgressGuard())->assertAllowed('https://no-such-host.invalid/hook');
		$this->addToAssertionCount(1);

	}//end testUnresolvableNameIsNotRefused()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * An address inet_pton() cannot pack falls in no refused range.
	 *
	 * @return void
	 */
	public function testAnAddressThatCannotBePackedFallsInNoRefusedRange(): void {
		$refused = false;
		try {
			(new EgressGuard())->assertAllowed('https://127.0.0.1/hook');
		} catch (EgressRefusedException) {
			$refused = true;
		}

		$this->assertTrue($refused, 'a loopback literal is refused when it can be packed');

		FunctionShadow::override('inet_pton', static fn (): bool => false);
		(new EgressGuard())->assertAllowed('https://127.0.0.1/hook');
		$this->addToAssertionCount(1);
	}//end testAnAddressThatCannotBePackedFallsInNoRefusedRange()

	/**
	 * A name whose AAAA record is the IPv6 loopback is refused.
	 *
	 * @return void
	 */
	public function testANameWithALoopbackAaaaRecordIsRefused(): void {
		FunctionShadow::override(
			'dns_get_record',
			static fn (array $args): array => [['type' => 'AAAA'], ['type' => 'AAAA', 'ipv6' => '::1']]
		);

		$this->expectException(EgressRefusedException::class);
		$this->expectExceptionMessage('"no-such-host.invalid" resolves to a loopback, private or reserved address');

		(new EgressGuard())->assertAllowed('https://no-such-host.invalid/hook');
	}//end testANameWithALoopbackAaaaRecordIsRefused()

	/**
	 * A failed AAAA lookup adds no addresses; the name is not refused on that account.
	 *
	 * @return void
	 */
	public function testAFailedAaaaLookupAddsNoAddresses(): void {
		$asked = 0;
		FunctionShadow::override('dns_get_record', static function () use (&$asked): bool {
			$asked++;
			return false;
		});

		(new EgressGuard())->assertAllowed('https://no-such-host.invalid/hook');

		$this->assertSame(1, $asked);
	}//end testAFailedAaaaLookupAddsNoAddresses()
}//end class

<?php

/**
 * Integriq: matching a client IP against an allowlist of addresses and CIDR ranges.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Scope;

use OCA\Integriq\Service\Scope\IpMatcher;
use OCA\Integriq\Tests\Support\FunctionShadow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for IpMatcher.
 */
#[CoversClass(\OCA\Integriq\Service\Scope\IpMatcher::class)]
final class IpMatcherTest extends TestCase {

	/**
	 * A client that is not an IP address matches nothing.
	 *
	 * @return void
	 */
	public function testAnInvalidClientMatchesNothing(): void {
		$this->assertNull((new IpMatcher())->pack('not-an-ip'));
		$this->assertFalse((new IpMatcher())->matchesAny('not-an-ip', ['not-an-ip', '0.0.0.0/0']));
	}//end testAnInvalidClientMatchesNothing()

	/**
	 * Exact entries compare the packed form; blanks and non-strings are skipped.
	 *
	 * @return void
	 */
	public function testExactEntriesCompareThePackedAddress(): void {
		$matcher = new IpMatcher();

		$this->assertTrue($matcher->matchesAny('2001:db8::1', [42, '  ', '2001:0db8:0:0:0:0:0:1']));
		$this->assertFalse($matcher->matchesAny('10.0.0.1', ['10.0.0.2', 'bogus']));
	}//end testExactEntriesCompareThePackedAddress()

	/**
	 * A CIDR with an odd prefix length masks the partial byte.
	 *
	 * @return void
	 */
	public function testAPartialBytePrefixIsMasked(): void {
		$matcher = new IpMatcher();

		$this->assertTrue($matcher->matchesAny('192.168.1.100', ['192.168.1.0/25']));
		$this->assertFalse($matcher->matchesAny('192.168.1.200', ['192.168.1.0/25']));
		$this->assertTrue($matcher->matchesAny('192.168.1.200', ['192.168.1.128/25']));
		$this->assertTrue($matcher->matchesAny('10.1.2.3', ['10.0.0.0/8']));
	}//end testAPartialBytePrefixIsMasked()

	/**
	 * Malformed ranges, out-of-range prefixes and the other IP family never match.
	 *
	 * @return void
	 */
	public function testMalformedRangesNeverMatch(): void {
		$matcher = new IpMatcher();

		$this->assertFalse($matcher->matchesAny('10.0.0.1', ['bogus/8']));
		$this->assertFalse($matcher->matchesAny('10.0.0.1', ['10.0.0.0/abc']));
		$this->assertFalse($matcher->matchesAny('10.0.0.1', ['10.0.0.0/33']));
		$this->assertFalse($matcher->matchesAny('10.0.0.1', ['::/0']));
	}//end testMalformedRangesNeverMatch()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * An address inet_pton() cannot pack is no address and matches nothing.
	 *
	 * @return void
	 */
	public function testAnAddressThatCannotBePackedMatchesNothing(): void {
		$matcher = new IpMatcher();
		$this->assertNotNull($matcher->pack('10.0.0.1'));

		FunctionShadow::override('inet_pton', static fn (): bool => false);

		$this->assertNull($matcher->pack('10.0.0.1'));
		$this->assertFalse($matcher->matchesAny('10.0.0.1', ['10.0.0.1', '10.0.0.0/8']));
	}//end testAnAddressThatCannotBePackedMatchesNothing()
}//end class

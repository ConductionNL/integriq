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
use PHPUnit\Framework\TestCase;

/**
 * Tests for IpMatcher.
 *
 * @covers \OCA\Integriq\Service\Scope\IpMatcher
 */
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
}//end class

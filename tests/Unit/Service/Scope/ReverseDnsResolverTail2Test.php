<?php

/**
 * Tail coverage tests for ReverseDnsResolver.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Scope
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Scope;

use OCA\Integriq\Service\Scope\IpMatcher;
use OCA\Integriq\Service\Scope\ReverseDnsResolver;
use OCA\Integriq\Tests\Support\FunctionShadow;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The real reverse lookup answers a hostname for a valid address.
 */
#[CoversClass(ReverseDnsResolver::class)]
#[UsesClass(IpMatcher::class)]
final class ReverseDnsResolverTail2Test extends TestCase {

	/**
	 * A valid loopback address reverse-resolves offline (via the hosts file, or
	 * to the address itself when it has no PTR) to a non-empty string, never null.
	 *
	 * @return void
	 */
	public function testRealReverseLookupAnswersAStringForAValidAddress(): void {
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->willReturn($this->createMock(ICache::class));
		$resolver = new ReverseDnsResolver($factory, new IpMatcher());

		$hostname = (new ReflectionMethod(ReverseDnsResolver::class, 'reverseLookup'))->invoke($resolver, '127.0.0.1');

		$this->assertIsString($hostname);
		$this->assertNotSame('', $hostname);
	}//end testRealReverseLookupAnswersAStringForAValidAddress()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * The forward lookup adds every AAAA record that carries an IPv6 address.
	 *
	 * @return void
	 */
	public function testForwardLookupAddsTheIpv6AddressesOfTheAaaaRecords(): void {
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->willReturn($this->createMock(ICache::class));
		$resolver = new ReverseDnsResolver($factory, new IpMatcher());
		FunctionShadow::override(
			'dns_get_record',
			static fn (array $args): array => [['type' => 'AAAA', 'ipv6' => '2001:db8::1'], ['type' => 'AAAA'], ['ipv6' => '2001:db8::2']]
		);

		$addresses = (new ReflectionMethod(ReverseDnsResolver::class, 'forwardLookup'))->invoke($resolver, 'no-such-host.invalid');

		$this->assertSame(['2001:db8::1', '2001:db8::2'], $addresses);
	}//end testForwardLookupAddsTheIpv6AddressesOfTheAaaaRecords()
}//end class

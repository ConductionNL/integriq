<?php

/**
 * Unit tests for ReverseDnsResolver: forward-confirmed reverse DNS. A client
 * IP's PTR hostname counts only when it resolves back to that same IP; the
 * answer is cached, and a cached answer is served without any lookup. The DNS
 * lookups themselves are replaced by an in-test subclass; only their offline
 * failure paths run for real.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Scope
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Scope;

use OCA\Integriq\Service\Scope\IpMatcher;
use OCA\Integriq\Service\Scope\ReverseDnsResolver;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Forward-confirmed reverse DNS.
 */
#[CoversClass(ReverseDnsResolver::class)]
#[UsesClass(IpMatcher::class)]
final class ReverseDnsResolverTest extends TestCase {

	/**
	 * What the fake cache holds.
	 *
	 * @var array<string, mixed>
	 */
	private array $store = [];

	/**
	 * The ttl each set used.
	 *
	 * @var array<string, int>
	 */
	private array $ttls = [];

	/**
	 * Reset state.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->store = [];
		$this->ttls = [];
	}//end setUp()

	/**
	 * A cache factory whose distributed cache is backed by `$this->store`.
	 *
	 * @return ICacheFactory
	 */
	private function cacheFactory(): ICacheFactory {
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(fn (string $key): mixed => ($this->store[$key] ?? null));
		$cache->method('set')->willReturnCallback(
			function (string $key, mixed $value, int $ttl = 0): bool {
				$this->store[$key] = $value;
				$this->ttls[$key] = $ttl;
				return true;
			}
		);
		$factory = $this->createMock(ICacheFactory::class);
		$factory->expects($this->once())->method('createDistributed')->with('integriq.consumerscope')->willReturn($cache);

		return $factory;
	}//end cacheFactory()

	/**
	 * A resolver whose lookups answer from the given tables, recording each call.
	 *
	 * @param array<string, string|null>        $ptr     Reverse answers by address.
	 * @param array<string, array<int, string>> $forward Forward answers by hostname.
	 * @param array<int, string>                $calls   Receives each lookup made.
	 *
	 * @return ReverseDnsResolver
	 */
	private function resolver(array $ptr, array $forward, array &$calls): ReverseDnsResolver {
		return new class ($this->cacheFactory(), new IpMatcher(), $ptr, $forward, $calls) extends ReverseDnsResolver {

			/**
			 * Build it.
			 *
			 * @param ICacheFactory                     $factory The cache factory.
			 * @param IpMatcher                         $matcher The IP matcher.
			 * @param array<string, string|null>        $ptr     Reverse answers.
			 * @param array<string, array<int, string>> $forward Forward answers.
			 * @param array<int, string>                $calls   Lookup log.
			 */
			public function __construct(ICacheFactory $factory, IpMatcher $matcher, private array $ptr, private array $forward, private array &$calls) {
				parent::__construct($factory, $matcher);
			}//end __construct()

			/**
			 * Reverse lookup from the table.
			 *
			 * @param string $address The address.
			 *
			 * @return string|null
			 */
			protected function reverseLookup(string $address): ?string {
				$this->calls[] = 'ptr:' . $address;
				return ($this->ptr[$address] ?? null);
			}//end reverseLookup()

			/**
			 * Forward lookup from the table.
			 *
			 * @param string $hostname The hostname.
			 *
			 * @return array<int, string>
			 */
			protected function forwardLookup(string $hostname): array {
				$this->calls[] = 'fwd:' . $hostname;
				return ($this->forward[$hostname] ?? []);
			}//end forwardLookup()
		};
	}//end resolver()

	/**
	 * A PTR name that resolves back to the client IP is confirmed, lower-cased and without the trailing dot, and cached for 300s.
	 *
	 * @return void
	 */
	public function testForwardConfirmedHostnameIsReturnedAndCached(): void {
		$calls = [];
		$resolver = $this->resolver(
			['192.0.2.10' => 'Gateway.Example.NL.'],
			['gateway.example.nl' => ['192.0.2.99', '192.0.2.10', '192.0.2.10']],
			$calls
		);

		$this->assertSame(['gateway.example.nl'], $resolver->confirmedHostnames('192.0.2.10'));
		$this->assertSame(['ptr:192.0.2.10', 'fwd:gateway.example.nl'], $calls);
		$key = 'fcrdns_' . md5('192.0.2.10');
		$this->assertSame(['gateway.example.nl'], $this->store[$key]);
		$this->assertSame(300, $this->ttls[$key]);
	}//end testForwardConfirmedHostnameIsReturnedAndCached()

	/**
	 * IPv6 addresses compare in packed form, so a differently written address still confirms.
	 *
	 * @return void
	 */
	public function testIpv6ConfirmsAcrossNotations(): void {
		$calls = [];
		$resolver = $this->resolver(['2001:db8::1' => 'v6.example.nl'], ['v6.example.nl' => ['2001:0db8:0000:0000:0000:0000:0000:0001']], $calls);

		$this->assertSame(['v6.example.nl'], $resolver->confirmedHostnames('2001:db8::1'));
	}//end testIpv6ConfirmsAcrossNotations()

	/**
	 * A PTR name that does not resolve back to the client IP is not confirmed (the answer, empty, is still cached).
	 *
	 * @return void
	 */
	public function testSpoofedPtrIsNotConfirmed(): void {
		$calls = [];
		$resolver = $this->resolver(['192.0.2.10' => 'trusted.example.nl'], ['trusted.example.nl' => ['198.51.100.1']], $calls);

		$this->assertSame([], $resolver->confirmedHostnames('192.0.2.10'));
		$this->assertSame([], $this->store['fcrdns_' . md5('192.0.2.10')]);
	}//end testSpoofedPtrIsNotConfirmed()

	/**
	 * No PTR record, or a PTR equal to the IP itself, means no forward lookup and no hostname.
	 *
	 * @return void
	 */
	public function testNoPtrOrPtrEqualToIpSkipsForwardLookup(): void {
		$calls = [];
		$resolver = $this->resolver(['192.0.2.11' => '192.0.2.11'], [], $calls);

		$this->assertSame([], $resolver->confirmedHostnames('192.0.2.10'));
		$this->assertSame([], $resolver->confirmedHostnames('192.0.2.11'));
		$this->assertSame(['ptr:192.0.2.10', 'ptr:192.0.2.11'], $calls);
	}//end testNoPtrOrPtrEqualToIpSkipsForwardLookup()

	/**
	 * An unparseable client IP never confirms, even if the forward answer is the same string.
	 *
	 * @return void
	 */
	public function testUnpackableClientNeverConfirms(): void {
		$calls = [];
		$resolver = $this->resolver(['garbage' => 'host.example.nl'], ['host.example.nl' => ['garbage', 'also-garbage']], $calls);

		$this->assertSame([], $resolver->confirmedHostnames('garbage'));
	}//end testUnpackableClientNeverConfirms()

	/**
	 * A cached answer is served without any lookup.
	 *
	 * @return void
	 */
	public function testCachedAnswerSkipsLookups(): void {
		$calls = [];
		$resolver = $this->resolver([], [], $calls);
		$this->store['fcrdns_' . md5('192.0.2.10')] = ['cached.example.nl'];

		$this->assertSame(['cached.example.nl'], $resolver->confirmedHostnames('192.0.2.10'));
		$this->assertSame([], $calls);
	}//end testCachedAnswerSkipsLookups()

	/**
	 * The real lookups fail closed, offline, on input no resolver accepts: an
	 * address that is not an IP has no PTR, and an over-long name has no records.
	 *
	 * @return void
	 */
	public function testRealLookupsFailClosedOnInvalidInput(): void {
		$resolver = new ReverseDnsResolver($this->cacheFactory(), new IpMatcher());

		$this->assertSame([], $resolver->confirmedHostnames('not-an-ip'));

		$forward = new \ReflectionMethod(ReverseDnsResolver::class, 'forwardLookup');
		$this->assertSame([], $forward->invoke($resolver, str_repeat('a', 300)));
	}//end testRealLookupsFailClosedOnInvalidInput()
}//end class

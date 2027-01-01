<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\PropertySource;

use OCA\Integriq\PropertySource\PropertyLookup;
use OCA\Integriq\PropertySource\ResolvedValue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * PropertyLookup carries one property read: which provider and identifier, when, and what a cache already held.
 */
#[CoversClass(\OCA\Integriq\PropertySource\PropertyLookup::class)]
final class PropertyLookupTest extends TestCase {

	/**
	 * A new lookup names its provider and identifier, and has no time and no cached value yet.
	 *
	 * @return void
	 */
	public function testANewLookupNamesWhatToReadAndHasNothingCached(): void {
		$lookup = new PropertyLookup(providerId: 'kvk', identifier: '12345678');

		$this->assertSame('kvk', $lookup->providerId);
		$this->assertSame('12345678', $lookup->identifier);
		$this->assertSame(0, $lookup->now);
		$this->assertNull($lookup->cached);
	}//end testANewLookupNamesWhatToReadAndHasNothingCached()

	/**
	 * The resolver sets the time and the cache entry on the lookup, and both are read back as set.
	 *
	 * @return void
	 */
	public function testTheTimeAndTheCachedValueAreReadBackAsSet(): void {
		$lookup = new PropertyLookup(providerId: 'kvk', identifier: '12345678');
		$cached = ResolvedValue::fromSource(value: ['name' => 'Acme'], providerId: 'kvk', identifier: '12345678', readAt: 1000);

		$lookup->now    = 1060;
		$lookup->cached = $cached;

		$this->assertSame(1060, $lookup->now);
		$this->assertSame($cached, $lookup->cached);
	}//end testTheTimeAndTheCachedValueAreReadBackAsSet()

	/**
	 * The provider and identifier cannot change once the lookup has started.
	 *
	 * @return void
	 */
	public function testTheProviderAndIdentifierAreReadOnly(): void {
		$this->assertTrue((new ReflectionProperty(PropertyLookup::class, 'providerId'))->isReadOnly());
		$this->assertTrue((new ReflectionProperty(PropertyLookup::class, 'identifier'))->isReadOnly());
	}//end testTheProviderAndIdentifierAreReadOnly()
}//end class

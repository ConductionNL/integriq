<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\PropertySource;

use OCA\Integriq\PropertySource\ResolvedValue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * ResolvedValue carries a value together with the provenance of how it was served.
 */
#[CoversClass(\OCA\Integriq\PropertySource\ResolvedValue::class)]
final class ResolvedValueTest extends TestCase {

	/**
	 * A value read from the source carries source provenance and is live.
	 *
	 * @return void
	 */
	public function testFromSourceIsLiveWithSourceProvenance(): void {
		$value = ResolvedValue::fromSource(['name' => 'Acme'], 'kvk', '123', 1000);

		$this->assertSame(['name' => 'Acme'], $value->getValue());
		$this->assertSame('kvk', $value->getProviderId());
		$this->assertSame('123', $value->getSourceIdentifier());
		$this->assertSame(1000, $value->getReadAt());
		$this->assertSame(ResolvedValue::ORIGIN_SOURCE, $value->getOrigin());
		$this->assertNull($value->getCacheAgeSeconds());
		$this->assertFalse($value->isUnreachable());
		$this->assertTrue($value->isLive());
	}//end testFromSourceIsLiveWithSourceProvenance()

	/**
	 * A cached value keeps the original read and reports its age, and is not live.
	 *
	 * @return void
	 */
	public function testFromCacheKeepsTheReadAndReportsItsAge(): void {
		$read  = ResolvedValue::fromSource(['name' => 'Acme'], 'kvk', '123', 1000);
		$value = ResolvedValue::fromCache($read, 90);

		$this->assertSame(['name' => 'Acme'], $value->getValue());
		$this->assertSame('kvk', $value->getProviderId());
		$this->assertSame('123', $value->getSourceIdentifier());
		$this->assertSame(1000, $value->getReadAt());
		$this->assertSame(ResolvedValue::ORIGIN_CACHE, $value->getOrigin());
		$this->assertSame(90, $value->getCacheAgeSeconds());
		$this->assertFalse($value->isUnreachable());
		$this->assertFalse($value->isLive());
	}//end testFromCacheKeepsTheReadAndReportsItsAge()

	/**
	 * A cached value served while the source is down is marked unreachable and is not live.
	 *
	 * @return void
	 */
	public function testFromCacheWhileUnreachableMarksTheSourceDown(): void {
		$read  = ResolvedValue::fromSource(['n' => 1], 'kvk', '123', 1000);
		$value = ResolvedValue::fromCacheWhileUnreachable($read, 600);

		$this->assertSame(ResolvedValue::ORIGIN_CACHE, $value->getOrigin());
		$this->assertSame(600, $value->getCacheAgeSeconds());
		$this->assertTrue($value->isUnreachable());
		$this->assertFalse($value->isLive());
		$this->assertSame(['n' => 1], $value->getValue());
	}//end testFromCacheWhileUnreachableMarksTheSourceDown()

	/**
	 * A typed value has manual origin, no provider and no read time, and is not live.
	 *
	 * @return void
	 */
	public function testManualCarriesNoProvider(): void {
		$value = ResolvedValue::manual(['name' => 'Typed']);

		$this->assertSame(['name' => 'Typed'], $value->getValue());
		$this->assertNull($value->getProviderId());
		$this->assertNull($value->getSourceIdentifier());
		$this->assertNull($value->getReadAt());
		$this->assertSame(ResolvedValue::ORIGIN_MANUAL, $value->getOrigin());
		$this->assertFalse($value->isLive());
	}//end testManualCarriesNoProvider()

	/**
	 * An unreachable read has no value, names what was asked for, and is not live.
	 *
	 * @return void
	 */
	public function testUnreachableHasNoValueAndIsNotLive(): void {
		$value = ResolvedValue::unreachable('kvk', '123');

		$this->assertNull($value->getValue());
		$this->assertSame('kvk', $value->getProviderId());
		$this->assertSame('123', $value->getSourceIdentifier());
		$this->assertNull($value->getReadAt());
		$this->assertSame(ResolvedValue::ORIGIN_SOURCE, $value->getOrigin());
		$this->assertTrue($value->isUnreachable());
		$this->assertFalse($value->isLive());
	}//end testUnreachableHasNoValueAndIsNotLive()

	/**
	 * A source value that is null is not live even though it is not unreachable.
	 *
	 * @return void
	 */
	public function testASourceValueOfNullIsNotLive(): void {
		$value = new ResolvedValue(null, 'kvk', '123', 1000, ResolvedValue::ORIGIN_SOURCE);

		$this->assertFalse($value->isUnreachable());
		$this->assertFalse($value->isLive());
	}//end testASourceValueOfNullIsNotLive()

	/**
	 * The serialised form nests the value and its provenance, including the live flag.
	 *
	 * @return void
	 */
	public function testToArrayCarriesTheProvenanceBlock(): void {
		$read = ResolvedValue::fromSource(['name' => 'Acme'], 'kvk', '123', 1000);

		$this->assertSame(
			[
				'value'      => ['name' => 'Acme'],
				'provenance' => [
					'origin'           => 'source',
					'provider'         => 'kvk',
					'sourceIdentifier' => '123',
					'readAt'           => 1000,
					'cacheAgeSeconds'  => null,
					'unreachable'      => false,
					'live'             => true,
				],
			],
			$read->toArray()
		);

		$cached = ResolvedValue::fromCache($read, 5)->toArray();
		$this->assertSame('cache', $cached['provenance']['origin']);
		$this->assertSame(5, $cached['provenance']['cacheAgeSeconds']);
		$this->assertFalse($cached['provenance']['live']);
	}//end testToArrayCarriesTheProvenanceBlock()
}//end class

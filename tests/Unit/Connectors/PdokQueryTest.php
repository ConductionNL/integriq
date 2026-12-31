<?php

/**
 * Tests for PdokQuery, one call the PDOK connector makes.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Connectors
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Connectors;

use Error;
use OCA\Integriq\Connectors\PdokQuery;
use PHPUnit\Framework\TestCase;

/**
 * A query keeps the endpoint, parameters, cache lifetime and write-through flag it was given, and cannot be changed.
 *
 * @spec openspec/specs/pdok-adapter/spec.md#requirement-caching-with-per-endpoint-ttls
 */
final class PdokQueryTest extends TestCase {
	/**
	 * A suggest query is cached briefly and not written through.
	 *
	 * @return void
	 */
	public function testKeepsWhatItWasGiven(): void {
		$query = new PdokQuery(endpoint: 'suggest', params: ['q' => 'Damrak 1', 'rows' => 10], ttl: 300, writeThrough: false);

		self::assertSame(expected: 'suggest', actual: $query->endpoint);
		self::assertSame(expected: ['q' => 'Damrak 1', 'rows' => 10], actual: $query->params);
		self::assertSame(expected: 300, actual: $query->ttl);
		self::assertFalse(condition: $query->writeThrough);
	}//end testKeepsWhatItWasGiven()

	/**
	 * A lookup query is written through, with its own parameters.
	 *
	 * @return void
	 */
	public function testALookupIsWrittenThrough(): void {
		$query = new PdokQuery(endpoint: 'lookup', params: ['id' => 'adr-1'], ttl: 86400, writeThrough: true);

		self::assertSame(expected: 'lookup', actual: $query->endpoint);
		self::assertSame(expected: ['id' => 'adr-1'], actual: $query->params);
		self::assertSame(expected: 86400, actual: $query->ttl);
		self::assertTrue(condition: $query->writeThrough);
	}//end testALookupIsWrittenThrough()

	/**
	 * A built query cannot be changed afterwards, so the cache key and the call agree.
	 *
	 * @return void
	 */
	public function testCannotBeChanged(): void {
		$query = new PdokQuery(endpoint: 'free', params: [], ttl: 300, writeThrough: false);

		$this->expectException(exception: Error::class);
		$query->ttl = 0;
	}//end testCannotBeChanged()
}//end class

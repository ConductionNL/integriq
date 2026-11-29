<?php

/**
 * Tests for NarrowedObjectReads.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Objecten
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Objecten;

use OCA\Integriq\Service\Objecten\NarrowedObjectReads;
use PHPUnit\Framework\TestCase;

/**
 * The narrowed reads are absent unless given.
 *
 * @spec openspec/changes/objecten-api-facade/specs/objecten-api-facade/spec.md
 */
class NarrowedObjectReadsTest extends TestCase {

	/**
	 * Without reads, both are absent.
	 *
	 * @return void
	 */
	public function testWithoutReadsBothAreAbsent(): void {
		$reads = new NarrowedObjectReads();

		$this->assertNull(actual: $reads->page);
		$this->assertNull(actual: $reads->id);
	}//end testWithoutReadsBothAreAbsent()

	/**
	 * The reads given are the reads held.
	 *
	 * @return void
	 */
	public function testTheReadsGivenAreHeld(): void {
		$page = static fn (): array => ['objects' => [], 'total' => 0];
		$id = static fn (): array => [];

		$reads = new NarrowedObjectReads(page: $page, id: $id);

		$this->assertSame(expected: $page, actual: $reads->page);
		$this->assertSame(expected: $id, actual: $reads->id);
	}//end testTheReadsGivenAreHeld()
}//end class

<?php

/**
 * Unit tests for OwnershipState.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Ownership
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Ownership;

use OCA\Integriq\Service\Ownership\OwnershipState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The ownership value object answers what it was built with.
 */
#[CoversClass(OwnershipState::class)]
final class OwnershipStateTest extends TestCase {

	/**
	 * A source-owned state exposes its origin and absence.
	 *
	 * @return void
	 */
	public function testSourceOwnedStateExposesOriginAndAbsence(): void {
		$state = new OwnershipState(
			mode: OwnershipState::MODE_SOURCE,
			source: 'brp',
			originId: 'p-42',
			lastSeenUnknown: true,
			absentAtSource: true,
			synchronizationId: 'sync-1',
			synchronizationName: 'BRP personen',
		);

		$this->assertSame('p-42', $state->getOriginId());
		$this->assertTrue($state->isAbsentAtSource());
		$this->assertSame('sync-1', $state->getSynchronizationId());
		$this->assertSame('BRP personen', $state->getSynchronizationName());
		$array = $state->toArray();
		$this->assertSame('unknown', $array['lastSeen']);
		$this->assertSame('p-42', $array['originId']);
		$this->assertTrue($array['absentAtSource']);
	}//end testSourceOwnedStateExposesOriginAndAbsence()

	/**
	 * A local state has no origin and is never absent at a source.
	 *
	 * @return void
	 */
	public function testLocalStateHasNoOrigin(): void {
		$state = OwnershipState::local();

		$this->assertNull($state->getOriginId());
		$this->assertFalse($state->isAbsentAtSource());
		$this->assertSame('known', $state->toArray()['lastSeen']);
	}//end testLocalStateHasNoOrigin()
}//end class

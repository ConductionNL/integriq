<?php

/**
 * MappingOwnership's field checks on malformed input.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-12-connectors-service-desk-templates/specs/service-desk-connectors/spec.md#requirement-every-mapped-field-has-an-owner-and-an-update-never-overwrites-the-other-sides-fields-req-sdc-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\MappingOwnership;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * An unreadable ownership map leaves every field unowned; empty values are recognised.
 */
#[CoversClass(MappingOwnership::class)]
final class MappingOwnershipTest extends TestCase {

	/**
	 * Ownership that is not a map owns nothing, so every mapped field is named.
	 *
	 * @return void
	 */
	public function testOwnershipThatIsNotAMapLeavesEveryFieldUnowned(): void {
		$this->assertSame(
			['subject', 'status'],
			MappingOwnership::unownedFields(definition: ['mapping' => ['subject' => '{{ a }}', 'status' => '{{ b }}'], 'ownership' => 'source'])
		);
	}//end testOwnershipThatIsNotAMapLeavesEveryFieldUnowned()

	/**
	 * Null, an empty list, false and a blank string are empty; anything else is not.
	 *
	 * @return void
	 */
	public function testWhatCountsAsEmpty(): void {
		$this->assertTrue(MappingOwnership::isEmpty(value: null));
		$this->assertTrue(MappingOwnership::isEmpty(value: []));
		$this->assertTrue(MappingOwnership::isEmpty(value: false));
		$this->assertTrue(MappingOwnership::isEmpty(value: '  '));
		$this->assertFalse(MappingOwnership::isEmpty(value: 'TICKET-1'));
		$this->assertFalse(MappingOwnership::isEmpty(value: 0));
	}//end testWhatCountsAsEmpty()
}//end class

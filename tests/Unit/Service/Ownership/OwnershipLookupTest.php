<?php

/**
 * Integriq — OwnershipLookup tests.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Ownership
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

namespace OCA\Integriq\Tests\Unit\Service\Ownership;

use Error;
use OCA\Integriq\Service\Ownership\OwnershipLookup;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A lookup says which record of which schema a source owns, and it is fixed once made.
 *
 * @spec openspec/specs/source-owned-records/spec.md#requirement-a-record-maintained-from-a-source-says-who-owns-it-req-sor-001
 */
#[CoversClass(OwnershipLookup::class)]
final class OwnershipLookupTest extends TestCase {

	/**
	 * The lookup names the schema and the key and value to match, and none of them changes afterwards.
	 *
	 * @return void
	 */
	public function testItNamesTheSchemaAndTheKeyValueToMatch(): void {
		$lookup = new OwnershipLookup(schema: 'contract', matchKey: 'externalId', matchValue: 'C-42');

		$this->assertSame(expected: 'contract', actual: $lookup->schema);
		$this->assertSame(expected: 'externalId', actual: $lookup->matchKey);
		$this->assertSame(expected: 'C-42', actual: $lookup->matchValue);
	}//end testItNamesTheSchemaAndTheKeyValueToMatch()

	/**
	 * The value to match cannot be swapped after the lookup is made.
	 *
	 * @return void
	 */
	public function testTheMatchValueCannotBeChanged(): void {
		$lookup = new OwnershipLookup(schema: 'contract', matchKey: 'externalId', matchValue: 'C-42');

		$this->expectException(exception: Error::class);
		$lookup->matchValue = 'C-43';
	}//end testTheMatchValueCannotBeChanged()
}//end class

<?php

/**
 * Integriq — OwnershipRead tests.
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
use OCA\Integriq\Service\Ownership\OwnershipRead;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * An ownership read hands over a contract and the synchronization it runs on, and it is fixed once made.
 *
 * @spec openspec/specs/source-owned-records/spec.md#requirement-a-record-maintained-from-a-source-says-who-owns-it-req-sor-001
 */
#[CoversClass(OwnershipRead::class)]
final class OwnershipReadTest extends TestCase {

	/**
	 * The read carries the contract and its synchronization, or none.
	 *
	 * @return void
	 */
	public function testItCarriesTheContractAndItsSynchronization(): void {
		$contract        = ['id' => 'c1'];
		$synchronization = ['id' => 's1'];

		$read = new OwnershipRead(contract: $contract, synchronization: $synchronization);
		$this->assertSame(expected: $contract, actual: $read->contract);
		$this->assertSame(expected: $synchronization, actual: $read->synchronization);

		$unsynchronised = new OwnershipRead(contract: $contract, synchronization: null);
		$this->assertNull(actual: $unsynchronised->synchronization);
	}//end testItCarriesTheContractAndItsSynchronization()

	/**
	 * The contract cannot be replaced after the read is made.
	 *
	 * @return void
	 */
	public function testTheContractCannotBeChanged(): void {
		$read = new OwnershipRead(contract: ['id' => 'c1'], synchronization: null);

		$this->expectException(exception: Error::class);
		$read->contract = ['id' => 'c2'];
	}//end testTheContractCannotBeChanged()
}//end class

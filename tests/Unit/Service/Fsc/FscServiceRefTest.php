<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Fsc;

use OCA\Integriq\Service\Fsc\FscServiceRef;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * FscServiceRef names one service of one organisation in the FSC directory.
 */
#[CoversClass(\OCA\Integriq\Service\Fsc\FscServiceRef::class)]
final class FscServiceRefTest extends TestCase {

	/**
	 * The directory path holds the organisation and the service.
	 *
	 * @return void
	 */
	public function testDirectoryPathHoldsBothNames(): void {
		$ref = new FscServiceRef(organisation: 'acme', service: 'orders');

		$this->assertSame('/organisations/acme/services/orders', $ref->directoryPath());
	}//end testDirectoryPathHoldsBothNames()

	/**
	 * Characters that could change the path are percent-encoded.
	 *
	 * @return void
	 */
	public function testDirectoryPathEncodesUnsafeCharacters(): void {
		$ref = new FscServiceRef(organisation: 'a/b c', service: '../x?y');

		$this->assertSame('/organisations/a%2Fb%20c/services/..%2Fx%3Fy', $ref->directoryPath());
	}//end testDirectoryPathEncodesUnsafeCharacters()

	/**
	 * The description quotes both names for an error message.
	 *
	 * @return void
	 */
	public function testDescribedQuotesBothNames(): void {
		$ref = new FscServiceRef(organisation: 'acme', service: 'orders');

		$this->assertSame('organisation "acme" and service "orders"', $ref->described());
	}//end testDescribedQuotesBothNames()
}//end class

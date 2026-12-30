<?php

/**
 * Unit tests: the recipient-selection refusal carries its code, reason and address.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Outbound
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/message-recipient-selection/spec.md#requirement-a-suppression-carries-a-reason-and-is-refused-without-one-req-mrs-003
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Outbound;

use OCA\Integriq\Outbound\RecipientSelectionRefusedException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The exception exposes what it was built with.
 */
#[CoversClass(\OCA\Integriq\Outbound\RecipientSelectionRefusedException::class)]
class RecipientSelectionRefusedExceptionTest extends TestCase {

	/**
	 * Code, reason and address come back as given.
	 *
	 * @return void
	 */
	public function testCarriesCodeReasonAndAddress(): void {
		$e = new RecipientSelectionRefusedException('suppressed', 'a@example.org is suppressed', 'a@example.org');

		$this->assertSame('suppressed', $e->getRefusalCode());
		$this->assertSame('a@example.org is suppressed', $e->getMessage());
		$this->assertSame('a@example.org', $e->getAddress());
	}//end testCarriesCodeReasonAndAddress()

	/**
	 * Without an address the refusal is about no single recipient.
	 *
	 * @return void
	 */
	public function testAddressDefaultsToEmpty(): void {
		$e = new RecipientSelectionRefusedException('no_recipient', 'nobody to send to');

		$this->assertSame('', $e->getAddress());
		$this->assertSame('no_recipient', $e->getRefusalCode());
	}//end testAddressDefaultsToEmpty()
}//end class

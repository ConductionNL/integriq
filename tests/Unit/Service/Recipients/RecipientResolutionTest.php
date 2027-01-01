<?php

/**
 * Unit tests for RecipientResolution.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Recipients
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Recipients;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Integriq\Service\Recipients\RecipientResolution;
use PHPUnit\Framework\TestCase;

/**
 * A resolution keeps who it was for, when it ran and what was suppressed.
 *
 * @spec openspec/specs/message-recipient-selection/spec.md
 */
final class RecipientResolutionTest extends TestCase {

	/**
	 * The moment is written as an ATOM timestamp with its own offset.
	 *
	 * @return void
	 */
	public function testTimestampIsAtomWithTheMomentsOffset(): void {
		$moment     = new DateTimeImmutable(datetime: '2026-12-30 08:15:00', timezone: new DateTimeZone(timezone: 'Europe/Amsterdam'));
		$resolution = new RecipientResolution(user: 'alice', moment: $moment, suppressions: []);

		$this->assertSame(expected: '2026-12-30T08:15:00+01:00', actual: $resolution->timestamp());
	}//end testTimestampIsAtomWithTheMomentsOffset()

	/**
	 * The user and the suppressions are kept as given.
	 *
	 * @return void
	 */
	public function testKeepsUserAndSuppressions(): void {
		$resolution = new RecipientResolution(user: 'alice', moment: new DateTimeImmutable(datetime: '2026-12-30'), suppressions: ['bob' => 'opted out']);

		$this->assertSame(expected: 'alice', actual: $resolution->user);
		$this->assertSame(expected: ['bob' => 'opted out'], actual: $resolution->suppressions);
	}//end testKeepsUserAndSuppressions()
}//end class

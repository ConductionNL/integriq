<?php

/**
 * Unit tests for SbrDelivery.
 *
 * @category Test
 * @package  OCA\Integriq\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Digipoort;

use OCA\Integriq\Service\Digipoort\SbrDelivery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Service\Digipoort\SbrDelivery::class)]
final class SbrDeliveryTest extends TestCase {

	/**
	 * The delivery keeps each envelope value as given.
	 *
	 * @return void
	 */
	public function testTheDeliveryKeepsItsEnvelope(): void {
		$delivery = new SbrDelivery(
			berichtsoort: 'Omzetbelasting',
			aanleverkenmerk: 'ob-2026-q4',
			identityNumber: '001234567B01',
			identityType: 'Fi',
			instance: '<xbrli:xbrl/>',
			fileName: 'ob.xbrl',
		);

		$this->assertSame('Omzetbelasting', $delivery->berichtsoort);
		$this->assertSame('ob-2026-q4', $delivery->aanleverkenmerk);
		$this->assertSame('001234567B01', $delivery->identityNumber);
		$this->assertSame('Fi', $delivery->identityType);
		$this->assertSame('<xbrli:xbrl/>', $delivery->instance);
		$this->assertSame('ob.xbrl', $delivery->fileName);

	}//end testTheDeliveryKeepsItsEnvelope()
}//end class

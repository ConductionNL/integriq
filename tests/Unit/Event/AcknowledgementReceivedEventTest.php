<?php

/**
 * Unit tests for the AcknowledgementReceivedEvent contract, through RodAcknowledgementReceivedEvent.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Event
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Event;
use OCA\Integriq\Event\RodAcknowledgementReceivedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Event\AcknowledgementReceivedEvent::class)]
class AcknowledgementReceivedEventTest extends TestCase {

	public function testCarriesAnAcceptedAcknowledgement(): void {
		$event = new RodAcknowledgementReceivedEvent('K-1', '00', null, true, 'R01');

		$this->assertSame('K-1', $event->getKenmerk());
		$this->assertSame('00', $event->getSignaalcode());
		$this->assertNull($event->getSignaalOmschrijving());
		$this->assertTrue($event->isAccepted());
		$this->assertSame('R01', $event->getBerichtsoort());
	}//end testCarriesAnAcceptedAcknowledgement()

	public function testCarriesARejectionWithItsDescription(): void {
		$event = new RodAcknowledgementReceivedEvent('K-2', '12', 'Onbekende leerling', false);

		$this->assertSame('12', $event->getSignaalcode());
		$this->assertSame('Onbekende leerling', $event->getSignaalOmschrijving());
		$this->assertFalse($event->isAccepted());
		$this->assertSame('', $event->getBerichtsoort());
	}//end testCarriesARejectionWithItsDescription()
}//end class

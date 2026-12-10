<?php

/**
 * WalletOfferConcludedEventTest
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Event
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Event;

use OCA\Integriq\Event\WalletOfferConcludedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The concluded-offer event carries what the consumer correlates and reads.
 */
#[CoversClass(WalletOfferConcludedEvent::class)]
final class WalletOfferConcludedEventTest extends TestCase {

	/**
	 * Every accessor returns the value the event was raised with.
	 *
	 * @return void
	 */
	public function testTheEventCarriesItsOffer(): void {
		$event = new WalletOfferConcludedEvent(offerId: 'offer-1', consumerId: 'consumer-1', status: 'issued', format: 'vc+sd-jwt');

		$this->assertSame('offer-1', $event->getOfferId());
		$this->assertSame('offer-1', $event->getExternalReference());
		$this->assertSame('consumer-1', $event->getConsumerId());
		$this->assertSame('issued', $event->getStatus());
		$this->assertSame('vc+sd-jwt', $event->getFormat());
	}//end testTheEventCarriesItsOffer()
}//end class

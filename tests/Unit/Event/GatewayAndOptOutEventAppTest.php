<?php

/**
 * Unit tests for the source app of the gateway delivery and opt-out change events.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Event
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Event;

use OCA\Integriq\Event\GatewayDeliveryRequestedEvent;
use OCA\Integriq\Event\OptOutChangeRequestedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Both events report the app that raised them.
 */
#[CoversClass(GatewayDeliveryRequestedEvent::class)]
#[CoversClass(OptOutChangeRequestedEvent::class)]
final class GatewayAndOptOutEventAppTest extends TestCase {

	/**
	 * The gateway delivery event keeps its members.
	 *
	 * @return void
	 */
	public function testGatewayDeliveryEventKeepsItsSourceApp(): void {
		$event = new GatewayDeliveryRequestedEvent(gatewayId: 'gw-1', request: ['a' => 1], sourceApp: 'zaakafhandelapp');

		$this->assertSame('zaakafhandelapp', $event->getSourceApp());
		$this->assertSame('gw-1', $event->getGatewayId());
	}//end testGatewayDeliveryEventKeepsItsSourceApp()

	/**
	 * The opt-out change event keeps its source app, also in its request.
	 *
	 * @return void
	 */
	public function testOptOutEventKeepsItsSourceApp(): void {
		$event = new OptOutChangeRequestedEvent(sourceApp: 'pipelinq', address: 'a@example.com', state: 'opted-out');

		$this->assertSame('pipelinq', $event->getSourceApp());
		$this->assertSame('pipelinq', $event->toRequest()['sourceApp']);
	}//end testOptOutEventKeepsItsSourceApp()
}//end class

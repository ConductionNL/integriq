<?php

/**
 * RouteDistanceRequestedListener when the service throws.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\Event\RouteDistanceRequestedEvent;
use OCA\Integriq\EventListener\RouteDistanceRequestedListener;
use OCA\Integriq\EventListener\RouteDistanceService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * A failing distance call refuses the event and is logged, never thrown.
 */
#[CoversClass(RouteDistanceRequestedListener::class)]
final class RouteDistanceRequestedListenerTest extends TestCase {

	/**
	 * A thrown service error becomes a call-failed refusal.
	 *
	 * @return void
	 */
	public function testAFailingServiceRefusesTheEvent(): void {
		$service = $this->createMock(RouteDistanceService::class);
		$service->method('distance')->willThrowException(new RuntimeException('planner exploded'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')
			->with('Integriq: a route distance request failed', ['app' => 'humaniq', 'error' => 'planner exploded']);
		$event = new RouteDistanceRequestedEvent(sourceApp: 'humaniq', fromPostcode: '2611 AB', toPostcode: '3011 AD');

		(new RouteDistanceRequestedListener($service, $logger))->handle($event);

		$this->assertSame('call-failed', $event->getRefusal()['code']);
		$this->assertSame('planner exploded', $event->getRefusal()['reason']);
		$this->assertNull($event->getResult());
	}//end testAFailingServiceRefusesTheEvent()

	/**
	 * A distance is set as the event's result, asked with every field of the event.
	 *
	 * @return void
	 */
	public function testADistanceIsSetAsTheResult(): void {
		$service = $this->createMock(RouteDistanceService::class);
		$service->expects($this->once())->method('distance')
			->with('humaniq', '2611 AB', '3011 AD', 'bicycle', 'routes')
			->willReturn(['distanceMeters' => 14200, 'mode' => 'bicycle']);

		$event = new RouteDistanceRequestedEvent(sourceApp: 'humaniq', fromPostcode: '2611 AB', toPostcode: '3011 AD', mode: 'bicycle', connectionKey: 'routes');
		(new RouteDistanceRequestedListener($service, $this->createMock(LoggerInterface::class)))->handle($event);

		$this->assertSame(['distanceMeters' => 14200, 'mode' => 'bicycle'], $event->getResult());
		$this->assertNull($event->getRefusal());
	}//end testADistanceIsSetAsTheResult()

	/**
	 * A refusal from the service refuses the event with its code and reason, and sets no result.
	 *
	 * @return void
	 */
	public function testARefusalRefusesTheEvent(): void {
		$service = $this->createMock(RouteDistanceService::class);
		$service->method('distance')->willReturn(['refusal' => ['code' => 'not-linked', 'reason' => 'No source yet.']]);

		$event = new RouteDistanceRequestedEvent(sourceApp: 'humaniq', fromPostcode: '2611 AB', toPostcode: '3011 AD');
		(new RouteDistanceRequestedListener($service, $this->createMock(LoggerInterface::class)))->handle($event);

		$this->assertSame('not-linked', $event->getRefusal()['code']);
		$this->assertSame('No source yet.', $event->getRefusal()['reason']);
		$this->assertNull($event->getResult());
	}//end testARefusalRefusesTheEvent()

	/**
	 * Another event is ignored without asking the service.
	 *
	 * @return void
	 */
	public function testAnotherEventIsIgnored(): void {
		$service = $this->createMock(RouteDistanceService::class);
		$service->expects($this->never())->method('distance');

		(new RouteDistanceRequestedListener($service, $this->createMock(LoggerInterface::class)))->handle(new \OCP\EventDispatcher\Event());
	}//end testAnotherEventIsIgnored()
}//end class

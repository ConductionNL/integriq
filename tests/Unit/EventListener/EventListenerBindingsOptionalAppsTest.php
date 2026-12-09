<?php

/**
 * Unit tests for the optional-app listener registrations of EventListenerBindings.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Forms\Events\FormSubmittedEvent;
use OCA\Integriq\EventListener\EventListenerBindings;
use OCA\Integriq\EventListener\NextcloudFormsEventListener;
use OCA\Integriq\EventListener\NextcloudTablesEventListener;
use OCA\Tables\Event\RowAddedEvent;
use OCA\Tables\Event\RowDeletedEvent;
use OCA\Tables\Event\RowUpdatedEvent;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The Tables and Forms listeners are registered for their events.
 */
#[CoversClass(EventListenerBindings::class)]
class EventListenerBindingsOptionalAppsTest extends TestCase {

	/**
	 * Tables registers one listener for each row event, in order.
	 *
	 * @return void
	 */
	public function testTablesRowEventsAreRegistered(): void {
		$registered = [];
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->expects($this->exactly(3))->method('addServiceListener')->willReturnCallback(
			static function (string $eventName, string $className) use (&$registered): void {
				$registered[] = [$eventName, $className];
			}
		);

		(new EventListenerBindings())->registerTablesListeners(dispatcher: $dispatcher);

		$this->assertSame(
			[
				[RowAddedEvent::class, NextcloudTablesEventListener::class],
				[RowUpdatedEvent::class, NextcloudTablesEventListener::class],
				[RowDeletedEvent::class, NextcloudTablesEventListener::class],
			],
			$registered
		);
	}//end testTablesRowEventsAreRegistered()

	/**
	 * Forms registers its submission listener.
	 *
	 * @return void
	 */
	public function testFormsSubmissionIsRegistered(): void {
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->expects($this->once())->method('addServiceListener')
			->with(FormSubmittedEvent::class, NextcloudFormsEventListener::class);

		(new EventListenerBindings())->registerFormsListeners(dispatcher: $dispatcher);
	}//end testFormsSubmissionIsRegistered()
}//end class

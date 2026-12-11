<?php

/**
 * Unit tests for EventListenerRegistrar's Tables and Forms delegations.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\EventListener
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

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\EventListener\EventListenerBindings;
use OCA\Integriq\EventListener\EventListenerRegistrar;
use OCA\Integriq\EventListener\NextcloudFormsEventListener;
use OCA\Integriq\EventListener\NextcloudTablesEventListener;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The registrar hands the Tables and Forms listeners to the dispatcher.
 */
#[CoversClass(EventListenerRegistrar::class)]
#[UsesClass(EventListenerBindings::class)]
class EventListenerRegistrarTest extends TestCase {

	/**
	 * The listener class registered per event, as the dispatcher saw it.
	 *
	 * @param callable $register Registers on the given dispatcher.
	 *
	 * @return array<int, array{0: string, 1: string}>
	 */
	private function registered(callable $register): array {
		$seen = [];
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('addServiceListener')->willReturnCallback(
			static function (string $eventName, string $className) use (&$seen): void {
				$seen[] = [$eventName, $className];
			}
		);
		$register($dispatcher);

		return $seen;

	}//end registered()

	/**
	 * Three Tables row events go to the Tables listener.
	 *
	 * @return void
	 */
	public function testTablesListenersAreRegistered(): void {
		$seen = $this->registered(static fn (IEventDispatcher $d) => (new EventListenerRegistrar())->registerTablesListeners($d));

		$this->assertCount(3, $seen);
		$this->assertSame([NextcloudTablesEventListener::class], array_values(array_unique(array_column($seen, 1))));

	}//end testTablesListenersAreRegistered()

	/**
	 * The Forms submission goes to the Forms listener.
	 *
	 * @return void
	 */
	public function testFormsListenerIsRegistered(): void {
		$seen = $this->registered(static fn (IEventDispatcher $d) => (new EventListenerRegistrar())->registerFormsListeners($d));

		$this->assertCount(1, $seen);
		$this->assertSame(NextcloudFormsEventListener::class, $seen[0][1]);

	}//end testFormsListenerIsRegistered()

}//end class

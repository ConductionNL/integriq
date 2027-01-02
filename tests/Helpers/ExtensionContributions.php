<?php

/**
 * Integriq ExtensionContributions.
 *
 * Test helper: a collect event that extension apps answer, and what the collector recorded.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Helpers
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Helpers;

use OCA\Integriq\Service\Extension\ConnectorExtensionCollector;
use OCP\EventDispatcher\IEventDispatcher;
use Psr\Log\LoggerInterface;

/**
 * For a test case: stubs of transports and a collector an extension app answers.
 */
trait ExtensionContributions {

	/**
	 * A transport stub that answers to an id.
	 *
	 * @param string $interface The transport interface.
	 * @param string $id        The provider id.
	 *
	 * @return object
	 */
	private function transportStub(string $interface, string $id): object {
		$stub = $this->createStub($interface);
		$stub->method('getProviderId')->willReturn($id);

		return $stub;
	}//end transportStub()

	/**
	 * A collector whose extension app contributes two transports through one adder of the event.
	 *
	 * @param string $adder  The adder of the collect event.
	 * @param object $first  The first contribution.
	 * @param object $second The second contribution.
	 *
	 * @return ConnectorExtensionCollector
	 */
	private function collectorContributing(string $adder, object $first, object $second): ConnectorExtensionCollector {
		$dispatcher = $this->createStub(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			static function (object $event) use ($adder, $first, $second): void {
				$event->$adder($first, 'partner-app');
				$event->$adder($second, 'partner-app');
			}
		);

		return new ConnectorExtensionCollector($dispatcher, $this->createStub(LoggerInterface::class));
	}//end collectorContributing()

	/**
	 * Assert the first contribution was taken and the second refused, both on the seam.
	 *
	 * @param ConnectorExtensionCollector $collector The collector that recorded them.
	 * @param string                      $seam      The seam.
	 *
	 * @return void
	 */
	private function assertTakenThenRefused(ConnectorExtensionCollector $collector, string $seam): void {
		$record = $collector->record();
		$this->assertSame([false, true], array_column($record, 'refused'));
		$this->assertSame([$seam, $seam], array_column($record, 'seam'));
	}//end assertTakenThenRefused()
}//end trait

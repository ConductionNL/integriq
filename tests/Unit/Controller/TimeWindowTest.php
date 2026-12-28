<?php

/**
 * Integriq — TimeWindow tests.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\TimeWindow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * TimeWindow.
 */
#[CoversClass(\OCA\Integriq\Controller\TimeWindow::class)]
class TimeWindowTest extends TestCase {
	/**
	 * A bounded window refuses a blank or unparseable timestamp and accepts one inside it.
	 *
	 * @return void
	 */
	public function testABoundedWindowRefusesBlankAndUnparseableTimestamps(): void {
		$window = new TimeWindow(from: '2026-01-01T00:00:00Z', to: '2026-12-31T23:59:59Z');

		$this->assertFalse($window->contains(timestamp: null));
		$this->assertFalse($window->contains(timestamp: ''));
		$this->assertFalse($window->contains(timestamp: 'not a date'));
		$this->assertTrue($window->contains(timestamp: '2026-06-01T12:00:00Z'));
		$this->assertFalse($window->contains(timestamp: '2027-06-01T12:00:00Z'));
	}//end testABoundedWindowRefusesBlankAndUnparseableTimestamps()

	/**
	 * An open window contains everything, a blank timestamp too.
	 *
	 * @return void
	 */
	public function testAnOpenWindowContainsEverything(): void {
		$this->assertTrue((new TimeWindow(from: null, to: ''))->contains(timestamp: null));
	}//end testAnOpenWindowContainsEverything()
}//end class

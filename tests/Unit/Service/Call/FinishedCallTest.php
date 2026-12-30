<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Call;

use OCA\Integriq\Service\Call\FinishedCall;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * FinishedCall pairs a prepared call with how it was dispatched.
 */
#[CoversClass(\OCA\Integriq\Service\Call\FinishedCall::class)]
final class FinishedCallTest extends TestCase {

	/**
	 * The start and end times are read from the dispatch record as floats.
	 *
	 * @return void
	 */
	public function testTimesAreReadAsFloats(): void {
		$call = new FinishedCall(['url' => 'x'], ['timeStart' => '10.5', 'timeEnd' => 12]);

		$this->assertSame(10.5, $call->startedAt());
		$this->assertSame(12.0, $call->endedAt());
	}//end testTimesAreReadAsFloats()

	/**
	 * The inputs are kept as given and the data bag starts empty and is writable.
	 *
	 * @return void
	 */
	public function testKeepsItsInputsAndStartsWithEmptyData(): void {
		$call = new FinishedCall(['url' => 'x'], ['timeStart' => 1, 'timeEnd' => 2]);

		$this->assertSame(['url' => 'x'], $call->prepared);
		$this->assertSame(['timeStart' => 1, 'timeEnd' => 2], $call->dispatched);
		$this->assertSame([], $call->data);

		$call->data = ['status' => 200];
		$this->assertSame(['status' => 200], $call->data);
	}//end testKeepsItsInputsAndStartsWithEmptyData()
}//end class

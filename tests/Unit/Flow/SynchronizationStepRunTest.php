<?php

/**
 * Tests for SynchronizationStepRun, the state of one synchronization step run.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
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

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\SynchronizationStepRun;
use PHPUnit\Framework\TestCase;

/**
 * The ceiling details name the step, the synchronization, both counts, and that the
 * synchronization itself ran.
 */
final class SynchronizationStepRunTest extends TestCase {
	/**
	 * The ceiling details carry the run's step, reference and ceiling with the counted objects.
	 *
	 * @return void
	 */
	public function testCeilingDetailsNameTheStepAndBothCounts(): void {
		$run            = new SynchronizationStepRun();
		$run->stepId    = 'sync-zaken';
		$run->reference = 'sync-7';
		$run->maxItems  = 100;

		self::assertSame(
			[
				'kind'            => 'ceiling',
				'step'            => 'sync-zaken',
				'synchronization' => 'sync-7',
				'objectCount'     => 250,
				'maxItems'        => 100,
				'synchronised'    => true,
			],
			$run->ceilingDetails(objectCount: 250)
		);
	}//end testCeilingDetailsNameTheStepAndBothCounts()
}//end class

<?php

/**
 * Unit tests for FlowStep.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-12-07-retire-integriq-flow-schema/tasks.md#2-the-step-to-graph-migration
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\FlowStep;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Typed reads of one stored flow step.
 */
#[CoversClass(FlowStep::class)]
final class FlowStepTest extends TestCase {

	/**
	 * A complete step reads back as its typed parts.
	 *
	 * @return void
	 */
	public function testAFullStepReadsBack(): void {
		$step = new FlowStep(step: [
			'order'     => '3',
			'type'      => 'mapping',
			'config'    => ['mapping' => 'm-1'],
			'configRef' => '  cfg-9 ',
		]);

		$this->assertSame(expected: 3, actual: $step->order());
		$this->assertSame(expected: 'mapping', actual: $step->type());
		$this->assertSame(expected: ['mapping' => 'm-1'], actual: $step->config());
		$this->assertSame(expected: 'cfg-9', actual: $step->configRef());
	}//end testAFullStepReadsBack()

	/**
	 * An empty step falls back to zero, empty text and empty config.
	 *
	 * @return void
	 */
	public function testAnEmptyStepFallsBackToDefaults(): void {
		$step = new FlowStep(step: []);

		$this->assertSame(expected: 0, actual: $step->order());
		$this->assertSame(expected: '', actual: $step->type());
		$this->assertSame(expected: [], actual: $step->config());
		$this->assertSame(expected: '', actual: $step->configRef());
	}//end testAnEmptyStepFallsBackToDefaults()

	/**
	 * A non-array config is read as a one-item array, never as a string.
	 *
	 * @return void
	 */
	public function testAScalarConfigIsWrappedAsAnArray(): void {
		$step = new FlowStep(step: ['config' => 'raw', 'order' => null]);

		$this->assertSame(expected: ['raw'], actual: $step->config());
		$this->assertSame(expected: 0, actual: $step->order());
	}//end testAScalarConfigIsWrappedAsAnArray()
}//end class

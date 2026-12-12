<?php

/**
 * The run summary names its slowest stage, also when every stage rounds to 0 ms.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/synchronization-engine/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\SynchronizationService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Tests for the slowest stage of a run's timing summary.
 */
class SynchronizationSlowestStageTest extends TestCase {
	/**
	 * Ask the service for the slowest of the given stages.
	 *
	 * @param array $stages The timing stages.
	 *
	 * @return array The slowest stage.
	 */
	private function slowest(array $stages): array {
		$class = new ReflectionClass(SynchronizationService::class);
		$method = $class->getMethod('getSlowestInternship');
		$method->setAccessible(true);

		return $method->invoke($class->newInstanceWithoutConstructor(), $stages);
	}//end slowest()

	/**
	 * The longest stage is named.
	 *
	 * @return void
	 */
	public function testTheLongestStageIsNamed(): void {
		$slowest = $this->slowest(
			stages: [
				'configuration_validation' => ['duration_ms' => 1.5, 'description' => 'Configuration'],
				'object_processing' => ['duration_ms' => 4.25, 'description' => 'Objects'],
				'cleanup' => ['duration_ms' => 0.5, 'description' => 'Cleanup'],
			]
		);

		$this->assertSame(expected: ['name' => 'object_processing', 'duration_ms' => 4.25, 'description' => 'Objects'], actual: $slowest);
	}//end testTheLongestStageIsNamed()

	/**
	 * Stages that all round to 0 ms still name a stage: the first.
	 *
	 * @return void
	 */
	public function testStagesThatAllRoundToZeroNameTheFirst(): void {
		$slowest = $this->slowest(
			stages: [
				'configuration_validation' => ['duration_ms' => 0.0, 'description' => 'Configuration loading and source validation'],
				'object_processing' => ['duration_ms' => 0.0, 'description' => 'Objects'],
			]
		);

		$this->assertSame(
			expected: ['name' => 'configuration_validation', 'duration_ms' => 0.0, 'description' => 'Configuration loading and source validation'],
			actual: $slowest
		);
	}//end testStagesThatAllRoundToZeroNameTheFirst()

	/**
	 * No stages answer `none`.
	 *
	 * @return void
	 */
	public function testNoStagesAnswerNone(): void {
		$this->assertSame(expected: 'none', actual: $this->slowest(stages: [])['name']);
	}//end testNoStagesAnswerNone()
}//end class

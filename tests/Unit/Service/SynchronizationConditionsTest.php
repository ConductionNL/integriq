<?php

/**
 * Unit tests for SynchronizationConditions' edge shapes.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\SynchronizationConditions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Empty groups, non-scalar and empty var paths, and encoded dots.
 */
#[CoversClass(SynchronizationConditions::class)]
final class SynchronizationConditionsTest extends TestCase {

	/**
	 * A list holding only an empty expression has no groups: its shape cannot be evaluated.
	 *
	 * @return void
	 */
	public function testAListOfEmptyExpressionsIsAShapeProblem(): void {
		$conditions = new SynchronizationConditions();

		$this->assertSame(['scopes' => [], 'paths' => [], 'shape' => true], $conditions->problemsIn(conditions: [[]]));
		$this->assertSame([], $conditions->gate(conditions: [[]]));
	}//end testAListOfEmptyExpressionsIsAShapeProblem()

	/**
	 * A var whose path is not a scalar, or is empty, reads the whole source item.
	 *
	 * @return void
	 */
	public function testAVarWithoutAScalarPathReadsTheWholeItem(): void {
		$conditions = new SynchronizationConditions();

		$this->assertSame(
			['condition' => ['!==' => [['!!' => [['var' => ['json.source']]]], false]], 'conditionMode' => 'drop'],
			$conditions->gate(conditions: ['!!' => [['var' => [['nested']]]]])
		);
		$this->assertSame(
			['condition' => ['!==' => [['!!' => [['var' => 'json.source']]], false]], 'conditionMode' => 'drop'],
			$conditions->gate(conditions: ['!!' => [['var' => '']]])
		);
	}//end testAVarWithoutAScalarPathReadsTheWholeItem()

	/**
	 * A path carrying an encoded dot cannot be rewritten onto the item, so it is named as a problem.
	 *
	 * @return void
	 */
	public function testAnEncodedDotInAPathIsAProblem(): void {
		$conditions = new SynchronizationConditions();
		$logic = ['==' => [['var' => 'a&#46;b'], 1]];

		$this->assertSame(['scopes' => [], 'paths' => ['"a&#46;b"'], 'shape' => false], $conditions->problemsIn(conditions: $logic));
		$this->assertFalse($conditions->translatable(conditions: $logic));
		$this->assertSame([], $conditions->gate(conditions: $logic));
	}//end testAnEncodedDotInAPathIsAProblem()
}//end class

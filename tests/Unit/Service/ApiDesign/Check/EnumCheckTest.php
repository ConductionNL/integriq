<?php

/**
 * The enum rule accepts a value from its list and says what is wrong with any other.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\ApiDesign\Check
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-25-gateway-api-design-rules-check/specs/api-design-rules/spec.md#requirement-an-api-description-is-checked-against-rule-sets-req-adrc-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\ApiDesign\Check;

use OCA\Integriq\Service\ApiDesign\Check\EnumCheck;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The verdicts of the enum rule.
 */
#[CoversClass(EnumCheck::class)]
final class EnumCheckTest extends TestCase {

	// phpcs:disable PEAR.Commenting.FunctionComment.Missing -- arrange/act/assert PHPUnit conventions.

	public function testItIsNamedEnum(): void {
		$this->assertSame(expected: 'enum', actual: (new EnumCheck())->name());
	}//end testItIsNamedEnum()

	public function testAValueFromTheListPasses(): void {
		$this->assertNull(actual: (new EnumCheck())->check(value: 'draft', present: true, options: ['values' => ['draft', 'final']]));
	}//end testAValueFromTheListPasses()

	public function testAMissingValueIsNotJudged(): void {
		$this->assertNull(actual: (new EnumCheck())->check(value: null, present: false, options: ['values' => ['draft']]));
	}//end testAMissingValueIsNotJudged()

	public function testAValueOutsideTheListNamesItAndTheAllowedOnes(): void {
		$message = (new EnumCheck())->check(value: 'open', present: true, options: ['values' => ['draft', 'final']]);

		$this->assertSame(expected: '"open" is not one of draft, final', actual: $message);
	}//end testAValueOutsideTheListNamesItAndTheAllowedOnes()

	public function testTheMatchIsStrictSoANumberIsNotItsStringForm(): void {
		$message = (new EnumCheck())->check(value: 1, present: true, options: ['values' => ['1', '2']]);

		$this->assertSame(expected: '"1" is not one of 1, 2', actual: $message);
	}//end testTheMatchIsStrictSoANumberIsNotItsStringForm()

	public function testANonScalarValueIsShownByItsType(): void {
		$message = (new EnumCheck())->check(value: ['a'], present: true, options: ['values' => ['draft']]);

		$this->assertSame(expected: '"array" is not one of draft', actual: $message);
	}//end testANonScalarValueIsShownByItsType()

	public function testOptionsNeedANonEmptyValuesList(): void {
		$check = new EnumCheck();

		$this->assertNull(actual: $check->invalidOptions(options: ['values' => ['a']]));
		$this->assertSame(expected: 'enum needs a non-empty values list', actual: $check->invalidOptions(options: []));
		$this->assertSame(expected: 'enum needs a non-empty values list', actual: $check->invalidOptions(options: ['values' => []]));
		$this->assertSame(expected: 'enum needs a non-empty values list', actual: $check->invalidOptions(options: ['values' => 'a']));
	}//end testOptionsNeedANonEmptyValuesList()
}//end class

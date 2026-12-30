<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\ApiDesign\Check;

use OCA\Integriq\Service\ApiDesign\Check\CasingCheck;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * CasingCheck tests a string against a named naming convention.
 */
#[CoversClass(\OCA\Integriq\Service\ApiDesign\Check\CasingCheck::class)]
final class CasingCheckTest extends TestCase {

	/**
	 * The check is named casing.
	 *
	 * @return void
	 */
	public function testName(): void {
		$this->assertSame('casing', (new CasingCheck())->name());
	}//end testName()

	/**
	 * A known casing type is a valid option and an unknown or missing one is refused with the list.
	 *
	 * @return void
	 */
	public function testInvalidOptionsNamesTheKnownTypes(): void {
		$check = new CasingCheck();

		$this->assertNull($check->invalidOptions(['type' => 'kebab']));
		$this->assertSame(
			'casing type must be one of flat, camel, pascal, kebab, cobol, snake, macro',
			$check->invalidOptions(['type' => 'title'])
		);
		$this->assertNotNull($check->invalidOptions([]));
	}//end testInvalidOptionsNamesTheKnownTypes()

	/**
	 * Values that follow their convention pass.
	 *
	 * @param string $type  The casing type.
	 * @param string $value A value in that casing.
	 *
	 * @return void
	 */
	#[DataProvider('matchingValues')]
	public function testAMatchingValuePasses(string $type, string $value): void {
		$this->assertNull((new CasingCheck())->check($value, true, ['type' => $type]));
	}//end testAMatchingValuePasses()

	/**
	 * Values that break their convention are reported with the offending value.
	 *
	 * @param string $type  The casing type.
	 * @param string $value A value not in that casing.
	 *
	 * @return void
	 */
	#[DataProvider('breakingValues')]
	public function testABreakingValueIsReported(string $type, string $value): void {
		$this->assertSame(
			sprintf('"%s" is not %s case', $value, $type),
			(new CasingCheck())->check($value, true, ['type' => $type])
		);
	}//end testABreakingValueIsReported()

	/**
	 * An absent value is not checked.
	 *
	 * @return void
	 */
	public function testAnAbsentValuePasses(): void {
		$this->assertNull((new CasingCheck())->check(null, false, ['type' => 'kebab']));
	}//end testAnAbsentValuePasses()

	/**
	 * A value that is not a string fails and is shown by its scalar value or its type.
	 *
	 * @return void
	 */
	public function testANonStringValueFails(): void {
		$check = new CasingCheck();

		$this->assertSame('"42" is not snake case', $check->check(42, true, ['type' => 'snake']));
		$this->assertSame('"array" is not snake case', $check->check(['a'], true, ['type' => 'snake']));
		$this->assertSame('"NULL" is not snake case', $check->check(null, true, ['type' => 'snake']));
	}//end testANonStringValueFails()

	/**
	 * One passing value per casing type.
	 *
	 * @return array<string,array{string,string}> Cases.
	 */
	public static function matchingValues(): array {
		return [
			'flat'   => ['flat', 'orderid'],
			'camel'  => ['camel', 'orderId'],
			'pascal' => ['pascal', 'OrderId'],
			'kebab'  => ['kebab', 'order-id'],
			'cobol'  => ['cobol', 'ORDER-ID'],
			'snake'  => ['snake', 'order_id'],
			'macro'  => ['macro', 'ORDER_ID'],
		];
	}//end matchingValues()

	/**
	 * One failing value per casing type.
	 *
	 * @return array<string,array{string,string}> Cases.
	 */
	public static function breakingValues(): array {
		return [
			'flat'   => ['flat', 'orderId'],
			'camel'  => ['camel', 'OrderId'],
			'pascal' => ['pascal', 'orderId'],
			'kebab'  => ['kebab', 'order_id'],
			'cobol'  => ['cobol', 'order-id'],
			'snake'  => ['snake', 'order-id'],
			'macro'  => ['macro', 'order_id'],
		];
	}//end breakingValues()
}//end class

<?php

/**
 * Unit tests: a subscription filter expression can compare event fields and call nothing (integriq#967).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Security
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/events-cloudevents/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Security;

use DateTimeImmutable;
use OCA\Integriq\Service\Security\FilterExpressionLanguage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * FilterExpressionLanguage.
 */
#[CoversClass(\OCA\Integriq\Service\Security\FilterExpressionLanguage::class)]
class FilterExpressionLanguageTest extends TestCase {

	/**
	 * Comparisons and boolean logic over event fields still work.
	 *
	 * @return void
	 */
	public function testFieldsCanBeCompared(): void {
		$language = new FilterExpressionLanguage();
		$event = ['type' => 'object.created', 'count' => 3, 'data' => ['status' => 'open']];

		$this->assertTrue(condition: $language->evaluateFilter(expression: 'count > 2 and type == "object.created"', eventData: $event));
		$this->assertTrue(condition: $language->evaluateFilter(expression: 'data["status"] in ["open", "new"]', eventData: $event));
		$this->assertFalse(condition: $language->evaluateFilter(expression: 'count > 5', eventData: $event));
	}//end testFieldsCanBeCompared()

	/**
	 * The default functions are gone: `constant()` and `enum()` match nothing.
	 *
	 * @return void
	 */
	public function testNoFunctionCanBeCalled(): void {
		$language = new FilterExpressionLanguage();

		$this->assertFalse(condition: $language->evaluateFilter(expression: 'constant("PHP_VERSION") != ""', eventData: []));
		$this->assertFalse(condition: $language->evaluateFilter(expression: 'enum("Foo::Bar") != null', eventData: []));
	}//end testNoFunctionCanBeCalled()

	/**
	 * An object in the event data reaches the expression as plain data, so no method can be called on it.
	 *
	 * @return void
	 */
	public function testNoMethodCanBeCalledOnEventData(): void {
		$language = new FilterExpressionLanguage();

		$this->assertFalse(
			condition: $language->evaluateFilter(
				expression: 'when.format("Y") == "2026"',
				eventData: ['when' => new DateTimeImmutable('2026-12-08')]
			)
		);
	}//end testNoMethodCanBeCalledOnEventData()

	/**
	 * Event data nested too deep to round-trip through JSON is treated as no data, not an error.
	 *
	 * @return void
	 */
	public function testEventDataTooDeepToDecodeIsTreatedAsEmpty(): void {
		$language = new FilterExpressionLanguage();
		$deep     = ['leaf' => 1];
		for ($i = 0; $i < 600; $i++) {
			$deep = [$deep];
		}

		$this->assertTrue($language->evaluateFilter(expression: '1 == 1', eventData: ['nested' => $deep]));
		$this->assertFalse($language->evaluateFilter(expression: 'nested', eventData: ['nested' => $deep]));
	}//end testEventDataTooDeepToDecodeIsTreatedAsEmpty()
}//end class

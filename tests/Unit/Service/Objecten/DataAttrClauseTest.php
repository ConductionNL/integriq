<?php

/**
 * Unit tests for DataAttrClause: one Objecten data_attrs clause, parsed and evaluated.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Objecten
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Objecten;

use OCA\Integriq\Service\Objecten\DataAttrClause;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Parsing of field__operator__value and each operator.
 */
class DataAttrClauseTest extends TestCase {

	public function testAClauseSplitsIntoFieldOperatorAndValue(): void {
		$clause = new DataAttrClause('  status__exact__open ');
		$this->assertFalse($clause->malformed);
		$this->assertSame('status', $clause->field);
		$this->assertSame('exact', $clause->operator);
		$this->assertSame('open', $clause->value);

	}//end testAClauseSplitsIntoFieldOperatorAndValue()

	public function testAClauseWithoutThreePartsIsMalformed(): void {
		$this->assertTrue((new DataAttrClause('status__open'))->malformed);
		$this->assertTrue((new DataAttrClause('a__b__c__d'))->malformed);
		$short = new DataAttrClause('status');
		$this->assertSame('status', $short->field);
		$this->assertSame('', $short->operator);
		$this->assertSame('', $short->value);

	}//end testAClauseWithoutThreePartsIsMalformed()

	/**
	 * Operator cases.
	 *
	 * @return array<string,array{string,mixed,bool}>
	 */
	public static function cases(): array {
		return [
			'exact hit'           => ['f__exact__open', 'open', true],
			'exact miss on case'  => ['f__exact__open', 'Open', false],
			'exact on an int'     => ['f__exact__5', 5, true],
			'icontains any case'  => ['f__icontains__PEN', 'open', true],
			'icontains miss'      => ['f__icontains__x', 'open', false],
			'gt'                  => ['f__gt__2026-01-01', '2026-01-02', true],
			'gt equal is false'   => ['f__gt__b', 'b', false],
			'gte equal'           => ['f__gte__b', 'b', true],
			'lt'                  => ['f__lt__b', 'a', true],
			'lt equal is false'   => ['f__lt__b', 'b', false],
			'lte equal'           => ['f__lte__b', 'b', true],
			'lte above'           => ['f__lte__b', 'c', false],
			'unknown operator'    => ['f__regex__.*', 'anything', false],
			'null never holds'    => ['f__exact__', null, false],
		];

	}//end cases()

	#[DataProvider('cases')]
	public function testOperators(string $clause, mixed $actual, bool $expected): void {
		$this->assertSame($expected, (new DataAttrClause($clause))->holds($actual));

	}//end testOperators()
}//end class

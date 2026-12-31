<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\ApiDesign\Check;

use OCA\Integriq\Service\ApiDesign\Check\TruthyCheck;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * TruthyCheck passes when a non-empty value is present and fails otherwise.
 */
#[CoversClass(\OCA\Integriq\Service\ApiDesign\Check\TruthyCheck::class)]
final class TruthyCheckTest extends TestCase {

	/**
	 * The check is named truthy and takes no options.
	 *
	 * @return void
	 */
	public function testNameAndOptions(): void {
		$check = new TruthyCheck();

		$this->assertSame('truthy', $check->name());
		$this->assertNull($check->invalidOptions([]));
	}//end testNameAndOptions()

	/**
	 * A present, non-empty value passes the check.
	 *
	 * @return void
	 */
	public function testAPresentValuePasses(): void {
		$check = new TruthyCheck();

		$this->assertNull($check->check('x', true, []));
		$this->assertNull($check->check([1], true, []));
		$this->assertNull($check->check(1, true, []));
	}//end testAPresentValuePasses()

	/**
	 * A missing or empty value fails the check.
	 *
	 * @return void
	 */
	public function testAMissingOrEmptyValueFails(): void {
		$check = new TruthyCheck();

		$this->assertSame('is missing or empty', $check->check('x', false, []));
		$this->assertSame('is missing or empty', $check->check(null, false, []));
		$this->assertSame('is missing or empty', $check->check('', true, []));
		$this->assertSame('is missing or empty', $check->check(0, true, []));
		$this->assertSame('is missing or empty', $check->check([], true, []));
	}//end testAMissingOrEmptyValueFails()
}//end class

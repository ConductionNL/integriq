<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\ApiDesign\Check;

use OCA\Integriq\Service\ApiDesign\Check\FalsyCheck;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * FalsyCheck passes when the value is absent or empty and fails when something is there.
 */
#[CoversClass(\OCA\Integriq\Service\ApiDesign\Check\FalsyCheck::class)]
final class FalsyCheckTest extends TestCase {

	/**
	 * The check is named falsy and takes no options.
	 *
	 * @return void
	 */
	public function testNameAndOptions(): void {
		$check = new FalsyCheck();

		$this->assertSame('falsy', $check->name());
		$this->assertNull($check->invalidOptions([]));
		$this->assertNull($check->invalidOptions(['anything' => 1]));
	}//end testNameAndOptions()

	/**
	 * A present, non-empty value fails the check.
	 *
	 * @return void
	 */
	public function testAPresentValueFails(): void {
		$this->assertSame('is present', (new FalsyCheck())->check('x', true, []));
		$this->assertSame('is present', (new FalsyCheck())->check([1], true, []));
	}//end testAPresentValueFails()

	/**
	 * A missing or empty value passes the check.
	 *
	 * @return void
	 */
	public function testAMissingOrEmptyValuePasses(): void {
		$check = new FalsyCheck();

		$this->assertNull($check->check(null, false, []));
		$this->assertNull($check->check('x', false, []));
		$this->assertNull($check->check('', true, []));
		$this->assertNull($check->check(0, true, []));
		$this->assertNull($check->check([], true, []));
	}//end testAMissingOrEmptyValuePasses()
}//end class

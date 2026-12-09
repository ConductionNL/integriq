<?php

/**
 * Unit tests for CatalogiGate: open for a reading client, refused otherwise.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Catalogi
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Catalogi;

use OCA\Integriq\Service\Catalogi\CatalogiGate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The gate answers the binding and the concept permission, or a problem.
 */
#[CoversClass(CatalogiGate::class)]
final class CatalogiGateTest extends TestCase {

	use CatalogiFixture;

	public function testAReadingClientOpensTheGateWithItsConceptPermission(): void {
		$binding = self::binding();

		$reader = $this->gate($binding)->open(self::bearer('reader'));
		self::assertSame($binding, $reader['binding']);
		self::assertFalse($reader['concepts']);
		self::assertNull($reader['refusal']);

		$concepts = $this->gate($binding)->open(self::bearer('concepts'));
		self::assertSame($binding, $concepts['binding']);
		self::assertTrue($concepts['concepts']);
		self::assertNull($concepts['refusal']);
	}//end testAReadingClientOpensTheGateWithItsConceptPermission()

	public function testEveryOtherRequestIsRefusedWithItsStatus(): void {
		$cases = [
			'no catalogue' => [$this->gate(null)->open(self::bearer('reader')), 404],
			'no token' => [$this->gate(self::binding())->open(''), 401],
			'another scope' => [$this->gate(self::binding())->open(self::bearer('stranger')), 403],
		];

		foreach ($cases as $name => [$answer, $status]) {
			self::assertNull($answer['binding'], $name);
			self::assertFalse($answer['concepts'], $name);
			self::assertSame($status, $answer['refusal']['status'], $name);
		}
	}//end testEveryOtherRequestIsRefusedWithItsStatus()
}//end class

<?php

/**
 * Unit tests for ExpressionValueRefused: a refused prefixed value names its
 * prefix and key, answers 403, and keeps the error that caused it.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Expression
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/expression-value-sources/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Expression;

use OCA\Integriq\Expression\ExpressionValueRefused;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The refusal carries what was asked for, never more.
 */
#[CoversClass(ExpressionValueRefused::class)]
final class ExpressionValueRefusedTest extends TestCase {

	/**
	 * The refusal names the prefix and key it refused, with a 403 code.
	 *
	 * @return void
	 */
	public function testItNamesThePrefixAndKeyAndAnswers403(): void {
		$refusal = new ExpressionValueRefused(prefix: 'secret', key: 'smtp_password', message: 'secret:smtp_password may not be resolved here.');

		self::assertSame(expected: 'secret', actual: $refusal->getPrefix());
		self::assertSame(expected: 'smtp_password', actual: $refusal->getKey());
		self::assertSame(expected: 'secret:smtp_password may not be resolved here.', actual: $refusal->getMessage());
		self::assertSame(expected: 403, actual: $refusal->getCode());
		self::assertNull(actual: $refusal->getPrevious());
	}//end testItNamesThePrefixAndKeyAndAnswers403()

	/**
	 * The error that caused the refusal is kept as its previous one.
	 *
	 * @return void
	 */
	public function testItKeepsTheCause(): void {
		$cause   = new RuntimeException(message: 'lookup failed');
		$refusal = new ExpressionValueRefused(prefix: 'config', key: 'base_url', message: 'refused', previous: $cause);

		self::assertSame(expected: $cause, actual: $refusal->getPrevious());
		self::assertInstanceOf(expected: RuntimeException::class, actual: $refusal);
	}//end testItKeepsTheCause()
}//end class

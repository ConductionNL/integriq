<?php

/**
 * PaymentRefusalCode: the refusal code a payment failure is reported with.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use InvalidArgumentException;
use OCA\Integriq\EventListener\PaymentRefusalCode;
use OCA\Integriq\Exception\PaymentMethodUnsupportedException;
use OCA\Integriq\Exception\PaymentProviderException;
use OCA\Integriq\Exception\PaymentSourceMissingException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use TypeError;

/**
 * Every payment failure maps to one stable refusal code.
 */
#[CoversClass(PaymentRefusalCode::class)]
final class PaymentRefusalCodeTest extends TestCase {

	/**
	 * Failures and the code each is reported with.
	 *
	 * @return array<string, array{0: Throwable, 1: string}>
	 */
	public static function failures(): array {
		return [
			'invalid input' => [new InvalidArgumentException('bad amount'), 'invalid'],
			'no payment source' => [new PaymentSourceMissingException('none'), 'no-source'],
			'unsupported method' => [new PaymentMethodUnsupportedException('ideal'), 'unsupported'],
			'other provider error' => [new PaymentProviderException('down'), 'provider-error'],
			'anything else' => [new RuntimeException('boom'), 'provider-error'],
			'an error' => [new TypeError('type'), 'provider-error'],
		];
	}//end failures()

	/**
	 * A failure is reported with its code.
	 *
	 * @param Throwable $exception The failure.
	 * @param string $expected The code.
	 *
	 * @return void
	 */
	#[DataProvider('failures')]
	public function testAFailureIsReportedWithItsCode(Throwable $exception, string $expected): void {
		$this->assertSame($expected, (new PaymentRefusalCode())->codeFor(exception: $exception));
	}//end testAFailureIsReportedWithItsCode()
}//end class

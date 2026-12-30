<?php

/**
 * A quiet call runs a callable with PHP warnings silenced for its duration only.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Helper
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-26-access-consumer-credentials/specs/authorization-jwt/spec.md#requirement-an-endpoint-can-require-a-client-certificate-req-cred-004
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Helper;

use OCA\Integriq\Service\Helper\QuietCall;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Warning silencing and error-handler restore around a call.
 */
#[CoversClass(QuietCall::class)]
final class QuietCallTest extends TestCase {

	// phpcs:disable PEAR.Commenting.FunctionComment.Missing -- arrange/act/assert PHPUnit conventions.

	public function testItReturnsWhatTheCallReturns(): void {
		$result = (new QuietCall())->run(call: static fn (): array => ['ok' => true]);

		$this->assertSame(expected: ['ok' => true], actual: $result);
	}//end testItReturnsWhatTheCallReturns()

	public function testAWarningTheCallRaisesIsNotReported(): void {
		$seen = [];
		set_error_handler(
			static function (int $errno, string $errstr) use (&$seen): bool {
				$seen[] = $errstr;
				return true;
			}
		);

		try {
			$result = (new QuietCall())->run(
				call: static function (): string {
					trigger_error('quiet please', E_USER_WARNING);
					return 'done';
				}
			);
		} finally {
			restore_error_handler();
		}

		$this->assertSame(expected: 'done', actual: $result);
		$this->assertSame(expected: [], actual: $seen);
	}//end testAWarningTheCallRaisesIsNotReported()

	public function testTheCallersErrorHandlerComesBackAfterTheCall(): void {
		$seen = [];
		set_error_handler(
			static function (int $errno, string $errstr) use (&$seen): bool {
				$seen[] = $errstr;
				return true;
			}
		);

		try {
			(new QuietCall())->run(call: static fn (): null => null);
			trigger_error('loud again', E_USER_WARNING);
		} finally {
			restore_error_handler();
		}

		$this->assertSame(expected: ['loud again'], actual: $seen);
	}//end testTheCallersErrorHandlerComesBackAfterTheCall()

	public function testTheHandlerIsRestoredWhenTheCallThrows(): void {
		$seen = [];
		set_error_handler(
			static function (int $errno, string $errstr) use (&$seen): bool {
				$seen[] = $errstr;
				return true;
			}
		);

		try {
			try {
				(new QuietCall())->run(call: static function (): never {
					throw new RuntimeException('boom');
				});
				$this->fail(message: 'The exception should pass through.');
			} catch (RuntimeException $exception) {
				$this->assertSame(expected: 'boom', actual: $exception->getMessage());
			}

			trigger_error('after the throw', E_USER_WARNING);
		} finally {
			restore_error_handler();
		}

		$this->assertSame(expected: ['after the throw'], actual: $seen);
	}//end testTheHandlerIsRestoredWhenTheCallThrows()
}//end class

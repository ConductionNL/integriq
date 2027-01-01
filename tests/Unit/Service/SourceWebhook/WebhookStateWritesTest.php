<?php

/**
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\SourceWebhook;

use OCA\Integriq\Service\SourceWebhook\WebhookStateWrites;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A source's webhook registration state may only be written by the webhook service's own write.
 *
 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#requirement-a-configuration-write-keeps-the-webhook-registration-state
 */
#[CoversClass(WebhookStateWrites::class)]
final class WebhookStateWritesTest extends TestCase {

	/**
	 * Outside a marked write no source may change its webhook state.
	 *
	 * @return void
	 */
	public function testNothingIsAllowedOutsideAWrite(): void {
		self::assertFalse(condition: (new WebhookStateWrites())->allows(uuid: 'source-1'));
	}//end testNothingIsAllowedOutsideAWrite()

	/**
	 * During the write only the marked source is allowed, and after it nothing is.
	 *
	 * @return void
	 */
	public function testOnlyTheMarkedSourceIsAllowedDuringItsWrite(): void {
		$writes = new WebhookStateWrites();
		$seen   = [];

		$writes->during(
			uuid: 'source-1',
			write: static function () use ($writes, &$seen): void {
				$seen['source-1'] = $writes->allows(uuid: 'source-1');
				$seen['source-2'] = $writes->allows(uuid: 'source-2');
			}
		);

		self::assertSame(expected: ['source-1' => true, 'source-2' => false], actual: $seen);
		self::assertFalse(condition: $writes->allows(uuid: 'source-1'));
	}//end testOnlyTheMarkedSourceIsAllowedDuringItsWrite()

	/**
	 * A write that throws still ends the allowance, and the error reaches the caller.
	 *
	 * @return void
	 */
	public function testAFailedWriteEndsTheAllowance(): void {
		$writes = new WebhookStateWrites();

		try {
			$writes->during(
				uuid: 'source-1',
				write: static function (): void {
					throw new RuntimeException('The source could not be saved.');
				}
			);
			self::fail(message: 'The write error was swallowed.');
		} catch (RuntimeException $error) {
			self::assertSame(expected: 'The source could not be saved.', actual: $error->getMessage());
		}

		self::assertFalse(condition: $writes->allows(uuid: 'source-1'));
	}//end testAFailedWriteEndsTheAllowance()

	/**
	 * A write for another source inside a write ends only its own allowance.
	 *
	 * @return void
	 */
	public function testANestedWriteEndsOnlyItsOwnAllowance(): void {
		$writes = new WebhookStateWrites();
		$after  = null;

		$writes->during(
			uuid: 'source-1',
			write: static function () use ($writes, &$after): void {
				$writes->during(uuid: 'source-2', write: static function (): void {
				});
				$after = [$writes->allows(uuid: 'source-1'), $writes->allows(uuid: 'source-2')];
			}
		);

		self::assertSame(expected: [true, false], actual: $after);
	}//end testANestedWriteEndsOnlyItsOwnAllowance()
}//end class

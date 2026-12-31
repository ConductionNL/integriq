<?php

/**
 * Tests for WebhookStateKeeper and WebhookStateWrites.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\SourceWebhook
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\SourceWebhook;

use OCA\Integriq\Service\SourceWebhook\WebhookStateKeeper;
use OCA\Integriq\Service\SourceWebhook\WebhookStateWrites;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A configuration write keeps the stored webhook registration state.
 *
 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#requirement-a-configuration-write-keeps-the-webhook-registration-state
 */
class WebhookStateKeeperTest extends TestCase {
	private const STATE = ['ids' => ['issue' => '7', 'worklog' => '8', 'leave' => '9'], 'fingerprint' => 'abc'];

	/**
	 * A stored source with a registered webhook.
	 *
	 * @return array<string, mixed>
	 */
	private static function stored(): array {
		return ['configuration' => ['location' => 'https://provider.example/4', 'webhook' => ['events' => ['a'], 'state' => self::STATE]]];
	}//end stored()

	/**
	 * A PATCH that leaves out the webhook keeps the state, and the rest of the new configuration.
	 *
	 * @return void
	 */
	public function testAPatchWithoutTheWebhookKeepsTheState(): void {
		$kept = (new WebhookStateKeeper())->kept(stored: self::stored(), saved: ['configuration' => ['location' => 'https://provider.example/5']]);

		self::assertSame(['location' => 'https://provider.example/5', 'webhook' => ['state' => self::STATE]], $kept);
	}//end testAPatchWithoutTheWebhookKeepsTheState()

	/**
	 * A save of a stale copy puts the stored state back and keeps the edited webhook settings.
	 *
	 * @return void
	 */
	public function testAStaleStateIsReplacedByTheStoredOne(): void {
		$saved = ['configuration' => ['webhook' => ['events' => ['a', 'b'], 'state' => ['ids' => [], 'fingerprint' => '']]]];

		$kept = (new WebhookStateKeeper())->kept(stored: self::stored(), saved: $saved);

		self::assertSame(['events' => ['a', 'b'], 'state' => self::STATE], $kept['webhook']);
	}//end testAStaleStateIsReplacedByTheStoredOne()

	/**
	 * A write that carries the stored state, or a source without a state, stands as it is.
	 *
	 * @return void
	 */
	public function testNothingToKeep(): void {
		$keeper = new WebhookStateKeeper();

		self::assertNull($keeper->kept(stored: self::stored(), saved: self::stored()));
		self::assertNull($keeper->kept(stored: ['configuration' => ['webhook' => ['events' => ['a']]]], saved: ['configuration' => []]));
		self::assertNull($keeper->kept(stored: ['configuration' => ['webhook' => ['state' => []]]], saved: ['configuration' => []]));
		self::assertNull($keeper->kept(stored: [], saved: ['configuration' => []]));
	}//end testNothingToKeep()

	/**
	 * A source is marked only while its write runs, also when the write fails.
	 *
	 * @return void
	 */
	public function testAWriteIsMarkedOnlyWhileItRuns(): void {
		$writes = new WebhookStateWrites();
		$seen   = [];
		$writes->during(uuid: 's1', write: function () use ($writes, &$seen): void {
			$seen = [$writes->allows(uuid: 's1'), $writes->allows(uuid: 's2')];
		});

		self::assertSame([true, false], $seen);
		self::assertFalse($writes->allows(uuid: 's1'));

		try {
			$writes->during(uuid: 's1', write: static function (): void {
				throw new RuntimeException('gone');
			});
		} catch (RuntimeException $e) {
			self::assertSame('gone', $e->getMessage());
		}

		self::assertFalse($writes->allows(uuid: 's1'));
	}//end testAWriteIsMarkedOnlyWhileItRuns()
}//end class

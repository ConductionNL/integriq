<?php

/**
 * Tests for KeptState, a webhook registration's state in one app config key.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\JiraTempoSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\JiraTempoSync;

use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Service\JiraTempoSync\KeptState;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/**
 * The state is kept as a JSON object under the app's own key and read back as an array.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
 */
final class KeptStateTest extends TestCase {

	/**
	 * The app config, in memory.
	 *
	 * @var array<string, string>
	 */
	private array $stored = [];

	/**
	 * A state over an in-memory app config.
	 *
	 * @param string $key The app config key.
	 *
	 * @return KeptState
	 */
	private function state(string $key = 'webhook_state'): KeptState {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => ($this->stored[$app . '/' . $key] ?? $default)
		);
		$config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->stored[$app . '/' . $key] = $value;
				return true;
			}
		);

		return new KeptState(appConfig: $config, key: $key);
	}//end state()

	/**
	 * Nothing kept reads as an empty state.
	 *
	 * @return void
	 */
	public function testNothingKeptReadsEmpty(): void {
		self::assertSame([], $this->state()->read());
	}//end testNothingKeptReadsEmpty()

	/**
	 * A kept state is stored under the app id and its own key, and reads back.
	 *
	 * @return void
	 */
	public function testAKeptStateReadsBack(): void {
		$this->state()->keep(['id' => '77', 'fingerprint' => 'f']);

		self::assertSame('{"id":"77","fingerprint":"f"}', $this->stored[AppIdentity::APP_ID . '/webhook_state']);
		self::assertSame(['id' => '77', 'fingerprint' => 'f'], $this->state()->read());
		self::assertSame([], $this->state(key: 'other_state')->read(), 'each key holds its own state');
	}//end testAKeptStateReadsBack()

	/**
	 * An empty state is kept as a JSON object, not a list.
	 *
	 * @return void
	 */
	public function testAnEmptyStateIsKeptAsAnObject(): void {
		$this->state()->keep([]);

		self::assertSame('{}', $this->stored[AppIdentity::APP_ID . '/webhook_state']);
	}//end testAnEmptyStateIsKeptAsAnObject()

	/**
	 * A value that is not JSON reads as an empty state.
	 *
	 * @return void
	 */
	public function testAMalformedValueReadsEmpty(): void {
		$this->stored[AppIdentity::APP_ID . '/webhook_state'] = 'not json';

		self::assertSame([], $this->state()->read());
	}//end testAMalformedValueReadsEmpty()
}//end class

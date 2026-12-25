<?php

/**
 * Tests for GitHubAppConnectionFacts, the stored public facts of the GitHub App connection.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\GitHubApp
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

namespace OCA\Integriq\Tests\Unit\Service\GitHubApp;

use OCA\Integriq\Service\GitHubApp\GitHubAppConnectionFacts;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

/**
 * The facts round-trip through one app config key, read back as strings only.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
 */
final class GitHubAppConnectionFactsTest extends TestCase {

	/**
	 * The app config, in memory.
	 *
	 * @var array<string, string>
	 */
	private array $stored = [];

	/**
	 * The facts over an in-memory app config.
	 *
	 * @return GitHubAppConnectionFacts
	 */
	private function facts(): GitHubAppConnectionFacts {
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => ($this->stored[$app . '/' . $key] ?? $default)
		);
		$config->method('setAppValue')->willReturnCallback(
			function (string $app, string $key, string $value): void {
				$this->stored[$app . '/' . $key] = $value;
			}
		);

		return new GitHubAppConnectionFacts(config: $config);
	}//end facts()

	/**
	 * Nothing stored reads as no facts.
	 *
	 * @return void
	 */
	public function testNothingStoredReadsEmpty(): void {
		self::assertSame([], $this->facts()->read());
	}//end testNothingStoredReadsEmpty()

	/**
	 * Remembered facts are stored under integriq/github_app_connection and read back.
	 *
	 * @return void
	 */
	public function testRememberedFactsReadBack(): void {
		$facts = ['appId' => '123', 'slug' => 'conduction-sync', 'installationId' => '456'];
		$this->facts()->remember($facts);

		self::assertArrayHasKey('integriq/' . GitHubAppConnectionFacts::KEY, $this->stored);
		self::assertSame($facts, $this->facts()->read());
	}//end testRememberedFactsReadBack()

	/**
	 * Numbers read back as strings; a nested value reads as an empty string,
	 * so a stored structure can never surface as anything but a plain fact.
	 *
	 * @return void
	 */
	public function testValuesReadBackAsStringsOnly(): void {
		$this->stored['integriq/' . GitHubAppConnectionFacts::KEY] = '{"appId":123,"active":true,"owner":{"login":"x"},"note":null}';

		self::assertSame(['appId' => '123', 'active' => '1', 'owner' => '', 'note' => ''], $this->facts()->read());
	}//end testValuesReadBackAsStringsOnly()

	/**
	 * A stored value that is not a JSON object reads as no facts.
	 *
	 * @return void
	 */
	public function testAMalformedValueReadsEmpty(): void {
		foreach (['not json', '"a string"', '42'] as $value) {
			$this->stored['integriq/' . GitHubAppConnectionFacts::KEY] = $value;
			self::assertSame([], $this->facts()->read(), $value);
		}
	}//end testAMalformedValueReadsEmpty()
}//end class

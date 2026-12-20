<?php

/**
 * The test-only API root override of the GitHub adapter factory.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\IssueTrackerSync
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

namespace OCA\Integriq\Tests\Unit\Service\IssueTrackerSync;

use OCA\Integriq\Service\IssueTrackerSync\GitHubAdapterFactory;
use OCA\Integriq\Service\GitHubApp\GitHubAppCredentialReader;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * A mock of the GitHub API is reachable only on this machine: the App's installation token must
 * never be sent elsewhere through the override.
 *
 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
 */
final class GitHubAdapterFactoryTest extends TestCase {
	/**
	 * A factory whose config.php holds the given override.
	 *
	 * @param string|null     $override The configured value, or null for no configuration at all.
	 * @param LoggerInterface $logger   The run log.
	 *
	 * @return GitHubAdapterFactory
	 */
	private function factory(?string $override, LoggerInterface $logger): GitHubAdapterFactory {
		$config = null;
		if ($override !== null) {
			$config = $this->createMock(originalClassName: IConfig::class);
			$config->method('getSystemValueString')
				->with(GitHubAdapterFactory::API_BASE_OVERRIDE_KEY, '')
				->willReturn($override);
		}

		return new GitHubAdapterFactory(
			credentials: new GitHubAppCredentialReader(container: $this->createMock(originalClassName: ContainerInterface::class)),
			logger: $logger,
			config: $config
		);
	}//end factory()

	/**
	 * Without configuration, or with an empty value, the adapter talks to GitHub itself.
	 *
	 * @return void
	 */
	public function testWithoutAnOverrideTheRealApiIsUsed(): void {
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->never())->method('warning');

		$this->assertSame(expected: 'https://api.github.com', actual: $this->factory(override: null, logger: $logger)->apiBase());
		$this->assertSame(expected: 'https://api.github.com', actual: $this->factory(override: '  ', logger: $logger)->apiBase());
	}//end testWithoutAnOverrideTheRealApiIsUsed()

	/**
	 * A mock on a loopback host is used, without its trailing slash.
	 *
	 * @return void
	 */
	public function testALoopbackMockIsUsed(): void {
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->never())->method('warning');

		$cases = [
			'http://127.0.0.1:8089/'    => 'http://127.0.0.1:8089',
			'http://localhost:8089/api' => 'http://localhost:8089/api',
			'https://[::1]:8443'        => 'https://[::1]:8443',
		];
		foreach ($cases as $override => $expected) {
			$this->assertSame(expected: $expected, actual: $this->factory(override: $override, logger: $logger)->apiBase());
		}
	}//end testALoopbackMockIsUsed()

	/**
	 * Another host, another scheme or credentials in the URL are ignored with a warning that does not
	 * repeat the configured value.
	 *
	 * @return void
	 */
	public function testAnythingElseIsIgnoredWithAWarning(): void {
		$overrides = ['https://mock.example.org', 'ftp://127.0.0.1', 'http://user:pass@localhost:8089', 'http://localhost.example.org', 'not a url'];
		foreach ($overrides as $override) {
			$logger = $this->createMock(originalClassName: LoggerInterface::class);
			$logger->expects($this->once())
				->method('warning')
				->with($this->logicalNot(constraint: $this->stringContains(string: $override)));

			$actual = $this->factory(override: $override, logger: $logger)->apiBase();
			$this->assertSame(expected: 'https://api.github.com', actual: $actual, message: $override);
		}
	}//end testAnythingElseIsIgnoredWithAWarning()
}//end class

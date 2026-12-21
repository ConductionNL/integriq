<?php

/**
 * Tests for the polling run and the broker read of the GitHub App credential.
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
use OCA\Integriq\Service\IssueTrackerSync\InboundIssueSync;
use OCA\Integriq\Service\IssueTrackerSync\IssueCaseMapper;
use OCA\Integriq\Service\IssueTrackerSync\IssueCaseStore;
use OCA\Integriq\Service\IssueTrackerSync\IssuePoller;
use OCA\Integriq\Service\IssueTrackerSync\IssuePollRunner;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncSettings;
use OCA\Integriq\Service\IssueTrackerSync\PollCursors;
use OCA\Integriq\Service\IssueTrackerSync\ProcessedDeliveries;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * REQ-ITS-002 and REQ-ITS-004: the App credential comes from the broker, and a run without scope
 * or credential makes no GitHub call.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
 */
final class IssuePollRunnerTest extends TestCase {
	use SyncStateDoubles;

	/**
	 * A runner over a stored configuration and a container whose broker answers with a secret.
	 *
	 * @param string          $config The stored configuration JSON.
	 * @param LoggerInterface $logger The logger.
	 * @param mixed           $secret What the broker answers, or a Throwable it throws.
	 *
	 * @return IssuePollRunner
	 */
	private function runner(string $config, LoggerInterface $logger, mixed $secret=null): IssuePollRunner {
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueString')->willReturn($config);

		$appConfig->expects($this->never())->method('setValueString');
		$poller = new IssuePoller(
			inbound: new InboundIssueSync(
				store: $this->createMock(originalClassName: IssueCaseStore::class),
				mapper: new IssueCaseMapper(),
				deliveries: new ProcessedDeliveries(cacheFactory: $this->createMock(originalClassName: ICacheFactory::class)),
				state: $this->syncState(),
			),
			cursors: new PollCursors(appConfig: $appConfig),
			logger: $logger
		);

		return new IssuePollRunner(
			settings: new IssueSyncSettings(appConfig: $appConfig),
			adapters: new GitHubAdapterFactory(credentials: new GitHubAppCredentialReader(container: $this->container(secret: $secret)), logger: $logger),
			poller: $poller
		);
	}//end runner()

	/**
	 * A container holding a broker that answers with a secret.
	 *
	 * @param mixed $secret The secret, or a Throwable to throw.
	 *
	 * @return ContainerInterface
	 */
	private function container(mixed $secret): ContainerInterface {
		$broker = new class($secret) {
			/**
			 * Constructor.
			 *
			 * @param mixed $secret The answer.
			 */
			public function __construct(private readonly mixed $secret) {
			}//end __construct()

			/**
			 * The broker's resolve call.
			 *
			 * @param string $id    The credential id.
			 * @param string $appId The calling app.
			 *
			 * @return mixed
			 */
			public function resolveInjectable(string $id, string $appId): mixed {
				if ($this->secret instanceof \Throwable) {
					throw $this->secret;
				}

				return $this->secret;
			}//end resolveInjectable()
		};
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturn($broker);

		return $container;
	}//end container()

	/**
	 * Nothing in scope: no log, no call.
	 *
	 * @return void
	 */
	public function testNothingInScopeDoesNothing(): void {
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->never())->method('warning');

		$this->assertSame(expected: [], actual: $this->runner(config: '{}', logger: $logger)->run());
	}//end testNothingInScopeDoesNothing()

	/**
	 * A scope without a credential logs why and skips the poll.
	 *
	 * @return void
	 */
	public function testAScopeWithoutACredentialIsSkippedWithAReason(): void {
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->stringContains(string: 'no GitHub App credential'));

		$this->assertSame(expected: [], actual: $this->runner(config: '{"repositories":["example-org/example-repo"]}', logger: $logger)->run());
	}//end testAScopeWithoutACredentialIsSkippedWithAReason()

	/**
	 * A personal access token in the broker is refused before any GitHub call, and the log names
	 * the rule, never the token.
	 *
	 * @return void
	 */
	public function testAPersonalTokenInTheBrokerIsRefusedWithoutEcho(): void {
		$secret = json_encode(['appId' => 1, 'installationId' => 2, 'privateKeyPem' => 'ghp_exampleexampleexample']);
		$logged = [];
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->method('error')->willReturnCallback(
			function (string $message) use (&$logged): void {
				$logged[] = $message;
			}
		);

		$config = '{"repositories":["example-org/example-repo"],"credentialId":"cred-1"}';
		$this->assertSame(expected: [], actual: $this->runner(config: $config, logger: $logger, secret: $secret)->run());
		$this->assertCount(expectedCount: 1, haystack: $logged);
		$this->assertStringContainsString(needle: 'personal access token is not accepted', haystack: $logged[0]);
		$this->assertStringNotContainsString(needle: 'ghp_', haystack: $logged[0]);
	}//end testAPersonalTokenInTheBrokerIsRefusedWithoutEcho()

	/**
	 * The broker's own failure is named by class only.
	 *
	 * @return void
	 */
	public function testABrokerFailureIsNamedByClassOnly(): void {
		$reader = new GitHubAppCredentialReader(container: $this->container(secret: new RuntimeException('secret detail')));

		$this->expectException(exception: RuntimeException::class);
		$this->expectExceptionMessage(message: 'could not be read (RuntimeException)');
		$reader->read(credentialId: 'cred-1');
	}//end testABrokerFailureIsNamedByClassOnly()

	/**
	 * The stored JSON decodes with numeric ids, and a missing field is refused.
	 *
	 * @return void
	 */
	public function testTheCredentialDecodesAndRefusesAMissingField(): void {
		$this->assertSame(
			expected: ['appId' => '1', 'installationId' => '2', 'privateKeyPem' => 'pem'],
			actual: GitHubAppCredentialReader::decode(secret: '{"appId":1,"installationId":"2","privateKeyPem":"pem"}')
		);

		$this->expectException(exception: RuntimeException::class);
		$this->expectExceptionMessage(message: 'has no privateKeyPem');
		GitHubAppCredentialReader::decode(secret: '{"appId":1,"installationId":2}');
	}//end testTheCredentialDecodesAndRefusesAMissingField()
}//end class

<?php

/**
 * Tests for disconnecting the GitHub App.
 *
 * @category Tests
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
use OCA\Integriq\Service\GitHubApp\GitHubAppCredentialStore;
use OCA\Integriq\Service\GitHubApp\GitHubAppDisconnect;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Each step of the disconnect: facts, the sync's stale pointer, the broker credential, the GitHub link.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010
 */
final class GitHubAppDisconnectTest extends TestCase {
	/**
	 * In-memory app config.
	 *
	 * @var array<string, string>
	 */
	private array $values = [];

	/**
	 * The broker the store reaches.
	 *
	 * @var GitHubAppFakeBroker
	 */
	private GitHubAppFakeBroker $broker;

	/**
	 * A connected App, a sync pointing at it and the credential in the broker.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->broker = new GitHubAppFakeBroker();
		$this->broker->secrets['cred-1'] = '{"appId":"42"}';
		$this->values['github_app_connection'] = json_encode(
			['credentialId' => 'cred-1', 'appId' => '42', 'slug' => 'my-app', 'owner' => 'ConductionNL', 'ownerType' => 'Organization']
		);
		$this->values['issue_tracker_sync'] = json_encode(['credentialId' => 'cred-1', 'repositories' => ['a/b']]);
	}//end setUp()

	/**
	 * Disconnecting clears the facts and the sync's pointer, removes the credential and links the App's page.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/github-app-connection/spec.md#scenario-disconnect-clears-every-step
	 */
	public function testDisconnectClearsEveryStep(): void {
		$answer = $this->disconnect()->disconnect();

		$this->assertSame(expected: true, actual: $answer['disconnected']);
		$this->assertSame(expected: true, actual: $answer['credentialRemoved']);
		$this->assertSame(expected: 'https://github.com/organizations/ConductionNL/settings/apps/my-app', actual: $answer['appSettingsUrl']);
		$this->assertArrayNotHasKey(key: 'github_app_connection', array: $this->values);
		$this->assertSame(expected: ['repositories' => ['a/b']], actual: json_decode($this->values['issue_tracker_sync'], true));
		$this->assertSame(expected: [['cred-1', 'personal']], actual: $this->broker->forgotten);
	}//end testDisconnectClearsEveryStep()

	/**
	 * A sync that names another credential keeps it.
	 *
	 * @return void
	 */
	public function testASyncOnAnotherCredentialIsKept(): void {
		$this->values['issue_tracker_sync'] = json_encode(['credentialId' => 'hand-picked']);

		$this->disconnect()->disconnect();

		$this->assertSame(expected: ['credentialId' => 'hand-picked'], actual: json_decode($this->values['issue_tracker_sync'], true));
	}//end testASyncOnAnotherCredentialIsKept()

	/**
	 * When the broker refuses, integriq's own values are still cleared and the answer says why.
	 *
	 * @return void
	 */
	public function testABrokerRefusalStillClearsIntegriq(): void {
		$this->broker->refuse = true;

		$answer = $this->disconnect()->disconnect();

		$this->assertSame(expected: false, actual: $answer['credentialRemoved']);
		$this->assertStringContainsString(needle: 'refused to remove', haystack: $answer['brokerMessage']);
		$this->assertArrayNotHasKey(key: 'github_app_connection', array: $this->values);
		$this->assertSame(expected: ['repositories' => ['a/b']], actual: json_decode($this->values['issue_tracker_sync'], true));
	}//end testABrokerRefusalStillClearsIntegriq()

	/**
	 * A broker without forget() is reported, not fatal.
	 *
	 * @return void
	 */
	public function testABrokerWithoutForgetIsReported(): void {
		$answer = $this->disconnect(broker: new \stdClass())->disconnect();

		$this->assertSame(expected: false, actual: $answer['credentialRemoved']);
		$this->assertStringContainsString(needle: 'cannot remove', haystack: $answer['brokerMessage']);
		$this->assertArrayNotHasKey(key: 'github_app_connection', array: $this->values);
	}//end testABrokerWithoutForgetIsReported()

	/**
	 * Nothing connected: nothing to remove, the answer still succeeds.
	 *
	 * @return void
	 */
	public function testNothingConnectedIsANoOp(): void {
		$this->values = [];

		$answer = $this->disconnect()->disconnect();

		$this->assertSame(expected: true, actual: $answer['credentialRemoved']);
		$this->assertSame(expected: '', actual: $answer['appSettingsUrl']);
		$this->assertSame(expected: [], actual: $this->broker->forgotten);
	}//end testNothingConnectedIsANoOp()

	/**
	 * The App's settings page follows the owner type; an unknown type links the App's public page.
	 *
	 * @return void
	 */
	public function testTheSettingsPageFollowsTheOwnerType(): void {
		$this->assertSame(
			expected: 'https://github.com/settings/apps/my-app',
			actual: GitHubAppDisconnect::appSettingsUrl(facts: ['slug' => 'my-app', 'owner' => 'ruben', 'ownerType' => 'User'])
		);
		$this->assertSame(
			expected: 'https://github.com/apps/my-app',
			actual: GitHubAppDisconnect::appSettingsUrl(facts: ['slug' => 'my-app', 'owner' => 'ruben'])
		);
		$this->assertSame(expected: '', actual: GitHubAppDisconnect::appSettingsUrl(facts: ['appId' => '42']));
	}//end testTheSettingsPageFollowsTheOwnerType()

	/**
	 * The service over in-memory config and the given broker.
	 *
	 * @param object|null $broker The broker; null for the fake.
	 *
	 * @return GitHubAppDisconnect
	 */
	private function disconnect(?object $broker=null): GitHubAppDisconnect {
		$config = $this->createMock(originalClassName: IConfig::class);
		$config->method('getAppValue')->willReturnCallback(fn (string $app, string $key, string $default=''): string => ($this->values[$key] ?? $default));
		$config->method('setAppValue')->willReturnCallback(function (string $app, string $key, string $value): void {
			$this->values[$key] = $value;
		});
		$config->method('deleteAppValue')->willReturnCallback(function (string $app, string $key): void {
			unset($this->values[$key]);
		});
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturn($broker ?? $this->broker);

		return new GitHubAppDisconnect(
			facts: new GitHubAppConnectionFacts(config: $config),
			store: new GitHubAppCredentialStore(container: $container),
			config: $config
		);
	}//end disconnect()
}//end class

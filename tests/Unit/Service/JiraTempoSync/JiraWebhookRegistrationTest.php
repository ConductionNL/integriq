<?php

/**
 * The Jira webhook registration follows the settings.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\JiraTempoSync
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

namespace OCA\Integriq\Tests\Unit\Service\JiraTempoSync;

use OCA\Integriq\Service\JiraTempoSync\JiraWebhookRegistration;
use OCA\Integriq\Service\JiraTempoSync\JiraWebhookSecret;
use OCA\Integriq\Service\JiraTempoSync\SyncSettings;
use OCP\IAppConfig;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

/**
 * REQ-JTS-008, task 3.4c: on enable the webhook is registered once with the
 * events, the project filter and the secret; a changed setting replaces it;
 * switching off removes it.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
 */
class JiraWebhookRegistrationTest extends TestCase {
	/**
	 * The app config.
	 *
	 * @var array<string, string>
	 */
	private array $config = [];

	/**
	 * Enabled, real run, two projects (out of order), a secret.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->settings(enabled: true, dryRun: false, projects: ['DEF', 'ABC']);
	}//end setUp()

	/**
	 * Enabling registers the webhook once and keeps its id, not the secret.
	 *
	 * @return void
	 */
	public function testEnablingRegistersTheWebhookOnce(): void {
		$writer = new ScriptedSourceReader(answers: [ScriptedSourceReader::ok(body: ['self' => 'https://example.atlassian.net/rest/webhooks/1.0/webhook/77'])]);

		self::assertSame(expected: ['outcome' => 'registered'], actual: $this->registration(writer: $writer)->ensure());
		self::assertCount(expectedCount: 1, haystack: $writer->calls);
		$call = $writer->calls[0];
		self::assertSame(expected: ['jira-cloud', '/rest/webhooks/1.0/webhook', 'POST'], actual: [$call['slug'], $call['endpoint'], $call['method']]);
		self::assertSame(expected: 'https://cloud.example/index.php/apps/integriq/api/jira-tempo-sync/webhook', actual: $call['body']['url']);
		self::assertSame(expected: JiraWebhookRegistration::EVENTS, actual: $call['body']['events']);
		self::assertSame(expected: 'project in ("ABC", "DEF")', actual: $call['body']['filters']['issue-related-events-section']);
		self::assertSame(expected: 'test-secret', actual: $call['body']['secret']);
		$kept = json_decode($this->config[JiraWebhookRegistration::STATE_KEY], true);
		self::assertSame(expected: '77', actual: $kept['id']);
		self::assertStringNotContainsString(needle: 'test-secret', haystack: $this->config[JiraWebhookRegistration::STATE_KEY]);

		$again = new ScriptedSourceReader(answers: []);
		self::assertSame(expected: ['outcome' => 'kept'], actual: $this->registration(writer: $again)->ensure());
		self::assertSame(expected: [], actual: $again->calls);
	}//end testEnablingRegistersTheWebhookOnce()

	/**
	 * A changed project list removes the old webhook and registers a new one.
	 *
	 * @return void
	 */
	public function testAChangedSettingReplacesTheWebhook(): void {
		$this->registration(writer: new ScriptedSourceReader(answers: [ScriptedSourceReader::ok(body: ['self' => 'https://x/rest/webhooks/1.0/webhook/77'])]))->ensure();
		$this->settings(enabled: true, dryRun: false, projects: ['ABC']);

		$writer = new ScriptedSourceReader(
			answers: [
				ScriptedSourceReader::ok(body: []),
				ScriptedSourceReader::ok(body: ['self' => 'https://x/rest/webhooks/1.0/webhook/78']),
			]
		);
		self::assertSame(expected: ['outcome' => 'registered'], actual: $this->registration(writer: $writer)->ensure());
		self::assertSame(expected: ['DELETE', '/rest/webhooks/1.0/webhook/77'], actual: [$writer->calls[0]['method'], $writer->calls[0]['endpoint']]);
		self::assertSame(expected: 'project in ("ABC")', actual: $writer->calls[1]['body']['filters']['issue-related-events-section']);
		self::assertSame(expected: '78', actual: json_decode($this->config[JiraWebhookRegistration::STATE_KEY], true)['id']);
	}//end testAChangedSettingReplacesTheWebhook()

	/**
	 * Switching off, or back to a dry run, removes the webhook; a refused removal keeps the id for the next pass.
	 *
	 * @return void
	 */
	public function testSwitchingOffRemovesTheWebhook(): void {
		$this->registration(writer: new ScriptedSourceReader(answers: [ScriptedSourceReader::ok(body: ['self' => 'https://x/rest/webhooks/1.0/webhook/77'])]))->ensure();
		$this->settings(enabled: true, dryRun: true, projects: ['ABC']);

		$refused = new ScriptedSourceReader(answers: [['status' => 500, 'body' => [], 'retryAfter' => null, 'error' => 'The source answered HTTP 500.']]);
		self::assertSame(expected: 'remove-failed', actual: $this->registration(writer: $refused)->ensure()['outcome']);
		self::assertSame(expected: '77', actual: json_decode($this->config[JiraWebhookRegistration::STATE_KEY], true)['id']);

		$this->settings(enabled: false, dryRun: false, projects: ['ABC']);
		$writer = new ScriptedSourceReader(answers: [ScriptedSourceReader::ok(body: [])]);
		self::assertSame(expected: ['outcome' => 'removed'], actual: $this->registration(writer: $writer)->ensure());
		self::assertSame(expected: 'DELETE', actual: $writer->calls[0]['method']);
		self::assertSame(expected: [], actual: json_decode($this->config[JiraWebhookRegistration::STATE_KEY], true));

		$none = new ScriptedSourceReader(answers: []);
		self::assertSame(expected: ['outcome' => 'absent'], actual: $this->registration(writer: $none)->ensure());
		self::assertSame(expected: [], actual: $none->calls);
	}//end testSwitchingOffRemovesTheWebhook()

	/**
	 * Without a readable secret, or when Jira answers no id, nothing is kept.
	 *
	 * @return void
	 */
	public function testNoSecretAndNoIdKeepNothing(): void {
		$writer = new ScriptedSourceReader(answers: []);
		self::assertSame(expected: ['outcome' => 'no-secret'], actual: $this->registration(writer: $writer, secret: '')->ensure());
		self::assertSame(expected: [], actual: $writer->calls);

		$noId = new ScriptedSourceReader(answers: [ScriptedSourceReader::ok(body: ['name' => 'x'])]);
		self::assertSame(expected: 'register-failed', actual: $this->registration(writer: $noId)->ensure()['outcome']);
		self::assertArrayNotHasKey(key: JiraWebhookRegistration::STATE_KEY, array: $this->config);
	}//end testNoSecretAndNoIdKeepNothing()

	/**
	 * Store the sync settings.
	 *
	 * @param bool         $enabled  Enabled.
	 * @param bool         $dryRun   Dry run.
	 * @param list<string> $projects Project keys.
	 *
	 * @return void
	 */
	private function settings(bool $enabled, bool $dryRun, array $projects): void {
		$this->config[SyncSettings::SETTINGS_KEY] = (string)json_encode(
			['enabled' => $enabled, 'dryRun' => $dryRun, 'projects' => $projects, 'webhookSecret' => 'credential-1']
		);
	}//end settings()

	/**
	 * A registration over in-memory config.
	 *
	 * @param ScriptedSourceReader $writer The scripted Jira answers.
	 * @param string               $secret The secret the broker answers.
	 *
	 * @return JiraWebhookRegistration The registration.
	 */
	private function registration(ScriptedSourceReader $writer, string $secret='test-secret'): JiraWebhookRegistration {
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default=''): string => ($this->config[$key] ?? $default)
		);
		$appConfig->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->config[$key] = $value;
				return true;
			}
		);

		$secrets = $this->createMock(originalClassName: JiraWebhookSecret::class);
		$secrets->method('secret')->willReturn($secret);

		$urls = $this->createMock(originalClassName: IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route): string => ($route === 'integriq.jiraWebhook.receive') ? 'https://cloud.example/index.php/apps/integriq/api/jira-tempo-sync/webhook' : ''
		);

		return new JiraWebhookRegistration(
			settings: new SyncSettings(appConfig: $appConfig),
			secrets: $secrets,
			writer: $writer,
			appConfig: $appConfig,
			urls: $urls
		);
	}//end registration()
}//end class

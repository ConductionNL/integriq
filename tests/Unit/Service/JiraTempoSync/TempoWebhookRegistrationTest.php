<?php

/**
 * Tempo webhook subscriptions follow the settings.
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

use OCA\Integriq\Service\JiraTempoSync\SyncSettings;
use OCA\Integriq\Service\JiraTempoSync\TempoSecretWriter;
use OCA\Integriq\Service\JiraTempoSync\TempoWebhookRegistration;
use OCP\IAppConfig;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

/**
 * REQ-JTS-016, task 3.4d-3: one subscription per worklog event on enable, secrets into the broker only,
 * an inactivated subscription refreshed, all removed on switch-off.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
 */
class TempoWebhookRegistrationTest extends TestCase {
	/**
	 * The receiver url.
	 */
	private const URL = 'https://cloud.example/index.php/apps/integriq/api/jira-tempo-sync/tempo-webhook';

	/**
	 * The app config.
	 *
	 * @var array<string, string>
	 */
	private array $config = [];

	/**
	 * What the secret writer was given.
	 *
	 * @var list<array{0: string, 1: array<string, string>}>
	 */
	private array $written = [];

	/**
	 * Whether the secret writer refuses.
	 *
	 * @var bool
	 */
	private bool $refuseSecrets = false;

	/**
	 * Enabled, real run, a secret credential.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->settings(enabled: true);
	}//end setUp()

	/**
	 * Enabling creates three subscriptions, stores their secrets in the broker only, and keeps them next time.
	 *
	 * @return void
	 */
	public function testEnablingSubscribesEachWorklogEventOnce(): void {
		$writer = new ScriptedSourceReader(answers: [self::created(id: 1), self::created(id: 2), self::created(id: 3)]);

		self::assertSame(expected: ['outcome' => 'registered'], actual: $this->registration(writer: $writer)->ensure());
		self::assertSame(expected: ['worklog.created', 'worklog.updated', 'worklog.deleted'], actual: array_column(array_column($writer->calls, 'body'), 'event'));
		self::assertSame(expected: ['tempo-cloud', '/4/webhooks/subscriptions', 'POST', self::URL], actual: [$writer->calls[0]['slug'], $writer->calls[0]['endpoint'], $writer->calls[0]['method'], $writer->calls[0]['body']['url']]);
		self::assertSame(expected: [['credential-2', ['worklog.created' => 'secret-1', 'worklog.updated' => 'secret-2', 'worklog.deleted' => 'secret-3']]], actual: $this->written);
		self::assertStringNotContainsString(needle: 'secret-', haystack: $this->config[TempoWebhookRegistration::STATE_KEY]);

		$again = new ScriptedSourceReader(answers: [ScriptedSourceReader::ok(body: ['active' => true]), ScriptedSourceReader::ok(body: ['active' => true]), ScriptedSourceReader::ok(body: ['active' => true])]);
		self::assertSame(expected: ['outcome' => 'kept'], actual: $this->registration(writer: $again)->ensure());
		self::assertSame(expected: ['GET', 'GET', 'GET'], actual: array_column($again->calls, 'method'));
	}//end testEnablingSubscribesEachWorklogEventOnce()

	/**
	 * An inactivated subscription is refreshed.
	 *
	 * @return void
	 */
	public function testAnInactiveSubscriptionIsRefreshed(): void {
		$this->keep(ids: ['worklog.created' => '1', 'worklog.updated' => '2', 'worklog.deleted' => '3']);
		$writer = new ScriptedSourceReader(
			answers: [ScriptedSourceReader::ok(body: ['active' => true]), ScriptedSourceReader::ok(body: ['active' => false]), ScriptedSourceReader::ok(body: [])]
		);

		self::assertSame(expected: ['outcome' => 'refreshed'], actual: $this->registration(writer: $writer)->ensure());
		self::assertSame(expected: ['PATCH', '/4/webhooks/subscriptions/2/refresh'], actual: [$writer->calls[2]['method'], $writer->calls[2]['endpoint']]);
	}//end testAnInactiveSubscriptionIsRefreshed()

	/**
	 * Switching off removes every subscription; a refused removal keeps its id for the next pass.
	 *
	 * @return void
	 */
	public function testSwitchingOffRemovesTheSubscriptions(): void {
		$this->keep(ids: ['worklog.created' => '1', 'worklog.updated' => '2', 'worklog.deleted' => '3']);
		$this->settings(enabled: false);
		$writer = new ScriptedSourceReader(
			answers: [
				ScriptedSourceReader::ok(body: []),
				['status' => 500, 'body' => [], 'retryAfter' => null, 'error' => 'The source answered HTTP 500.'],
				['status' => 404, 'body' => [], 'retryAfter' => null, 'error' => 'The source answered HTTP 404.'],
			]
		);

		self::assertSame(expected: 'remove-failed', actual: $this->registration(writer: $writer)->ensure()['outcome']);
		self::assertSame(expected: ['DELETE', 'DELETE', 'DELETE'], actual: array_column($writer->calls, 'method'));
		self::assertSame(expected: ['worklog.updated' => '2'], actual: json_decode($this->config[TempoWebhookRegistration::STATE_KEY], true)['ids']);

		self::assertSame(expected: ['outcome' => 'removed'], actual: $this->registration(writer: new ScriptedSourceReader(answers: []))->ensure());
		self::assertSame(expected: ['outcome' => 'absent'], actual: $this->registration(writer: new ScriptedSourceReader(answers: []))->ensure());
	}//end testSwitchingOffRemovesTheSubscriptions()

	/**
	 * A failed create or a refused secret write leaves state the next pass cleans up and retries.
	 *
	 * @return void
	 */
	public function testFailuresAreRetriedNextPass(): void {
		$failed = new ScriptedSourceReader(answers: [self::created(id: 1), ScriptedSourceReader::ok(body: ['id' => 2])]);
		self::assertSame(expected: 'register-failed', actual: $this->registration(writer: $failed)->ensure()['outcome']);
		self::assertSame(expected: [], actual: $this->written);

		$this->refuseSecrets = true;
		$retry = new ScriptedSourceReader(answers: [ScriptedSourceReader::ok(body: []), self::created(id: 4), self::created(id: 5), self::created(id: 6)]);
		self::assertSame(expected: ['outcome' => 'secret-store-failed'], actual: $this->registration(writer: $retry)->ensure());
		self::assertSame(expected: ['DELETE', '/4/webhooks/subscriptions/1'], actual: [$retry->calls[0]['method'], $retry->calls[0]['endpoint']]);
		self::assertSame(expected: '', actual: json_decode($this->config[TempoWebhookRegistration::STATE_KEY], true)['url']);
	}//end testFailuresAreRetriedNextPass()

	/**
	 * A create answer.
	 *
	 * @param int $id The subscription id.
	 *
	 * @return array<string, mixed> The answer.
	 */
	private static function created(int $id): array {
		return ScriptedSourceReader::ok(body: ['id' => $id, 'active' => false, 'sharedSecret' => 'secret-'.$id]);
	}//end created()

	/**
	 * Store the sync settings.
	 *
	 * @param bool $enabled Whether the sync is enabled.
	 *
	 * @return void
	 */
	private function settings(bool $enabled): void {
		$this->config[SyncSettings::SETTINGS_KEY] = (string) json_encode(['enabled' => $enabled, 'dryRun' => false, 'tempoWebhookSecret' => 'credential-2']);
	}//end settings()

	/**
	 * Keep subscriptions as an earlier pass would.
	 *
	 * @param array<string, string> $ids Event => id.
	 *
	 * @return void
	 */
	private function keep(array $ids): void {
		$this->config[TempoWebhookRegistration::STATE_KEY] = (string) json_encode(['url' => self::URL, 'ids' => $ids]);
	}//end keep()

	/**
	 * The registration over in-memory config.
	 *
	 * @param ScriptedSourceReader $writer The recorded Tempo answers.
	 *
	 * @return TempoWebhookRegistration The registration.
	 */
	private function registration(ScriptedSourceReader $writer): TempoWebhookRegistration {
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
		$secrets = $this->createMock(originalClassName: TempoSecretWriter::class);
		$secrets->method('write')->willReturnCallback(
			function (string $credentialId, array $secrets): bool {
				if ($this->refuseSecrets === true) {
					return false;
				}

				$this->written[] = [$credentialId, $secrets];
				return true;
			}
		);
		$urls = $this->createMock(originalClassName: IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route): string => ($route === TempoWebhookRegistration::ROUTE) ? self::URL : ''
		);

		return new TempoWebhookRegistration(
			settings: new SyncSettings(appConfig: $appConfig),
			writer: $writer,
			secrets: $secrets,
			appConfig: $appConfig,
			urls: $urls
		);
	}//end registration()
}//end class

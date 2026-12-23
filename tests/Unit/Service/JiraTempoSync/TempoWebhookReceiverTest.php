<?php

/**
 * Tempo webhook deliveries re-read their worklog and upsert its time entries.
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

use OCA\Integriq\Service\JiraTempoSync\JiraIds;
use OCA\Integriq\Service\JiraTempoSync\JiraWebhookDeliveries;
use OCA\Integriq\Service\JiraTempoSync\ObjectUpserter;
use OCA\Integriq\Service\JiraTempoSync\PayloadDiff;
use OCA\Integriq\Service\JiraTempoSync\SyncSettings;
use OCA\Integriq\Service\JiraTempoSync\TempoWebhookReceiver;
use OCA\Integriq\Service\SessionlessCredentials;
use OCA\Integriq\Tests\Unit\Service\JiraTempoSync\Doubles\FakeSystemOperation;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * REQ-JTS-016: a signed Tempo delivery re-reads its worklog and upserts it as the polled pass does.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
 */
class TempoWebhookReceiverTest extends TestCase {
	/**
	 * The synthetic shared secret.
	 */
	private const SECRET = 'tempo-test-secret';

	/**
	 * The synthetic timestamp header.
	 */
	private const STAMP = '2026-12-20T15:03:35.786Z';

	/**
	 * App config values.
	 *
	 * @var array<string, string>
	 */
	private array $config = [];

	/**
	 * Delivery ids seen.
	 *
	 * @var array<string, int>
	 */
	private array $seen = [];

	/**
	 * Objects written, by uuid.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $store = [];

	/**
	 * Whether every write throws.
	 *
	 * @var bool
	 */
	private bool $failWrites = false;

	/**
	 * Enabled, real run, secret registered.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->config[SyncSettings::SETTINGS_KEY] = (string) json_encode(
			['enabled' => true, 'dryRun' => false, 'userMap' => ['acc-1' => 'alice'], 'tempoWebhookSecret' => 'credential-2']
		);
	}//end setUp()

	/**
	 * A signed delivery writes the worklog's entry once; the same event again is a repeat; a new event over the same data changes nothing.
	 *
	 * @return void
	 */
	public function testASignedDeliveryWritesTheEntryOnce(): void {
		$entryId = (new JiraIds())->uuid(kind: 'worklog', ident: '4242');

		$first = $this->receiver(reader: self::worklogReader())->receive(body: self::body(eventId: 'e-1'), headers: self::signed(body: self::body(eventId: 'e-1')));
		$again = $this->receiver(reader: self::worklogReader())->receive(body: self::body(eventId: 'e-1'), headers: self::signed(body: self::body(eventId: 'e-1')));
		$later = $this->receiver(reader: self::worklogReader())->receive(body: self::body(eventId: 'e-2'), headers: self::signed(body: self::body(eventId: 'e-2')));

		self::assertSame(expected: ['status' => 200, 'outcome' => 'created'], actual: $first);
		self::assertSame(expected: (new JiraIds())->uuid(kind: 'case', ident: '10001'), actual: $this->store[$entryId]['domainObjectRef']);
		self::assertSame(expected: ['status' => 200, 'outcome' => 'repeat'], actual: $again);
		self::assertSame(expected: ['status' => 200, 'outcome' => 'unchanged'], actual: $later);
	}//end testASignedDeliveryWritesTheEntryOnce()

	/**
	 * Refusals and non-reads, each before anything is read from Tempo.
	 *
	 * @return void
	 */
	public function testRefusalsReadNothing(): void {
		$reader = new ScriptedSourceReader(answers: []);
		$body   = self::body(eventId: 'e-1');

		self::assertSame(expected: 'refused', actual: $this->receiver(reader: $reader)->receive(body: $body, headers: ['Tempo-Timestamp' => self::STAMP, 'Tempo-Signature' => 'bad'])['outcome']);
		$plan = '{"eventId":"e-9","eventType":"plan.created","payload":{"id":1}}';
		self::assertSame(expected: ['status' => 202, 'outcome' => 'ignored'], actual: $this->receiver(reader: $reader)->receive(body: $plan, headers: self::signed(body: $plan)));
		$deleted = '{"eventId":"e-8","eventType":"worklog.deleted","payload":{"tempoWorklogId":4242}}';
		self::assertSame(expected: ['status' => 202, 'outcome' => 'reconcile'], actual: $this->receiver(reader: $reader)->receive(body: $deleted, headers: self::signed(body: $deleted)));
		self::assertSame(expected: [], actual: $reader->calls);

		$this->config[SyncSettings::SETTINGS_KEY] = (string) json_encode(['enabled' => false]);
		self::assertSame(expected: ['status' => 404, 'outcome' => 'disabled'], actual: $this->receiver(reader: $reader)->receive(body: $body, headers: self::signed(body: $body)));
	}//end testRefusalsReadNothing()

	/**
	 * On an OpenRegister without the sessionless API (2.2.0-beta.6 on) a correctly signed delivery is refused with 401, and nothing is read.
	 *
	 * @return void
	 */
	public function testWithoutOpenRegistersSessionlessApiADeliveryIsRefused(): void {
		$reader = new ScriptedSourceReader(answers: []);
		$body   = self::body(eventId: 'e-1');

		$answer = $this->receiver(reader: $reader, credentialsClass: FakeSystemOperation::ABSENT_CLASS)->receive(body: $body, headers: self::signed(body: $body));

		self::assertSame(expected: ['status' => 401, 'outcome' => 'refused'], actual: $answer);
		self::assertSame(expected: [], actual: $reader->calls);
		self::assertSame(expected: [], actual: $this->store);
	}//end testWithoutOpenRegistersSessionlessApiADeliveryIsRefused()

	/**
	 * Tempo unreadable is 503 (Tempo retries), a gone worklog 202, a failed write 500.
	 *
	 * @return void
	 */
	public function testTempoAndWriteFailures(): void {
		$body = self::body(eventId: 'e-1');
		$down = new ScriptedSourceReader(answers: [['status' => 500, 'body' => [], 'retryAfter' => null, 'error' => 'The source answered HTTP 500.']]);
		self::assertSame(expected: ['status' => 503, 'outcome' => 'tempo-unreadable'], actual: $this->receiver(reader: $down)->receive(body: $body, headers: self::signed(body: $body)));

		$body = self::body(eventId: 'e-2');
		$gone = new ScriptedSourceReader(answers: [['status' => 404, 'body' => [], 'retryAfter' => null, 'error' => 'The source answered HTTP 404.']]);
		self::assertSame(expected: ['status' => 202, 'outcome' => 'not-visible'], actual: $this->receiver(reader: $gone)->receive(body: $body, headers: self::signed(body: $body)));

		$body             = self::body(eventId: 'e-3');
		$this->failWrites = true;
		self::assertSame(expected: ['status' => 500, 'outcome' => 'failed'], actual: $this->receiver(reader: self::worklogReader())->receive(body: $body, headers: self::signed(body: $body)));
	}//end testTempoAndWriteFailures()

	/**
	 * A worklog.updated delivery body for worklog 4242.
	 *
	 * @param string $eventId The event id.
	 *
	 * @return string The body.
	 */
	private static function body(string $eventId): string {
		return (string) json_encode(['eventId' => $eventId, 'eventType' => 'worklog.updated', 'payload' => ['tempoWorklogId' => 4242]]);
	}//end body()

	/**
	 * The signature headers for a body.
	 *
	 * @param string $body The body.
	 *
	 * @return array<string, string> The headers.
	 */
	private static function signed(string $body): array {
		return ['Tempo-Timestamp' => self::STAMP, 'Tempo-Signature' => hash_hmac('sha256', $body.self::STAMP, self::SECRET)];
	}//end signed()

	/**
	 * Tempo answering the re-read, then Jira answering the issue key lookup.
	 *
	 * @return ScriptedSourceReader The reader.
	 */
	private static function worklogReader(): ScriptedSourceReader {
		$worklog = [
			'tempoWorklogId'   => 4242,
			'issue'            => ['id' => 10001],
			'author'           => ['accountId' => 'acc-1'],
			'timeSpentSeconds' => 5400,
			'billableSeconds'  => 5400,
			'startDate'        => '2026-12-18',
			'description'      => 'Synthetic work',
			'updatedAt'        => '2026-12-20T09:30:00Z',
		];

		return new ScriptedSourceReader(
			answers: [
				ScriptedSourceReader::ok(body: $worklog),
				ScriptedSourceReader::ok(body: ['issues' => [['id' => '10001', 'key' => 'ABC-12']], 'isLast' => true]),
			]
		);
	}//end worklogReader()

	/**
	 * A receiver over in-memory config, cache and store.
	 *
	 * @param ScriptedSourceReader $reader The recorded answers.
	 *
	 * @return TempoWebhookReceiver The receiver.
	 */
	private function receiver(ScriptedSourceReader $reader, string $credentialsClass=SessionlessCredentials::CREDENTIALS_CLASS): TempoWebhookReceiver {
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default=''): string => ($this->config[$key] ?? $default)
		);
		$system = new FakeSystemOperation(secrets: ['credential-2' => self::SECRET]);
		$cache = $this->createMock(originalClassName: ICache::class);
		$cache->method('hasKey')->willReturnCallback(fn (string $key): bool => isset($this->seen[$key]));
		$cache->method('set')->willReturnCallback(
			function (string $key, mixed $value): bool {
				$this->seen[$key] = 1;
				return true;
			}
		);
		$factory = $this->createMock(originalClassName: ICacheFactory::class);
		$factory->method('createDistributed')->willReturn($cache);

		return new TempoWebhookReceiver(
			settings: new SyncSettings(appConfig: $appConfig),
			credentials: $system->credentials(credentialsClass: $credentialsClass),
			deliveries: new JiraWebhookDeliveries(cacheFactory: $factory),
			reader: $reader,
			upserter: $this->upserter(),
			logger: new NullLogger()
		);
	}//end receiver()

	/**
	 * An upserter over the in-memory store.
	 *
	 * @return ObjectUpserter The upserter.
	 */
	private function upserter(): ObjectUpserter {
		$upserter = $this->createMock(originalClassName: ObjectUpserter::class);
		$upserter->method('upsert')->willReturnCallback(
			function (array $target, array $payload): string {
				$dryRun = ($target['dryRun'] ?? true) !== false;
				if ($this->failWrites === true) {
					throw new RuntimeException('write refused');
				}

				$uuid   = (string) $payload['@self']['id'];
				$fields = $payload;
				unset($fields['@self']);
				$change = (new PayloadDiff())->change(stored: ($this->store[$uuid] ?? null), fields: $fields);
				if ($dryRun === false && $change !== PayloadDiff::UNCHANGED) {
					$this->store[$uuid] = array_replace(($this->store[$uuid] ?? []), $fields);
				}

				return $change;
			}
		);

		return $upserter;
	}//end upserter()
}//end class

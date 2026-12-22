<?php

/**
 * The Jira webhook receiver: refuse, dedupe, re-read and upsert, mark deleted.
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

use ArrayObject;
use OCA\Integriq\Service\JiraTempoSync\CaseIndex;
use OCA\Integriq\Service\JiraTempoSync\CaseFollowUps;
use OCA\Integriq\Service\JiraTempoSync\FollowSink;
use OCA\Integriq\Service\JiraTempoSync\JiraCaseRelations;
use OCA\Integriq\Service\JiraTempoSync\JiraCaseRemoval;
use OCA\Integriq\Service\JiraTempoSync\JiraIds;
use OCA\Integriq\Service\JiraTempoSync\JiraIssueCases;
use OCA\Integriq\Service\JiraTempoSync\JiraReconcile;
use OCA\Integriq\Service\JiraTempoSync\JiraWebhookDeliveries;
use OCA\Integriq\Service\JiraTempoSync\JiraWebhookReceiver;
use OCA\Integriq\Service\SessionlessCredentials;
use OCA\Integriq\Tests\Unit\Service\JiraTempoSync\Doubles\FakeSystemOperation;
use OCA\Integriq\Service\JiraTempoSync\ObjectUpserter;
use OCA\Integriq\Service\JiraTempoSync\NoteSink;
use OCA\Integriq\Service\JiraTempoSync\PayloadDiff;
use OCA\Integriq\Service\JiraTempoSync\SyncSettings;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * REQ-JTS-008, task 3.4b: a signed delivery re-reads its issue and upserts the
 * case; an unsigned, forged or repeated one reads and writes nothing; a deleted
 * issue marks its case `removed-in-jira`.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
 */
class JiraWebhookReceiverTest extends TestCase {
	/**
	 * The synthetic secret.
	 */
	private const SECRET = 'test-secret';

	/**
	 * The app config.
	 *
	 * @var array<string, string>
	 */
	private array $config = [];

	/**
	 * The object store.
	 *
	 * @var ArrayObject<string, array<string, mixed>>
	 */
	private ArrayObject $store;

	/**
	 * The delivery ids already seen.
	 *
	 * @var array<string, int>
	 */
	private array $seen = [];

	/**
	 * The notes posted, per case.
	 *
	 * @var ArrayObject<string, list<string>>
	 */
	private ArrayObject $notes;

	/**
	 * Whether the upserter throws.
	 */
	private bool $failWrites = false;

	/**
	 * Follows stored: case, user.
	 *
	 * @var list<array{0: string, 1: string}>
	 */
	private array $followed = [];

	/**
	 * A fresh store per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->store  = new ArrayObject();
		$this->notes  = new ArrayObject();
		$this->config = [
			SyncSettings::SETTINGS_KEY => (string)json_encode(
				[
					'enabled'       => true,
					'dryRun'        => false,
					'site'          => 'https://example.atlassian.net',
					'projects'      => ['ABC'],
					'caseType'      => 'case-type-uuid',
					'userMap'       => ['acc-1' => 'alice'],
					'webhookSecret' => 'credential-1',
				]
			),
		];
	}//end setUp()

	/**
	 * A signed delivery re-reads the issue by id and creates its case; the second delivery of the same change is unchanged.
	 *
	 * @return void
	 */
	public function testASignedDeliveryUpdatesItsCase(): void {
		$reader = self::issueReader();
		$answer = $this->receiver(reader: $reader)->receive(body: self::BODY, headers: ['X-Hub-Signature' => self::sign(body: self::BODY), 'X-Atlassian-Webhook-Identifier' => 'd-1']);

		self::assertSame(expected: ['status' => 200, 'outcome' => PayloadDiff::CREATED], actual: $answer);
		self::assertSame(expected: 'id = 10001', actual: $reader->calls[0]['query']['jql']);
		$caseId = (new JiraIds())->uuid(kind: 'case', ident: '10001');
		self::assertArrayHasKey(key: $caseId, array: $this->store);
		self::assertSame(expected: 'Synthetic issue', actual: $this->store[$caseId]['title']);

		$again = $this->receiver(reader: self::issueReader())->receive(body: self::BODY, headers: ['X-Hub-Signature' => self::sign(body: self::BODY), 'X-Atlassian-Webhook-Identifier' => 'd-2']);
		self::assertSame(expected: ['status' => 200, 'outcome' => PayloadDiff::UNCHANGED], actual: $again);
	}//end testASignedDeliveryUpdatesItsCase()

	/**
	 * REQ-JTS-015: an issue delivery also makes the issue's mapped watchers follow its case.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-watchers-follow-the-case-req-jts-015
	 */
	public function testAnIssueDeliveryMakesTheWatchersFollow(): void {
		$issue                      = self::issue();
		$issue['fields']['watches'] = ['watchCount' => 2];
		$reader                     = new ScriptedSourceReader(
			answers: [
				ScriptedSourceReader::ok(body: ['issues' => [$issue], 'isLast' => true]),
				ScriptedSourceReader::ok(body: []),
				ScriptedSourceReader::ok(body: ['watchers' => [['accountId' => 'acc-1'], ['accountId' => 'acc-ext']]]),
			]
		);

		$answer = $this->receiver(reader: $reader)->receive(body: self::BODY, headers: ['X-Hub-Signature' => self::sign(body: self::BODY), 'X-Atlassian-Webhook-Identifier' => 'd-1']);

		self::assertSame(expected: ['status' => 200, 'outcome' => PayloadDiff::CREATED], actual: $answer);
		self::assertSame(expected: [[(new JiraIds())->uuid(kind: 'case', ident: '10001'), 'alice']], actual: $this->followed);
		self::assertSame(expected: '/rest/api/3/issue/10001/watchers', actual: $reader->calls[2]['endpoint']);
	}//end testAnIssueDeliveryMakesTheWatchersFollow()

	/**
	 * Unsigned, forged and secret-less deliveries are refused and nothing is read or written.
	 *
	 * @return void
	 */
	public function testAnUnsignedOrForgedDeliveryIsRefused(): void {
		$reader = self::issueReader();

		$forged = 'sha256='.hash_hmac('sha256', self::BODY, 'another-secret');
		foreach (['', $forged, 'sha256='.hash_hmac('sha256', self::BODY.' ', self::SECRET)] as $index => $signature) {
			$answer = $this->receiver(reader: $reader)->receive(body: self::BODY, headers: ['X-Hub-Signature' => $signature, 'X-Atlassian-Webhook-Identifier' => 'f-'.$index]);
			self::assertSame(expected: ['status' => 401, 'outcome' => 'refused'], actual: $answer);
		}

		$noSecret = $this->receiver(reader: $reader, secret: '')->receive(body: self::BODY, headers: ['X-Hub-Signature' => self::sign(body: self::BODY), 'X-Atlassian-Webhook-Identifier' => 'f-9']);
		self::assertSame(expected: 401, actual: $noSecret['status']);
		self::assertSame(expected: [], actual: $reader->calls);
		self::assertCount(expectedCount: 0, haystack: $this->store);
		self::assertSame(expected: [], actual: $this->seen);
	}//end testAnUnsignedOrForgedDeliveryIsRefused()

	/**
	 * On an OpenRegister without the sessionless API (2.2.0-beta.6 on) a correctly signed delivery is refused with 401, and nothing is read.
	 *
	 * @return void
	 */
	public function testWithoutOpenRegistersSessionlessApiADeliveryIsRefused(): void {
		$reader  = self::issueReader();
		$headers = ['X-Hub-Signature' => self::sign(body: self::BODY), 'X-Atlassian-Webhook-Identifier' => 'n-1'];

		$answer = $this->receiver(reader: $reader, credentialsClass: FakeSystemOperation::ABSENT_CLASS)->receive(body: self::BODY, headers: $headers);

		self::assertSame(expected: ['status' => 401, 'outcome' => 'refused'], actual: $answer);
		self::assertSame(expected: [], actual: $reader->calls);
		self::assertCount(expectedCount: 0, haystack: $this->store);
		self::assertSame(expected: [], actual: $this->seen);
	}//end testWithoutOpenRegistersSessionlessApiADeliveryIsRefused()

	/**
	 * A retried delivery is acknowledged once more without reading or writing.
	 *
	 * @return void
	 */
	public function testARetriedDeliveryIsHandledOnce(): void {
		$this->receiver(reader: self::issueReader())->receive(body: self::BODY, headers: ['X-Hub-Signature' => self::sign(body: self::BODY), 'X-Atlassian-Webhook-Identifier' => 'd-1']);
		$this->store->exchangeArray([]);

		$reader = self::issueReader();
		$answer = $this->receiver(reader: $reader)->receive(body: self::BODY, headers: ['X-Hub-Signature' => self::sign(body: self::BODY), 'X-Atlassian-Webhook-Identifier' => 'd-1']);

		self::assertSame(expected: ['status' => 200, 'outcome' => 'repeat'], actual: $answer);
		self::assertSame(expected: [], actual: $reader->calls);
		self::assertCount(expectedCount: 0, haystack: $this->store);
	}//end testARetriedDeliveryIsHandledOnce()

	/**
	 * A disabled sync answers 404 before checking anything; a missing delivery id is a 400.
	 *
	 * @return void
	 */
	public function testDisabledAndAnonymousDeliveries(): void {
		$reader = self::issueReader();
		$answer = $this->receiver(reader: $reader)->receive(body: self::BODY, headers: ['X-Hub-Signature' => self::sign(body: self::BODY), 'X-Atlassian-Webhook-Identifier' => ' ']);
		self::assertSame(expected: ['status' => 400, 'outcome' => 'no-delivery-id'], actual: $answer);

		$this->config[SyncSettings::SETTINGS_KEY] = '{"enabled":false}';
		$answer = $this->receiver(reader: $reader)->receive(body: self::BODY, headers: ['X-Hub-Signature' => self::sign(body: self::BODY), 'X-Atlassian-Webhook-Identifier' => 'd-1']);
		self::assertSame(expected: ['status' => 404, 'outcome' => 'disabled'], actual: $answer);
		self::assertSame(expected: [], actual: $reader->calls);
	}//end testDisabledAndAnonymousDeliveries()

	/**
	 * Events the sync does not read, unreadable bodies and non-numeric issue ids are ignored unread.
	 *
	 * @return void
	 */
	public function testOtherEventsAndOddIdsAreIgnored(): void {
		$reader = self::issueReader();
		$bodies = [
			'{"webhookEvent":"sprint_started","sprint":{"id":1}}',
			'not json',
			'{"webhookEvent":"jira:issue_updated","issue":{"id":"1 OR project = X"}}',
		];
		foreach ($bodies as $index => $body) {
			$answer = $this->receiver(reader: $reader)->receive(body: $body, headers: ['X-Hub-Signature' => self::sign(body: $body), 'X-Atlassian-Webhook-Identifier' => 'i-'.$index]);
			self::assertSame(expected: ['status' => 202, 'outcome' => 'ignored'], actual: $answer);
		}

		self::assertSame(expected: [], actual: $reader->calls);
	}//end testOtherEventsAndOddIdsAreIgnored()

	/**
	 * An issue outside the configured projects, or one Jira no longer shows, writes nothing; an unreadable Jira is a 503.
	 *
	 * @return void
	 */
	public function testScopeAndUnreadableJira(): void {
		$other  = new ScriptedSourceReader(answers: [ScriptedSourceReader::ok(body: ['issues' => [self::issue(key: 'XYZ-1')], 'isLast' => true])]);
		$answer = $this->receiver(reader: $other)->receive(body: self::BODY, headers: ['X-Hub-Signature' => self::sign(body: self::BODY), 'X-Atlassian-Webhook-Identifier' => 's-1']);
		self::assertSame(expected: ['status' => 202, 'outcome' => 'out-of-scope'], actual: $answer);

		$gone   = new ScriptedSourceReader(answers: [ScriptedSourceReader::ok(body: ['issues' => [], 'isLast' => true])]);
		$answer = $this->receiver(reader: $gone)->receive(body: self::BODY, headers: ['X-Hub-Signature' => self::sign(body: self::BODY), 'X-Atlassian-Webhook-Identifier' => 's-2']);
		self::assertSame(expected: ['status' => 202, 'outcome' => 'not-visible'], actual: $answer);

		$down   = new ScriptedSourceReader(answers: [['status' => 503, 'body' => [], 'retryAfter' => 30, 'error' => 'Service unavailable']]);
		$answer = $this->receiver(reader: $down)->receive(body: self::BODY, headers: ['X-Hub-Signature' => self::sign(body: self::BODY), 'X-Atlassian-Webhook-Identifier' => 's-3']);
		self::assertSame(expected: ['status' => 503, 'outcome' => 'jira-unreadable'], actual: $answer);
		self::assertCount(expectedCount: 0, haystack: $this->store);
	}//end testScopeAndUnreadableJira()

	/**
	 * REQ-JTS-017: a delivery for a restricted issue writes no case and answers 202 `restricted`.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-restricted-jira-issues-are-held-back-req-jts-017
	 */
	public function testARestrictedIssueWritesNoCase(): void {
		$issue                               = self::issue();
		$issue['fields']['issuerestriction'] = ['issuerestrictions' => ['group' => [['name' => 'directie']]], 'shouldDisplay' => true];
		$reader = new ScriptedSourceReader(answers: [ScriptedSourceReader::ok(body: ['issues' => [$issue], 'isLast' => true])]);

		$answer = $this->receiver(reader: $reader)->receive(body: self::BODY, headers: ['X-Hub-Signature' => self::sign(body: self::BODY), 'X-Atlassian-Webhook-Identifier' => 'r-1']);

		self::assertSame(expected: ['status' => 202, 'outcome' => 'restricted'], actual: $answer);
		self::assertCount(expectedCount: 0, haystack: $this->store);
		self::assertCount(expectedCount: 1, haystack: $reader->calls);
	}//end testARestrictedIssueWritesNoCase()

	/**
	 * A deleted issue marks its stored case `removed-in-jira` and keeps every other property; nothing is read from Jira.
	 *
	 * @return void
	 */
	public function testADeletedIssueMarksItsCase(): void {
		$caseId = (new JiraIds())->uuid(kind: 'case', ident: '10001');
		$this->store[$caseId] = ['title' => 'Kept', 'properties' => [['name' => 'externeSleutel', 'value' => 'ABC-12']]];
		$body   = '{"webhookEvent":"jira:issue_deleted","issue":{"id":"10001"}}';
		$reader = self::issueReader();

		$answer = $this->receiver(reader: $reader)->receive(body: $body, headers: ['X-Hub-Signature' => self::sign(body: $body), 'X-Atlassian-Webhook-Identifier' => 'x-1']);

		self::assertSame(expected: ['status' => 200, 'outcome' => 'removed-in-jira'], actual: $answer);
		self::assertSame(expected: [], actual: $reader->calls);
		self::assertSame(expected: 'Kept', actual: $this->store[$caseId]['title']);
		self::assertSame(
			expected: [['name' => 'externeSleutel', 'value' => 'ABC-12'], ['name' => JiraReconcile::STATUS_FIELD, 'value' => JiraReconcile::REMOVED]],
			actual: $this->store[$caseId]['properties']
		);

		$again = $this->receiver(reader: $reader)->receive(body: $body, headers: ['X-Hub-Signature' => self::sign(body: $body), 'X-Atlassian-Webhook-Identifier' => 'x-2']);
		self::assertSame(expected: ['status' => 200, 'outcome' => 'unchanged'], actual: $again);

		$unknown = '{"webhookEvent":"jira:issue_deleted","issue":{"id":"99999"}}';
		$answer  = $this->receiver(reader: $reader)->receive(body: $unknown, headers: ['X-Hub-Signature' => self::sign(body: $unknown), 'X-Atlassian-Webhook-Identifier' => 'x-3']);
		self::assertSame(expected: ['status' => 202, 'outcome' => 'unknown-case'], actual: $answer);
	}//end testADeletedIssueMarksItsCase()

	/**
	 * A dry run answers the change but writes nothing; a failing write is a 500.
	 *
	 * @return void
	 */
	public function testDryRunAndFailedWrite(): void {
		$settings           = json_decode($this->config[SyncSettings::SETTINGS_KEY], true);
		$settings['dryRun'] = true;
		$this->config[SyncSettings::SETTINGS_KEY] = (string)json_encode($settings);

		$answer = $this->receiver(reader: self::issueReader())->receive(body: self::BODY, headers: ['X-Hub-Signature' => self::sign(body: self::BODY), 'X-Atlassian-Webhook-Identifier' => 'r-1']);
		self::assertSame(expected: ['status' => 200, 'outcome' => PayloadDiff::CREATED], actual: $answer);
		self::assertCount(expectedCount: 0, haystack: $this->store);

		$this->failWrites = true;
		$answer = $this->receiver(reader: self::issueReader())->receive(body: self::BODY, headers: ['X-Hub-Signature' => self::sign(body: self::BODY), 'X-Atlassian-Webhook-Identifier' => 'r-2']);
		self::assertSame(expected: ['status' => 500, 'outcome' => 'failed'], actual: $answer);
	}//end testDryRunAndFailedWrite()

	/**
	 * The synthetic delivery body.
	 */
	private const BODY = '{"webhookEvent":"jira:issue_updated","issue":{"id":"10001","fields":{"summary":"Body text is never used"}}}';

	/**
	 * Sign a body under the test secret.
	 *
	 * @param string $body The body.
	 *
	 * @return string The `X-Hub-Signature` header.
	 */
	private static function sign(string $body): string {
		return 'sha256='.hash_hmac('sha256', $body, self::SECRET);
	}//end sign()

	/**
	 * A synthetic issue.
	 *
	 * @param string $key The issue key.
	 *
	 * @return array<string, mixed> The issue.
	 */
	private static function issue(string $key='ABC-12'): array {
		return [
			'id'     => '10001',
			'key'    => $key,
			'fields' => [
				'summary'   => 'Synthetic issue',
				'updated'   => '2026-12-20T10:00:00.000+0100',
				'issuetype' => ['name' => 'Bug'],
				'status'    => ['statusCategory' => ['key' => 'indeterminate']],
				'assignee'  => ['accountId' => 'acc-1'],
			],
		];
	}//end issue()

	/**
	 * Jira answering the re-read with the synthetic issue.
	 *
	 * @return ScriptedSourceReader The reader.
	 */
	private static function issueReader(): ScriptedSourceReader {
		return new ScriptedSourceReader(answers: [ScriptedSourceReader::ok(body: ['issues' => [self::issue()], 'isLast' => true])]);
	}//end issueReader()

	/**
	 * A receiver over in-memory config, cache and store.
	 *
	 * @param ScriptedSourceReader $reader The recorded Jira answers.
	 * @param string               $secret The secret the broker answers.
	 *
	 * @return JiraWebhookReceiver The receiver.
	 */
	private function receiver(
		ScriptedSourceReader $reader,
		string $secret=self::SECRET,
		string $credentialsClass=SessionlessCredentials::CREDENTIALS_CLASS,
	): JiraWebhookReceiver {
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default=''): string => ($this->config[$key] ?? $default)
		);

		$system = new FakeSystemOperation(secrets: ['credential-1' => $secret]);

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

		$upserter = $this->createMock(originalClassName: ObjectUpserter::class);
		$upserter->method('upsert')->willReturnCallback(
			function (array $target, array $payload): string {
				$dryRun = ($target['dryRun'] ?? true) !== false;
				if ($this->failWrites === true) {
					throw new RuntimeException('write refused');
				}

				$uuid   = (string)$payload['@self']['id'];
				$fields = $payload;
				unset($fields['@self']);
				$change = (new PayloadDiff())->change(stored: ($this->store[$uuid] ?? null), fields: $fields);
				if ($dryRun === false && $change !== PayloadDiff::UNCHANGED) {
					$this->store[$uuid] = array_replace(($this->store[$uuid] ?? []), $fields);
				}

				return $change;
			}
		);

		$cases = $this->createMock(originalClassName: CaseIndex::class);
		$cases->method('find')->willReturnCallback(
			fn (string $uuid): ?array => isset($this->store[$uuid]) ? (['id' => $uuid] + $this->store[$uuid]) : null
		);

		return new JiraWebhookReceiver(
			settings: new SyncSettings(appConfig: $appConfig),
			credentials: $system->credentials(credentialsClass: $credentialsClass),
			deliveries: new JiraWebhookDeliveries(cacheFactory: $factory),
			reader: $reader,
			upserter: $upserter,
			removal: new JiraCaseRemoval(cases: $cases, upserter: $upserter),
			followUps: new CaseFollowUps(notes: $this->noteSink(), follows: $this->followSink()),
			logger: new NullLogger(),
			cases: new JiraIssueCases(relations: new JiraCaseRelations(index: $cases))
		);
	}//end receiver()

	/**
	 * A follow sink recording the follows.
	 *
	 * @return FollowSink The sink.
	 */
	private function followSink(): FollowSink {
		$follows = $this->createMock(originalClassName: FollowSink::class);
		$follows->method('follow')->willReturnCallback(
			function (array $case, string $userId): string {
				$this->followed[] = [$case['id'], $userId];
				return 'followed';
			}
		);

		return $follows;
	}//end followSink()

	/**
	 * A note sink over the in-memory notes.
	 *
	 * @return NoteSink The sink.
	 */
	private function noteSink(): NoteSink {
		return new class($this->notes) implements NoteSink {
			/**
			 * Constructor.
			 *
			 * @param ArrayObject<string, list<string>> $notes The notes per case.
			 */
			public function __construct(private ArrayObject $notes) {
			}//end __construct()

			/**
			 * Record the note.
			 *
			 * @param string               $caseUuid The case.
			 * @param array<string, mixed> $note     The message and author.
			 *
			 * @return void
			 */
			public function post(string $caseUuid, array $note): void {
				$this->notes[$caseUuid] = [...($this->notes[$caseUuid] ?? []), (string) $note['message']];
			}//end post()

			/**
			 * The notes on the case.
			 *
			 * @param string $caseUuid The case.
			 *
			 * @return list<string> The messages.
			 */
			public function messages(string $caseUuid): ?array {
				return ($this->notes[$caseUuid] ?? []);
			}//end messages()
		};
	}//end noteSink()

	/**
	 * A comment delivery posts the comments without a note, once: a repeat posts
	 * nothing, two equal comments give two notes, a new comment adds one.
	 *
	 * @return void
	 */
	public function testACommentDeliveryPostsEachCommentOnce(): void {
		$body     = '{"webhookEvent":"comment_created","issue":{"id":"10001"},"comment":{"id":"5"}}';
		$comments = [['id' => 1, 'body' => 'Eens'], ['id' => 2, 'body' => 'Eens'], ['id' => 3, 'body' => 'Opgelost']];
		$reader   = static function (array $comments): ScriptedSourceReader {
			$issue = self::issue();
			$issue['fields']['comment'] = ['comments' => $comments, 'total' => count($comments)];
			return new ScriptedSourceReader(answers: [ScriptedSourceReader::ok(body: ['issues' => [$issue], 'isLast' => true])]);
		};
		$caseId = (new JiraIds())->uuid(kind: 'case', ident: '10001');

		$answer = $this->receiver(reader: $reader($comments))->receive(body: $body, headers: ['X-Hub-Signature' => self::sign(body: $body), 'X-Atlassian-Webhook-Identifier' => 'c-1']);
		self::assertSame(expected: ['status' => 200, 'outcome' => PayloadDiff::CREATED], actual: $answer);
		self::assertSame(expected: ['Eens', 'Eens', 'Opgelost'], actual: $this->notes[$caseId]);

		$this->receiver(reader: $reader($comments))->receive(body: $body, headers: ['X-Hub-Signature' => self::sign(body: $body), 'X-Atlassian-Webhook-Identifier' => 'c-2']);
		self::assertSame(expected: ['Eens', 'Eens', 'Opgelost'], actual: $this->notes[$caseId]);

		$comments[] = ['id' => 4, 'body' => 'Eens'];
		$this->receiver(reader: $reader($comments))->receive(body: $body, headers: ['X-Hub-Signature' => self::sign(body: $body), 'X-Atlassian-Webhook-Identifier' => 'c-3']);
		self::assertSame(expected: ['Eens', 'Eens', 'Opgelost', 'Eens'], actual: $this->notes[$caseId]);

		$this->receiver(reader: self::issueReader())->receive(body: self::BODY, headers: ['X-Hub-Signature' => self::sign(body: self::BODY), 'X-Atlassian-Webhook-Identifier' => 'c-4']);
		self::assertCount(expectedCount: 4, haystack: $this->notes[$caseId]);
	}//end testACommentDeliveryPostsEachCommentOnce()
}//end class

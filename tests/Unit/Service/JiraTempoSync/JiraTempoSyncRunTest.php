<?php

/**
 * One run of the Jira and Tempo sync: idempotent, dry run first, cursor after a complete read.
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
use OCA\Integriq\Service\JiraTempoSync\JiraCaseRelations;
use OCA\Integriq\Service\JiraTempoSync\CaseFollowUps;
use OCA\Integriq\Service\JiraTempoSync\FollowSink;
use OCA\Integriq\Service\JiraTempoSync\JiraIds;
use OCA\Integriq\Service\JiraTempoSync\JiraIssueCases;
use OCA\Integriq\Service\JiraTempoSync\JiraTempoSyncRun;
use OCA\Integriq\Service\JiraTempoSync\JiraWebhookRegistration;
use OCA\Integriq\Service\JiraTempoSync\NoteSink;
use OCA\Integriq\Service\JiraTempoSync\ObjectUpserter;
use OCA\Integriq\Service\JiraTempoSync\PayloadDiff;
use OCA\Integriq\Service\JiraTempoSync\SyncSettings;
use OCA\Integriq\Service\JiraTempoSync\TempoWebhookRegistration;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * REQ-JTS-004 against recorded synthetic pages: a second run changes nothing.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
class JiraTempoSyncRunTest extends TestCase {
	/**
	 * App config values, by key.
	 *
	 * @var array<string, string>
	 */
	private array $config = [];

	/**
	 * Objects written, by uuid.
	 *
	 * @var ArrayObject<string, array<string, mixed>>
	 */
	private ArrayObject $store;

	/**
	 * Notes posted: case, message, user.
	 *
	 * @var ArrayObject<int, array{0: string, 1: string, 2: string|null}>
	 */
	private ArrayObject $posted;

	/**
	 * Follows stored: case, user.
	 *
	 * @var ArrayObject<int, array{0: string, 1: string}>
	 */
	private ArrayObject $followed;

	/**
	 * A fresh store per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->store  = new ArrayObject();
		$this->posted = new ArrayObject();
		$this->followed = new ArrayObject();
	}//end setUp()

	/**
	 * Nothing happens until the sync is enabled.
	 *
	 * @return void
	 */
	public function testADisabledSyncDoesNothing(): void {
		$reader = new ScriptedSourceReader(answers: []);

		self::assertSame(expected: ['skipped' => 'disabled'], actual: $this->syncRun(reader: $reader)->run());
		self::assertSame(expected: [], actual: $reader->calls);
	}//end testADisabledSyncDoesNothing()

	/**
	 * A dry run compares, writes nothing and keeps the cursor.
	 *
	 * @return void
	 */
	public function testADryRunWritesNothing(): void {
		$this->settings(dryRun: true);

		$counts = $this->syncRun(reader: self::recorded())->run();

		self::assertTrue(condition: $counts['dryRun']);
		self::assertSame(expected: 1, actual: $counts['jira-issues']['created']);
		self::assertSame(expected: 1, actual: $counts['tempo-worklogs']['created']);
		self::assertCount(expectedCount: 0, haystack: $this->store);
		self::assertCount(expectedCount: 0, haystack: $this->posted);
		self::assertSame(expected: 1, actual: $counts['jira-issues']['notes']['posted']);
		self::assertArrayNotHasKey(key: SyncSettings::CURSORS_KEY, array: $this->config);
	}//end testADryRunWritesNothing()

	/**
	 * A real run writes the case and the entry under the importer's ids; a second run changes nothing.
	 *
	 * @return void
	 */
	public function testASecondRunChangesNothing(): void {
		$this->settings(dryRun: false);

		$first = $this->syncRun(reader: self::recorded())->run();
		$caseId  = (new JiraIds())->uuid(kind: 'case', ident: '10001');
		$entryId = (new JiraIds())->uuid(kind: 'worklog', ident: '4242');

		self::assertSame(expected: 1, actual: $first['jira-issues']['created']);
		self::assertSame(expected: 1, actual: $first['tempo-worklogs']['created']);
		self::assertArrayHasKey(key: $caseId, array: $this->store);
		self::assertSame(expected: [[$caseId, 'After the dump', 'alice']], actual: $this->posted->getArrayCopy());
		self::assertSame(expected: ['posted' => 1, 'failed' => 0], actual: $first['jira-issues']['notes']);
		self::assertSame(expected: $caseId, actual: $this->store[$entryId]['domainObjectRef']);
		$cursors = json_decode($this->config[SyncSettings::CURSORS_KEY], true);
		self::assertSame(expected: '2026-12-20T10:00:00+01:00', actual: $cursors['jira-issues']);
		self::assertSame(expected: '2026-12-20T09:30:00+00:00', actual: $cursors['tempo-worklogs']);

		$second = $this->syncRun(reader: self::recorded())->run();

		self::assertSame(expected: 1, actual: $second['jira-issues']['unchanged']);
		self::assertSame(expected: 0, actual: $second['jira-issues']['notes']['posted']);
		self::assertCount(expectedCount: 1, haystack: $this->posted);
		self::assertSame(expected: 1, actual: $second['tempo-worklogs']['unchanged']);
		self::assertSame(expected: 0, actual: $second['jira-issues']['created'] + $second['jira-issues']['updated']);
		self::assertSame(expected: 0, actual: $second['tempo-worklogs']['created'] + $second['tempo-worklogs']['updated']);
		self::assertSame(expected: $cursors, actual: json_decode($this->config[SyncSettings::CURSORS_KEY], true));
	}//end testASecondRunChangesNothing()

	/**
	 * A failed case write still lets the cursor advance, and the next pass reads that issue again by id.
	 *
	 * @return void
	 */
	public function testAFailedCaseWriteIsReadAgainNextPass(): void {
		$this->settings(dryRun: false);
		$caseId = (new JiraIds())->uuid(kind: 'case', ident: '10001');
		$this->store['fail:' . $caseId] = [];

		$first = $this->syncRun(reader: self::recorded())->run();

		self::assertSame(expected: 1, actual: $first['jira-issues']['failed']);
		self::assertSame(expected: '["10001"]', actual: $this->config[SyncSettings::RETRY_KEY]);
		self::assertArrayHasKey(key: SyncSettings::CURSORS_KEY, array: $this->config);

		unset($this->store['fail:' . $caseId]);
		$reader = self::recorded();
		$second = $this->syncRun(reader: $reader)->run();

		self::assertStringEndsWith(suffix: ') OR id in (10001) ORDER BY updated ASC', string: (string)$reader->calls[1]['query']['jql']);
		self::assertSame(expected: 1, actual: $second['jira-issues']['created']);
		self::assertSame(expected: '[]', actual: $this->config[SyncSettings::RETRY_KEY]);
	}//end testAFailedCaseWriteIsReadAgainNextPass()

	/**
	 * REQ-JTS-017: a restricted issue in the read writes no case and is counted, the others are written as usual.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-restricted-jira-issues-are-held-back-req-jts-017
	 */
	public function testARestrictedIssueIsCountedNotWritten(): void {
		$this->settings(dryRun: false);

		$counts = $this->syncRun(reader: self::recorded(restricted: true))->run();

		self::assertSame(expected: 1, actual: $counts['jira-issues']['restricted']);
		self::assertSame(expected: 1, actual: $counts['jira-issues']['created']);
		self::assertArrayHasKey(key: (new JiraIds())->uuid(kind: 'case', ident: '10001'), array: $this->store);
		self::assertArrayNotHasKey(key: (new JiraIds())->uuid(kind: 'case', ident: '10002'), array: $this->store);
		self::assertSame(expected: '2026-12-20T10:00:00+01:00', actual: json_decode($this->config[SyncSettings::CURSORS_KEY], true)['jira-issues']);
	}//end testARestrictedIssueIsCountedNotWritten()

	/**
	 * REQ-JTS-015: a watcher in the user map follows the case; a second run follows nobody again.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-watchers-follow-the-case-req-jts-015
	 */
	public function testJiraWatchersFollowTheCase(): void {
		$this->settings(dryRun: false);
		$caseId = (new JiraIds())->uuid(kind: 'case', ident: '10001');

		$first  = $this->syncRun(reader: self::recorded(watched: true))->run();
		$second = $this->syncRun(reader: self::recorded(watched: true))->run();

		self::assertSame(expected: [[$caseId, 'alice']], actual: $this->followed->getArrayCopy());
		self::assertSame(expected: ['followed' => 1, 'present' => 0, 'refused' => 0, 'failed' => 0], actual: $first['jira-issues']['watchers']);
		self::assertSame(expected: ['followed' => 0, 'present' => 1, 'refused' => 0, 'failed' => 0], actual: $second['jira-issues']['watchers']);
	}//end testJiraWatchersFollowTheCase()

	/**
	 * With the webhook registered (REQ-JTS-008), Jira is polled only as the daily safety net; Tempo keeps its own pace.
	 *
	 * @return void
	 */
	public function testARegisteredWebhookMakesTheJiraPollDaily(): void {
		$this->settings(dryRun: false);
		$this->config[JiraWebhookRegistration::STATE_KEY] = '{"id":"77","fingerprint":"f"}';
		$this->config[SyncSettings::POLLED_KEY]           = (string)(time() - 3600);

		$reader = new ScriptedSourceReader(answers: [ScriptedSourceReader::ok(body: ['results' => [], 'metadata' => []])]);
		$counts = $this->syncRun(reader: $reader)->run();

		self::assertSame(expected: ['skipped' => 'webhook'], actual: $counts['jira-issues']);
		self::assertSame(expected: ['/worklogs'], actual: array_values(array_unique(array_map(static fn (array $call): string => $call['endpoint'], $reader->calls))));

		$this->config[SyncSettings::POLLED_KEY] = (string)(time() - 90000);
		$due = $this->syncRun(reader: self::recorded())->run();
		self::assertSame(expected: 1, actual: $due['jira-issues']['created']);
		self::assertGreaterThan(expected: time() - 60, actual: (int)$this->config[SyncSettings::POLLED_KEY]);
	}//end testARegisteredWebhookMakesTheJiraPollDaily()

	/**
	 * REQ-JTS-016: with the Tempo subscriptions registered the Tempo read runs once a day; the Jira read is untouched.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
	 */
	public function testRegisteredTempoSubscriptionsMakeTheTempoPollDaily(): void {
		$this->settings(dryRun: false);
		$this->config[TempoWebhookRegistration::STATE_KEY] = '{"url":"https://cloud.example/hook","ids":{"worklog.created":"1","worklog.updated":"2","worklog.deleted":"3"}}';
		$this->config[SyncSettings::TEMPO_POLLED_KEY]      = (string)(time() - 3600);

		$skipped = $this->syncRun(reader: self::recorded())->run();
		self::assertSame(expected: ['skipped' => 'webhook'], actual: $skipped['tempo-worklogs']);
		self::assertSame(expected: 1, actual: $skipped['jira-issues']['created']);

		$this->config[SyncSettings::TEMPO_POLLED_KEY] = (string)(time() - 90000);
		$due = $this->syncRun(reader: self::recorded())->run();
		self::assertSame(expected: 1, actual: $due['tempo-worklogs']['created']);
		self::assertGreaterThan(expected: time() - 60, actual: (int)$this->config[SyncSettings::TEMPO_POLLED_KEY]);
	}//end testRegisteredTempoSubscriptionsMakeTheTempoPollDaily()

	/**
	 * A leave year that cannot be read holds the worklog cursor back.
	 *
	 * @return void
	 */
	public function testAFailedLeaveReadKeepsTheWorklogCursor(): void {
		$this->settings(dryRun: false);
		$leave  = self::worklog();
		$leave['attributes'] = ['values' => [['key' => '_Acount_', 'value' => 'VERLOF']]];
		$reader = new ScriptedSourceReader(
			answers: [
				ScriptedSourceReader::ok(body: ['accountId' => 'acc-sync']),
				ScriptedSourceReader::ok(body: ['issues' => [], 'isLast' => true]),
				ScriptedSourceReader::ok(body: ['results' => [$leave], 'metadata' => []]),
				ScriptedSourceReader::ok(body: ['issues' => [['id' => '10001', 'key' => 'ABC-12']], 'isLast' => true]),
				['status' => 503, 'body' => [], 'retryAfter' => null, 'error' => 'The source answered HTTP 503.'],
			]
		);

		$counts = $this->syncRun(reader: $reader)->run();

		self::assertFalse(condition: $counts['tempo-worklogs']['leave']['complete']);
		self::assertSame(expected: '/worklogs/user/acc-1', actual: $reader->calls[4]['endpoint']);
		self::assertArrayNotHasKey(key: SyncSettings::CURSORS_KEY, array: $this->config);
	}//end testAFailedLeaveReadKeepsTheWorklogCursor()

	/**
	 * An expired Jira token (404 on /myself, empty searches) stops the run before any read.
	 *
	 * @return void
	 */
	public function testARefusedJiraCredentialStopsTheRun(): void {
		$this->settings(dryRun: false);
		$reader = new ScriptedSourceReader(
			answers: [
				['status' => 404, 'body' => [], 'retryAfter' => null, 'error' => 'The source answered HTTP 404.'],
			]
		);

		$counts = $this->syncRun(reader: $reader)->run();

		self::assertSame(expected: 'refused', actual: $counts['jira-issues']['probe']);
		self::assertSame(expected: ['skipped' => 'jira-refused'], actual: $counts['tempo-worklogs']);
		self::assertCount(expectedCount: 1, haystack: $reader->calls);
		self::assertSame(expected: '/rest/api/3/myself', actual: $reader->calls[0]['endpoint']);
		self::assertArrayNotHasKey(key: SyncSettings::CURSORS_KEY, array: $this->config);
	}//end testARefusedJiraCredentialStopsTheRun()

	/**
	 * A 200 from /myself without an account is refused as well.
	 *
	 * @return void
	 */
	public function testAProbeWithoutAnAccountIsRefused(): void {
		$this->settings(dryRun: false);
		$reader = new ScriptedSourceReader(answers: [ScriptedSourceReader::ok(body: [])]);

		$counts = $this->syncRun(reader: $reader)->run();

		self::assertStringContainsString(needle: 'not accepted', haystack: $counts['jira-issues']['error']);
	}//end testAProbeWithoutAnAccountIsRefused()

	/**
	 * A worklog on an issue the issue read did not see gets its key from a lookup.
	 *
	 * @return void
	 */
	public function testAWorklogOnAnUnchangedIssueFindsItsCase(): void {
		$this->settings(dryRun: false);
		$reader = new ScriptedSourceReader(
			answers: [
				ScriptedSourceReader::ok(body: ['accountId' => 'acc-sync']),
				ScriptedSourceReader::ok(body: ['issues' => [], 'isLast' => true]),
				ScriptedSourceReader::ok(body: ['results' => [self::worklog()], 'metadata' => []]),
				ScriptedSourceReader::ok(body: ['issues' => [['id' => '10001', 'key' => 'ABC-12']], 'isLast' => true]),
			]
		);

		$this->syncRun(reader: $reader)->run();

		self::assertSame(expected: 'id in (10001)', actual: $reader->calls[3]['query']['jql']);
		$entry = $this->store[(new JiraIds())->uuid(kind: 'worklog', ident: '4242')];
		self::assertSame(expected: (new JiraIds())->uuid(kind: 'case', ident: '10001'), actual: $entry['domainObjectRef']);
		self::assertArrayNotHasKey(key: 'jira-issues', array: (array)json_decode($this->config[SyncSettings::CURSORS_KEY], true));
	}//end testAWorklogOnAnUnchangedIssueFindsItsCase()

	/**
	 * Store the sync settings.
	 *
	 * @param bool $dryRun Whether the run is a dry run.
	 *
	 * @return void
	 */
	private function settings(bool $dryRun): void {
		$this->config[SyncSettings::SETTINGS_KEY] = (string)json_encode(
			[
				'enabled'  => true,
				'dryRun'   => $dryRun,
				'site'     => 'https://example.atlassian.net',
				'projects' => ['ABC'],
				'caseType' => 'case-type-uuid',
				'userMap'  => ['acc-1' => 'alice'],
			]
		);
	}//end settings()

	/**
	 * A run over an in-memory app config and object store.
	 *
	 * @param ScriptedSourceReader $reader The recorded pages.
	 *
	 * @return JiraTempoSyncRun The run.
	 */
	private function syncRun(ScriptedSourceReader $reader): JiraTempoSyncRun {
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

		$upserter = new class($this->store) implements ObjectUpserter {
			/**
			 * Constructor.
			 *
			 * @param ArrayObject<string, array<string, mixed>> $store The store.
			 */
			public function __construct(private ArrayObject $store) {
			}//end __construct()

			/**
			 * Upsert into the array.
			 *
			 * @param string               $register The register.
			 * @param string               $schema   The schema.
			 * @param array<string, mixed> $payload  The payload.
			 * @param bool                 $dryRun   Compare only.
			 *
			 * @return string The change.
			 */
			public function upsert(array $target, array $payload): string {
				$dryRun = ($target['dryRun'] ?? true) !== false;
				$uuid   = (string)$payload['@self']['id'];
				if (isset($this->store['fail:' . $uuid]) === true) {
					return 'failed';
				}

				$fields = $payload;
				unset($fields['@self']);
				$change = (new PayloadDiff())->change(stored: ($this->store[$uuid] ?? null), fields: $fields);
				if ($dryRun === false && $change !== PayloadDiff::UNCHANGED) {
					$this->store[$uuid] = array_replace(($this->store[$uuid] ?? []), $fields);
				}

				return $change;
			}//end upsert()
		};

		$notes = new class($this->posted) implements NoteSink {
			/**
			 * Constructor.
			 *
			 * @param ArrayObject<int, array{0: string, 1: string, 2: string|null}> $posted The notes posted.
			 */
			public function __construct(private ArrayObject $posted) {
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
				$this->posted->append([$caseUuid, (string) $note['message'], $note['author']]);
			}//end post()

			/**
			 * No notes are read in the polled pass.
			 *
			 * @param string $caseUuid The case.
			 *
			 * @return list<string> The messages.
			 */
			public function messages(string $caseUuid): ?array {
				return [];
			}//end messages()
		};

		$cases = $this->createMock(originalClassName: CaseIndex::class);
		$cases->method('find')->willReturnCallback(fn (string $uuid): ?array => ($this->store[$uuid] ?? null));

		$follows = $this->createMock(originalClassName: FollowSink::class);
		$follows->method('follows')->willReturnCallback(
			fn (string $caseUuid, string $userId): bool => in_array([$caseUuid, $userId], $this->followed->getArrayCopy(), true)
		);
		$follows->method('follow')->willReturnCallback(
			function (array $case, string $userId): string {
				if (in_array([$case['id'], $userId], $this->followed->getArrayCopy(), true) === true) {
					return 'present';
				}

				$this->followed->append([$case['id'], $userId]);
				return 'followed';
			}
		);

		return new JiraTempoSyncRun(
			settings: new SyncSettings(appConfig: $appConfig),
			reader: $reader,
			upserter: $upserter,
			followUps: new CaseFollowUps(notes: $notes, follows: $follows),
			logger: new NullLogger(),
			cases: new JiraIssueCases(relations: new JiraCaseRelations(index: $cases))
		);
	}//end syncRun()

	/**
	 * One recorded issue page and one recorded worklog page, synthetic.
	 *
	 * @param bool $watched    Whether the issue has watchers (then their list is recorded too).
	 * @param bool $restricted Whether the read also holds a restricted issue (10002).
	 *
	 * @return ScriptedSourceReader The reader.
	 */
	private static function recorded(bool $watched=false, bool $restricted=false): ScriptedSourceReader {
		$issue = [
			'id'     => '10001',
			'key'    => 'ABC-12',
			'fields' => [
				'summary'   => 'Synthetic issue',
				'updated'   => '2026-12-20T10:00:00.000+0100',
				'issuetype' => ['name' => 'Bug'],
				'status'    => ['statusCategory' => ['key' => 'indeterminate']],
				'assignee'  => ['accountId' => 'acc-1'],
				'watches'   => ['watchCount' => ($watched === true) ? 2 : 0],
				'comment'   => [
					'total'    => 2,
					'comments' => [
						['id' => '1', 'author' => ['accountId' => 'acc-1'], 'created' => '2026-08-01T12:00:00.000+0200', 'body' => 'Before the dump'],
						['id' => '2', 'author' => ['accountId' => 'acc-1'], 'created' => '2026-12-20T09:59:00.000+0100', 'body' => 'After the dump'],
					],
				],
			],
		];

		$issues = [$issue];
		if ($restricted === true) {
			$hidden                              = $issue;
			$hidden['id']                        = '10002';
			$hidden['key']                       = 'ABC-13';
			$hidden['fields']['summary']         = 'Restricted synthetic issue';
			$hidden['fields']['comment']         = ['total' => 0, 'comments' => []];
			$hidden['fields']['issuerestriction'] = ['issuerestrictions' => ['projectrole' => [['id' => '10002']]], 'shouldDisplay' => true];
			$issues[]                            = $hidden;
		}

		$answers = [
			ScriptedSourceReader::ok(body: ['accountId' => 'acc-sync']),
			ScriptedSourceReader::ok(body: ['issues' => $issues, 'isLast' => true]),
			ScriptedSourceReader::ok(body: [['id' => '3', 'statusCategory' => ['key' => 'indeterminate']]]),
		];
		if ($watched === true) {
			$answers[] = ScriptedSourceReader::ok(body: ['watchCount' => 2, 'watchers' => [['accountId' => 'acc-1'], ['accountId' => 'acc-ext']]]);
		}

		$answers[] = ScriptedSourceReader::ok(body: ['results' => [self::worklog()], 'metadata' => []]);
		return new ScriptedSourceReader(answers: $answers);
	}//end recorded()

	/**
	 * A synthetic worklog of 1.5 hours on issue 10001.
	 *
	 * @return array<string, mixed> The worklog.
	 */
	private static function worklog(): array {
		return [
			'tempoWorklogId'   => 4242,
			'issue'            => ['id' => 10001],
			'author'           => ['accountId' => 'acc-1'],
			'timeSpentSeconds' => 5400,
			'billableSeconds'  => 5400,
			'startDate'        => '2026-12-18',
			'description'      => 'Synthetic work',
			'updatedAt'        => '2026-12-20T09:30:00Z',
		];
	}//end worklog()
}//end class

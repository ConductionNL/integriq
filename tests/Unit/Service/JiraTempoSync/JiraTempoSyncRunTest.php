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
use OCA\Integriq\Service\JiraTempoSync\JiraIds;
use OCA\Integriq\Service\JiraTempoSync\JiraTempoSyncRun;
use OCA\Integriq\Service\JiraTempoSync\ObjectUpserter;
use OCA\Integriq\Service\JiraTempoSync\PayloadDiff;
use OCA\Integriq\Service\JiraTempoSync\SyncSettings;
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
	 * A fresh store per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->store = new ArrayObject();
	}//end setUp()

	/**
	 * Nothing happens until the sync is enabled.
	 *
	 * @return void
	 */
	public function testADisabledSyncDoesNothing(): void {
		$reader = new ScriptedSourceReader(answers: []);

		self::assertSame(['skipped' => 'disabled'], $this->run(reader: $reader)->run());
		self::assertSame([], $reader->calls);
	}//end testADisabledSyncDoesNothing()

	/**
	 * A dry run compares, writes nothing and keeps the cursor.
	 *
	 * @return void
	 */
	public function testADryRunWritesNothing(): void {
		$this->settings(dryRun: true);

		$counts = $this->run(reader: self::recorded())->run();

		self::assertTrue($counts['dryRun']);
		self::assertSame(1, $counts['jira-issues']['created']);
		self::assertSame(1, $counts['tempo-worklogs']['created']);
		self::assertCount(0, $this->store);
		self::assertArrayNotHasKey(SyncSettings::CURSORS_KEY, $this->config);
	}//end testADryRunWritesNothing()

	/**
	 * A real run writes the case and the entry under the importer's ids; a second run changes nothing.
	 *
	 * @return void
	 */
	public function testASecondRunChangesNothing(): void {
		$this->settings(dryRun: false);

		$first = $this->run(reader: self::recorded())->run();
		$caseId  = JiraIds::uuid(kind: 'dossiq-case', ident: '10001');
		$entryId = JiraIds::uuid(kind: 'worklog', ident: '4242');

		self::assertSame(1, $first['jira-issues']['created']);
		self::assertSame(1, $first['tempo-worklogs']['created']);
		self::assertArrayHasKey($caseId, $this->store);
		self::assertSame($caseId, $this->store[$entryId]['domainObjectRef']);
		$cursors = json_decode($this->config[SyncSettings::CURSORS_KEY], true);
		self::assertSame('2026-12-20T10:00:00+01:00', $cursors['jira-issues']);
		self::assertSame('2026-12-20T09:30:00+00:00', $cursors['tempo-worklogs']);

		$second = $this->run(reader: self::recorded())->run();

		self::assertSame(1, $second['jira-issues']['unchanged']);
		self::assertSame(1, $second['tempo-worklogs']['unchanged']);
		self::assertSame(0, $second['jira-issues']['created'] + $second['jira-issues']['updated']);
		self::assertSame(0, $second['tempo-worklogs']['created'] + $second['tempo-worklogs']['updated']);
		self::assertSame($cursors, json_decode($this->config[SyncSettings::CURSORS_KEY], true));
	}//end testASecondRunChangesNothing()

	/**
	 * A worklog on an issue the issue read did not see gets its key from a lookup.
	 *
	 * @return void
	 */
	public function testAWorklogOnAnUnchangedIssueFindsItsCase(): void {
		$this->settings(dryRun: false);
		$reader = new ScriptedSourceReader(
			answers: [
				ScriptedSourceReader::ok(body: ['issues' => [], 'isLast' => true]),
				ScriptedSourceReader::ok(body: ['results' => [self::worklog()], 'metadata' => []]),
				ScriptedSourceReader::ok(body: ['issues' => [['id' => '10001', 'key' => 'ABC-12']], 'isLast' => true]),
			]
		);

		$this->run(reader: $reader)->run();

		self::assertSame('id in (10001)', $reader->calls[2]['query']['jql']);
		$entry = $this->store[JiraIds::uuid(kind: 'worklog', ident: '4242')];
		self::assertSame(JiraIds::uuid(kind: 'dossiq-case', ident: '10001'), $entry['domainObjectRef']);
		self::assertArrayNotHasKey('jira-issues', (array)json_decode($this->config[SyncSettings::CURSORS_KEY], true));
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
	private function run(ScriptedSourceReader $reader): JiraTempoSyncRun {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default=''): string => ($this->config[$key] ?? $default));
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
			public function upsert(string $register, string $schema, array $payload, bool $dryRun): string {
				$uuid   = (string)$payload['@self']['id'];
				$fields = $payload;
				unset($fields['@self']);
				$change = PayloadDiff::change(stored: ($this->store[$uuid] ?? null), fields: $fields);
				if ($dryRun === false && $change !== PayloadDiff::UNCHANGED) {
					$this->store[$uuid] = array_replace(($this->store[$uuid] ?? []), $fields);
				}

				return $change;
			}//end upsert()
		};

		return new JiraTempoSyncRun(settings: new SyncSettings(appConfig: $appConfig), reader: $reader, upserter: $upserter, logger: new NullLogger());
	}//end run()

	/**
	 * One recorded issue page and one recorded worklog page, synthetic.
	 *
	 * @return ScriptedSourceReader The reader.
	 */
	private static function recorded(): ScriptedSourceReader {
		$issue = [
			'id'     => '10001',
			'key'    => 'ABC-12',
			'fields' => [
				'summary'   => 'Synthetic issue',
				'updated'   => '2026-12-20T10:00:00.000+0100',
				'issuetype' => ['name' => 'Bug'],
				'status'    => ['statusCategory' => ['key' => 'indeterminate']],
				'assignee'  => ['accountId' => 'acc-1'],
			],
		];

		return new ScriptedSourceReader(
			answers: [
				ScriptedSourceReader::ok(body: ['issues' => [$issue], 'isLast' => true]),
				ScriptedSourceReader::ok(body: ['results' => [self::worklog()], 'metadata' => []]),
			]
		);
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

<?php

/**
 * The TimeEntry half of the weekly reconcile.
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
use OCA\Integriq\Service\JiraTempoSync\ObjectUpserter;
use OCA\Integriq\Service\JiraTempoSync\SourceReader;
use OCA\Integriq\Service\JiraTempoSync\StrippenkaartSync;
use OCA\Integriq\Service\JiraTempoSync\SyncSettings;
use OCA\Integriq\Service\JiraTempoSync\TempoReconcile;
use OCA\Integriq\Service\JiraTempoSync\TimeEntryIndex;
use OCA\Integriq\Service\JiraTempoSync\WorklogIds;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Marks imported time entries whose Tempo worklog is gone, restores those that return, never deletes.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
class TempoReconcileTest extends TestCase {
	/**
	 * A gone worklog's entry is marked, a returned one restored, a present one and a hand booking left alone.
	 *
	 * @return void
	 */
	public function testEntriesFollowTheWorklogsTempoStillLists(): void {
		$written = [];
		$entries = [
			self::entry(worklogId: 1),
			self::entry(worklogId: 2),
			self::entry(worklogId: 3, status: 'removed-in-tempo'),
			['id' => '0f6b5c1e-2d3a-4b5c-8d6e-7f8091a2b3c4', 'origin' => 'migration'],
		];
		$reader  = self::tempo(worklogIds: [1, 3]);

		$counts = $this->reconcile(reader: $reader, entries: $entries, written: $written);

		self::assertSame(expected: ['listed' => 2, 'entries' => 3, 'marked' => 1, 'restored' => 1, 'failed' => 0], actual: $counts);
		self::assertSame(
			expected: [
				['@self' => ['id' => self::id(worklogId: 2)], 'sourceStatus' => 'removed-in-tempo'],
				['@self' => ['id' => self::id(worklogId: 3)], 'sourceStatus' => 'active'],
			],
			actual: $written
		);
		self::assertSame(expected: ['from' => '1970-01-01', 'to' => '2026-12-20', 'limit' => 1000, 'offset' => 0], actual: $reader->calls[0]['query']);
	}//end testEntriesFollowTheWorklogsTempoStillLists()

	/**
	 * Every part of a split worklog counts as listed.
	 *
	 * @return void
	 */
	public function testTheSplitPartsOfAListedWorklogStay(): void {
		$worklog = ['tempoWorklogId' => 7, 'timeSpentSeconds' => (30 * 3600), 'startDate' => '2026-11-02'];
		$ids     = (new WorklogIds())->entryIds(worklog: $worklog);
		self::assertCount(expectedCount: 2, haystack: $ids);

		$written = [];
		$entries = array_map(static fn (string $id): array => ['id' => $id, 'origin' => 'migration'], $ids);
		$reader  = new ScriptedSourceReader(answers: [ScriptedSourceReader::ok(body: ['results' => [$worklog], 'metadata' => []])]);
		$counts  = $this->reconcile(reader: $reader, entries: $entries, written: $written);

		self::assertSame(expected: 0, actual: $counts['marked']);
		self::assertSame(expected: [], actual: $written);
		self::assertSame(expected: [], actual: (new WorklogIds())->entryIds(worklog: ['timeSpentSeconds' => 3600]));
	}//end testTheSplitPartsOfAListedWorklogStay()

	/**
	 * A failed or empty Tempo read marks nothing; a refused write is counted, not thrown.
	 *
	 * @return void
	 */
	public function testAnUnreadableOrEmptyTempoMarksNothing(): void {
		$written = [];
		$entries = [self::entry(worklogId: 2)];
		$refused = new ScriptedSourceReader(answers: [['body' => null, 'error' => 'HTTP 503', 'retryAfter' => null, 'status' => 503]]);

		self::assertSame(expected: ['skipped' => 'tempo-unreadable'], actual: $this->reconcile(reader: $refused, entries: $entries, written: $written));
		self::assertSame(expected: ['skipped' => 'tempo-empty'], actual: $this->reconcile(reader: self::tempo(worklogIds: []), entries: $entries, written: $written));
		self::assertSame(expected: ['skipped' => 'disabled'], actual: $this->reconcile(reader: self::tempo(worklogIds: [1]), entries: $entries, written: $written, enabled: false));
		self::assertSame(expected: [], actual: $written);

		$counts = $this->reconcile(reader: self::tempo(worklogIds: [1]), entries: $entries, written: $written, failWrites: true);
		self::assertSame(expected: 1, actual: $counts['failed']);
	}//end testAnUnreadableOrEmptyTempoMarksNothing()

	/**
	 * Run one reconcile.
	 *
	 * @param ScriptedSourceReader       $reader     Tempo.
	 * @param list<array<string, mixed>> $entries    The imported entries.
	 * @param array<int, mixed>          $written    The payloads written.
	 * @param bool                       $enabled    Whether the sync is on.
	 * @param bool                       $failWrites Whether every write throws.
	 *
	 * @return array<string, mixed> The counts.
	 */
	private function reconcile(ScriptedSourceReader $reader, array $entries, array &$written, bool $enabled=true, bool $failWrites=false): array {
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueString')->willReturn((string)json_encode(['enabled' => $enabled, 'dryRun' => false]));
		$index = $this->createMock(originalClassName: TimeEntryIndex::class);
		$index->method('migrated')->willReturn($entries);
		$upserter = $this->createMock(originalClassName: ObjectUpserter::class);
		$upserter->method('upsert')->willReturnCallback(
			function (array $target, array $payload) use (&$written, $failWrites): string {
				[$register, $schema, $dryRun] = [(string) $target['register'], (string) $target['schema'], ($target['dryRun'] ?? true) !== false];
				if ($failWrites === true) {
					throw new RuntimeException('refused');
				}

				self::assertSame(expected: ['humaniq', 'timeEntry', false], actual: [$register, $schema, $dryRun]);
				$written[] = $payload;
				return 'updated';
			}
		);

		return (new TempoReconcile(
			settings: new SyncSettings(appConfig: $appConfig),
			reader: $reader,
			entries: $index,
			upserter: $upserter,
			logger: new NullLogger()
		))->run(today: '2026-12-20');
	}//end reconcile()

	/**
	 * The strippenkaart pass runs after the reconcile; its failure is logged and never thrown.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-strippenkaarten-become-shillinq-prepaid-pools-req-jts-021
	 */
	public function testTheStrippenkaartPassRunsAfterAndItsFailureIsLogged(): void {
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$settings  = ['enabled' => true, 'strippenkaart' => ['enabled' => true]];
		$appConfig->method('getValueString')->willReturn((string)json_encode($settings));
		$reader = $this->createMock(originalClassName: SourceReader::class);
		$reader->method('get')->willThrowException(new RuntimeException('down'));
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('error')
			->with('jira-tempo-sync.strippenkaart.failed', ['exception' => RuntimeException::class]);
		$offConfig = $this->createMock(originalClassName: IAppConfig::class);
		$offConfig->method('getValueString')->willReturn('{}');
		$pass = new StrippenkaartSync(
			settings: new SyncSettings(appConfig: $appConfig),
			reader: $reader,
			upserter: $this->createMock(originalClassName: ObjectUpserter::class),
			logger: new NullLogger()
		);

		$counts = (new TempoReconcile(
			settings: new SyncSettings(appConfig: $offConfig),
			reader: new ScriptedSourceReader(answers: []),
			entries: $this->createMock(originalClassName: TimeEntryIndex::class),
			upserter: $this->createMock(originalClassName: ObjectUpserter::class),
			logger: $logger,
			strippenkaart: $pass
		))->run(today: '2026-12-20');

		self::assertSame(expected: ['skipped' => 'disabled'], actual: $counts);
	}//end testTheStrippenkaartPassRunsAfterAndItsFailureIsLogged()

	/**
	 * Tempo listing these worklogs on one page.
	 *
	 * @param list<int> $worklogIds The worklog ids.
	 *
	 * @return ScriptedSourceReader
	 */
	private static function tempo(array $worklogIds): ScriptedSourceReader {
		$worklogs = array_map(static fn (int $id): array => ['tempoWorklogId' => $id, 'timeSpentSeconds' => 3600, 'startDate' => '2026-11-02'], $worklogIds);
		return new ScriptedSourceReader(answers: [ScriptedSourceReader::ok(body: ['results' => $worklogs, 'metadata' => []])]);
	}//end tempo()

	/**
	 * An imported entry of one worklog.
	 *
	 * @param int         $worklogId The Tempo worklog id.
	 * @param string|null $status    The stored sourceStatus.
	 *
	 * @return array<string, mixed>
	 */
	private static function entry(int $worklogId, ?string $status=null): array {
		$entry = ['id' => self::id(worklogId: $worklogId), 'origin' => 'migration', 'hours' => 1];
		if ($status !== null) {
			$entry['sourceStatus'] = $status;
		}

		return $entry;
	}//end entry()

	/**
	 * The entry uuid of a worklog.
	 *
	 * @param int $worklogId The Tempo worklog id.
	 *
	 * @return string
	 */
	private static function id(int $worklogId): string {
		return (new JiraIds())->uuid(kind: 'worklog', ident: $worklogId);
	}//end id()
}//end class

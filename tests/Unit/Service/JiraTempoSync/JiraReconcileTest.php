<?php

/**
 * The weekly reconcile of the Jira sync.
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

use OCA\Integriq\Service\JiraTempoSync\CaseIndex;
use OCA\Integriq\Service\JiraTempoSync\JiraIds;
use OCA\Integriq\Service\JiraTempoSync\JiraReconcile;
use OCA\Integriq\Service\JiraTempoSync\ObjectUpserter;
use OCA\Integriq\Service\JiraTempoSync\SyncSettings;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Design D5: an issue gone from Jira marks its case `removed-in-jira` and keeps it.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
class JiraReconcileTest extends TestCase {
	/**
	 * Only the case of the gone issue in a configured project is marked; its other fields stay.
	 *
	 * @return void
	 */
	public function testACaseWhoseIssueIsGoneIsMarked(): void {
		$reader  = self::jira(ids: ['10001']);
		$written = [];

		$counts = $this->reconcile(
			reader: $reader,
			cases: [self::case(issueId: '10001', key: 'ABC-1'), self::case(issueId: '10002', key: 'ABC-2'), self::case(issueId: '20001', key: 'XYZ-1')],
			written: $written
		);

		self::assertSame(expected: ['listed' => 1, 'cases' => 3, 'marked' => 1, 'failed' => 0], actual: $counts);
		self::assertCount(expectedCount: 1, haystack: $written);
		self::assertSame(expected: (new JiraIds())->uuid(kind: 'dossiq-case', ident: '10002'), actual: $written[0]['@self']['id']);
		self::assertSame(
			expected: [
				['name' => 'externeSleutel', 'value' => 'ABC-2'],
				['name' => 'trackerStatus', 'value' => 'removed-in-jira'],
				['name' => 'type', 'value' => 'bug'],
			],
			actual: $written[0]['properties']
		);
		self::assertSame(expected: 'project in (ABC) ORDER BY created ASC', actual: $reader->calls[1]['query']['jql']);
	}//end testACaseWhoseIssueIsGoneIsMarked()

	/**
	 * A refused credential or an empty Jira marks nothing.
	 *
	 * @return void
	 */
	public function testAnEmptyOrRefusedJiraMarksNothing(): void {
		$written = [];
		$cases   = [self::case(issueId: '10002', key: 'ABC-2')];

		$refused = new ScriptedSourceReader(answers: [ScriptedSourceReader::ok(body: [])]);
		self::assertSame(expected: ['skipped' => 'jira-unreadable'], actual: $this->reconcile(reader: $refused, cases: $cases, written: $written));

		self::assertSame(expected: ['skipped' => 'jira-empty'], actual: $this->reconcile(reader: self::jira(ids: []), cases: $cases, written: $written));
		self::assertSame(expected: [], actual: $written);
	}//end testAnEmptyOrRefusedJiraMarksNothing()

	/**
	 * Without project keys the reconcile does not run.
	 *
	 * @return void
	 */
	public function testWithoutProjectsNothingRuns(): void {
		$written = [];
		$reader  = new ScriptedSourceReader(answers: []);

		self::assertSame(expected: ['skipped' => 'no-projects'], actual: $this->reconcile(reader: $reader, cases: [], written: $written, projects: []));
		self::assertSame(expected: [], actual: $reader->calls);
	}//end testWithoutProjectsNothingRuns()

	/**
	 * Run a reconcile over in-memory settings, cases and writes.
	 *
	 * @param ScriptedSourceReader       $reader   Jira.
	 * @param list<array<string, mixed>> $cases    The stored cases.
	 * @param list<array<string, mixed>> $written  Collects the payloads written.
	 * @param list<string>               $projects The configured projects.
	 *
	 * @return array<string, mixed> The counts.
	 */
	private function reconcile(ScriptedSourceReader $reader, array $cases, array &$written, array $projects=['ABC']): array {
		$settings  = (string)json_encode(['enabled' => true, 'dryRun' => false, 'projects' => $projects, 'caseType' => 'case-type-uuid']);
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueString')->willReturn($settings);
		$index = $this->createMock(originalClassName: CaseIndex::class);
		$index->method('cases')->willReturn($cases);
		$upserter = $this->createMock(originalClassName: ObjectUpserter::class);
		$upserter->method('upsert')->willReturnCallback(
			function (string $register, string $schema, array $payload, bool $dryRun) use (&$written): string {
				$written[] = $payload;
				return 'updated';
			}
		);

		return (new JiraReconcile(
			settings: new SyncSettings(appConfig: $appConfig),
			reader: $reader,
			cases: $index,
			upserter: $upserter,
			logger: new NullLogger()
		))->run();
	}//end reconcile()

	/**
	 * A Jira that accepts the credential and lists these issue ids.
	 *
	 * @param list<string> $ids The issue ids.
	 *
	 * @return ScriptedSourceReader The reader.
	 */
	private static function jira(array $ids): ScriptedSourceReader {
		$issues = array_map(static fn (string $id): array => ['id' => $id, 'key' => 'ABC-' . $id], $ids);

		return new ScriptedSourceReader(
			answers: [
				ScriptedSourceReader::ok(body: ['accountId' => 'acc-sync']),
				ScriptedSourceReader::ok(body: ['issues' => $issues, 'isLast' => true]),
			]
		);
	}//end jira()

	/**
	 * A synced case.
	 *
	 * @param string $issueId The Jira issue id.
	 * @param string $key     The Jira key.
	 *
	 * @return array<string, mixed> The case.
	 */
	private static function case(string $issueId, string $key): array {
		return [
			'id'         => (new JiraIds())->uuid(kind: 'dossiq-case', ident: $issueId),
			'title'      => 'Synthetic case',
			'properties' => [
				['name' => 'externeSleutel', 'value' => $key],
				['name' => 'trackerStatus', 'value' => 'open'],
				['name' => 'type', 'value' => 'bug'],
			],
		];
	}//end case()
}//end class

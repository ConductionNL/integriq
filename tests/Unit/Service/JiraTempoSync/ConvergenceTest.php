<?php

/**
 * A run over the synthetic fixture writes the objects the Python importer writes.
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
use OCA\Integriq\Service\JiraTempoSync\CaseFollowUps;
use OCA\Integriq\Service\JiraTempoSync\CaseIndex;
use OCA\Integriq\Service\JiraTempoSync\FollowSink;
use OCA\Integriq\Service\JiraTempoSync\JiraCaseRelations;
use OCA\Integriq\Service\JiraTempoSync\JiraIssueCases;
use OCA\Integriq\Service\JiraTempoSync\JiraTempoSyncRun;
use OCA\Integriq\Service\JiraTempoSync\NoteSink;
use OCA\Integriq\Service\JiraTempoSync\ObjectUpserter;
use OCA\Integriq\Service\JiraTempoSync\PayloadDiff;
use OCA\Integriq\Service\JiraTempoSync\SourceReader;
use OCA\Integriq\Service\JiraTempoSync\SyncSettings;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Task 4.2: a local run against fixtures converges with the Python importer's ids.
 *
 * `fixtures/convergence.json` holds synthetic issues (an epic, a story under it that
 * blocks a closed bug, a task related to the story) and synthetic worklogs (one
 * ordinary, one of 30 hours that humaniq takes in two parts, two leave days). The
 * expected objects in `fixtures/convergence-ids.json` were computed from that file
 * by jira-migration's own code (jira-migration#10: `cases.issue_to_case`,
 * `keep_known_parents`, `link_relations`, `case_result`; `transform.worklog_to_humaniq_entry`,
 * `split_humaniq_entry`, `build_leave_objects`), so the historical load and the live
 * sync land on the same objects instead of duplicating them.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
 */
class ConvergenceTest extends TestCase {
	/**
	 * The fields compared per target; ids and references only.
	 */
	private const COMPARED = [
		'case'         => ['identifier', 'parentCase', 'blockingCases', 'associatedCases'],
		'result'       => ['case'],
		'timeEntry'    => ['employeeId', 'projectId', 'domainObjectRef', 'date'],
		'leaveRequest' => ['employeeId', 'startDate', 'endDate'],
	];

	/**
	 * The golden's section per target schema.
	 */
	private const SECTIONS = [
		'case'         => 'cases',
		'result'       => 'results',
		'timeEntry'    => 'timeEntries',
		'leaveRequest' => 'leaveRequests',
	];

	/**
	 * The app config.
	 *
	 * @var array<string, string>
	 */
	private array $config = [];

	/**
	 * Objects written: schema => uuid => fields.
	 *
	 * @var ArrayObject<string, array<string, array<string, mixed>>>
	 */
	private ArrayObject $store;

	/**
	 * A fresh store per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->store  = new ArrayObject();
		$this->config = [
			SyncSettings::SETTINGS_KEY => (string) json_encode(
				[
					'enabled'  => true,
					'dryRun'   => false,
					'site'     => 'https://example.atlassian.net',
					'projects' => ['ABC'],
					'caseType' => 'case-type-uuid',
					'userMap'  => ['acc-1' => 'alice'],
				]
			),
		];
	}//end setUp()

	/**
	 * Every object the run writes has the importer's id and points where the importer's does.
	 *
	 * @return void
	 */
	public function testTheRunWritesTheImportersObjects(): void {
		$this->syncRun()->run();

		self::assertSame(expected: self::golden(), actual: $this->written());
	}//end testTheRunWritesTheImportersObjects()

	/**
	 * A second run over the same fixture changes nothing.
	 *
	 * @return void
	 */
	public function testASecondRunConvergesOnTheSameObjects(): void {
		$this->syncRun()->run();
		$first = $this->store->getArrayCopy();

		$counts = $this->syncRun()->run();

		self::assertSame(expected: 0, actual: $counts['jira-issues']['created'] + $counts['jira-issues']['updated']);
		self::assertSame(expected: 0, actual: $counts['tempo-worklogs']['created'] + $counts['tempo-worklogs']['updated']);
		self::assertSame(expected: $first, actual: $this->store->getArrayCopy());
	}//end testASecondRunConvergesOnTheSameObjects()

	/**
	 * The importer's objects, from the golden file.
	 *
	 * @return array<string, array<string, array<string, mixed>>> Section => uuid => compared fields.
	 */
	private static function golden(): array {
		$golden = (array) json_decode((string) file_get_contents(__DIR__ . '/fixtures/convergence-ids.json'), true);
		ksort($golden);

		return $golden;
	}//end golden()

	/**
	 * What the run wrote, in the golden's shape.
	 *
	 * @return array<string, array<string, array<string, mixed>>> Section => uuid => compared fields.
	 */
	private function written(): array {
		$written = array_fill_keys(array_values(self::SECTIONS), []);
		foreach ($this->store as $schema => $objects) {
			$section = self::SECTIONS[$schema];
			foreach ($objects as $uuid => $fields) {
				$kept = array_intersect_key($fields, array_flip(self::COMPARED[$schema]));
				$kept = array_filter($kept, static fn (mixed $value): bool => $value !== null && $value !== []);
				ksort($kept);
				$written[$section][$uuid] = $kept;
			}

			ksort($written[$section]);
		}

		ksort($written);

		return $written;
	}//end written()

	/**
	 * The synthetic fixture.
	 *
	 * @return array{issues: list<array<string, mixed>>, worklogs: list<array<string, mixed>>} The fixture.
	 */
	private static function fixture(): array {
		return (array) json_decode((string) file_get_contents(__DIR__ . '/fixtures/convergence.json'), true);
	}//end fixture()

	/**
	 * A reader that answers each endpoint from the fixture, whatever the order of the calls.
	 *
	 * @return SourceReader The reader.
	 */
	private static function reader(): SourceReader {
		return new class(self::fixture()) implements SourceReader {
			/**
			 * Constructor.
			 *
			 * @param array<string, mixed> $fixture The fixture.
			 */
			public function __construct(private array $fixture) {
			}//end __construct()

			/**
			 * Answer one GET from the fixture.
			 *
			 * @param string               $slug    The source slug.
			 * @param array<string, mixed> $request `endpoint` and `query`.
			 *
			 * @return array{status: int, body: array<string, mixed>, retryAfter: int|null, error: string} The answer.
			 */
			public function get(string $slug, array $request): array {
				$endpoint = (string) $request['endpoint'];
				$body     = match (true) {
					$endpoint === '/rest/api/3/myself' => ['accountId' => 'acc-sync'],
					$endpoint === '/rest/api/3/search/jql' => ['issues' => $this->fixture['issues'], 'isLast' => true],
					$endpoint === '/worklogs' => ['results' => $this->fixture['worklogs'], 'metadata' => []],
					str_starts_with($endpoint, '/worklogs/user/') => ['results' => $this->byAuthor(accountId: substr($endpoint, 15)), 'metadata' => []],
					default => [],
				};

				return ['status' => 200, 'body' => $body, 'retryAfter' => null, 'error' => ''];
			}//end get()

			/**
			 * The worklogs of one person.
			 *
			 * @param string $accountId The Jira account id.
			 *
			 * @return list<array<string, mixed>> The worklogs.
			 */
			private function byAuthor(string $accountId): array {
				return array_values(
					array_filter(
						$this->fixture['worklogs'],
						static fn (array $worklog): bool => ($worklog['author']['accountId'] ?? '') === rawurldecode($accountId)
					)
				);
			}//end byAuthor()
		};
	}//end reader()

	/**
	 * A run over an in-memory app config and object store.
	 *
	 * @return JiraTempoSyncRun The run.
	 */
	private function syncRun(): JiraTempoSyncRun {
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
			 * @param ArrayObject<string, array<string, array<string, mixed>>> $store The store.
			 */
			public function __construct(private ArrayObject $store) {
			}//end __construct()

			/**
			 * Upsert into the array under the target's schema.
			 *
			 * @param array<string, mixed> $target  `{register, schema, dryRun}`.
			 * @param array<string, mixed> $payload The object.
			 *
			 * @return string The change.
			 */
			public function upsert(array $target, array $payload): string {
				$schema  = (string) $target['schema'];
				$uuid    = (string) $payload['@self']['id'];
				$objects = ($this->store[$schema] ?? []);
				$fields  = $payload;
				unset($fields['@self']);
				$change = (new PayloadDiff())->change(stored: ($objects[$uuid] ?? null), fields: $fields);
				if (($target['dryRun'] ?? true) === false && $change !== PayloadDiff::UNCHANGED) {
					$objects[$uuid]        = array_replace(($objects[$uuid] ?? []), $fields);
					$this->store[$schema] = $objects;
				}

				return $change;
			}//end upsert()
		};

		$notes = $this->createMock(originalClassName: NoteSink::class);
		$notes->method('messages')->willReturn([]);

		$cases = $this->createMock(originalClassName: CaseIndex::class);
		$cases->method('find')->willReturnCallback(fn (string $uuid): ?array => ($this->store['case'][$uuid] ?? null));

		return new JiraTempoSyncRun(
			settings: new SyncSettings(appConfig: $appConfig),
			reader: self::reader(),
			upserter: $upserter,
			followUps: new CaseFollowUps(notes: $notes, follows: $this->createMock(originalClassName: FollowSink::class)),
			logger: new NullLogger(),
			cases: new JiraIssueCases(relations: new JiraCaseRelations(index: $cases))
		);
	}//end syncRun()
}//end class

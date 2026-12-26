<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Configuration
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

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use OCA\Integriq\Service\JiraTempoSync\CommentParts;
use OCA\Integriq\Service\JiraTempoSync\JiraCaseResult;
use OCA\Integriq\Service\JiraTempoSync\JiraCaseSplit;
use OCA\Integriq\Service\JiraTempoSync\JiraCaseStatus;
use OCA\Integriq\Service\JiraTempoSync\JiraCaseTags;
use OCA\Integriq\Service\JiraTempoSync\JiraCaseTypes;
use OCA\Integriq\Service\JiraTempoSync\JiraIssueCaseMapper;
use OCA\Integriq\Service\JiraTempoSync\TempoLeaveMapper;
use OCA\Integriq\Service\JiraTempoSync\TempoWorklogMapper;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;

/**
 * The mappings of `configurations/atlassian-jira-tempo` write what the JiraTempoSync classes write.
 *
 * Each case runs the hand-written class and the package mapping on the same synthetic
 * input, through OpenRegister's real mapping engine, and compares the payloads. The
 * organisation values the classes hold in code are read from those classes and handed
 * to the mappings as `settings`, exactly as the organisation overlay hands them in
 * production, so no organisation value is written into this test.
 *
 * This test goes with the classes once the parity gate passes (WP7).
 *
 * @spec openspec/changes/integration-configuration-packages/specs/jira-tempo-sync/spec.md#requirement-the-package-mappings-write-what-the-hand-written-sync-writes-req-jts-033
 */
final class JiraTempoPackageParityTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/atlassian-jira-tempo';

	private const FIXTURES = __DIR__ . '/../Service/JiraTempoSync/fixtures';

	private const SITE = 'https://example.atlassian.net';

	private const CASE_TYPE = '11111111-2222-5333-8444-555555555555';

	/**
	 * The engine, built once per test.
	 *
	 * @var MappingService
	 */
	private MappingService $engine;

	/**
	 * Build the engine.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->engine = OpenRegisterMappingEngine::mappingService(test: $this, accounts: ['ruth' => 'ruth']);
	}//end setUp()

	/**
	 * A package mapping by slug.
	 *
	 * @param string $slug The mapping slug.
	 *
	 * @return array<string, mixed>
	 */
	private static function mapping(string $slug): array {
		$path = self::PACKAGE . '/mappings/' . $slug . '.json';
		self::assertFileExists($path);

		return json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
	}//end mapping()

	/**
	 * A fixture by file name.
	 *
	 * @param string $name The file name.
	 *
	 * @return mixed
	 */
	private static function fixture(string $name): mixed {
		return json_decode((string)file_get_contents(self::FIXTURES . '/' . $name), true, 512, JSON_THROW_ON_ERROR);
	}//end fixture()

	/**
	 * A private constant of a class.
	 *
	 * @param string $class The class.
	 * @param string $name  The constant.
	 *
	 * @return mixed
	 */
	private static function constant(string $class, string $name): mixed {
		return (new ReflectionClassConstant($class, $name))->getValue();
	}//end constant()

	/**
	 * The settings the hand-written classes hold in code, in the package's settings shape.
	 *
	 * The base settings mapping gives the shape and the generic defaults; the values
	 * come from the classes, as the organisation overlay supplies them.
	 *
	 * @param string               $caseTypes `single` or `split`.
	 * @param array<string,string> $userMap   Account id => user id.
	 *
	 * @return array<string, mixed>
	 */
	private function settings(string $caseTypes, array $userMap): array {
		$settings = $this->engine->executeMapping(self::mapping('jira-tempo-settings'), ['trigger' => true]);

		return array_replace(
			$settings,
			[
				'site'          => self::SITE,
				'caseTypes'     => $caseTypes,
				'caseType'      => self::CASE_TYPE,
				'userMap'       => $userMap,
				'types'         => self::constant(JiraIssueCaseMapper::class, 'TYPES'),
				'priorities'    => self::constant(JiraIssueCaseMapper::class, 'PRIORITIES'),
				'trackerStatus' => self::constant(JiraIssueCaseMapper::class, 'TRACKER_STATUS'),
				'status'        => ['byName' => JiraCaseStatus::BY_NAME, 'byCategory' => JiraCaseStatus::BY_CATEGORY],
				'profiles'      => self::constant(JiraCaseTypes::class, 'PROFILES'),
				'routes'        => self::constant(JiraCaseTypes::class, 'ROUTES'),
				'tagFields'     => self::constant(JiraCaseTags::class, 'FIELD_TAGS'),
				'fields'        => [
					'sprint'        => JiraIssueCaseMapper::SPRINT_FIELD,
					'wontFix'       => JiraCaseResult::WONT_FIX_FIELD,
					'acceptance'    => JiraCaseSplit::ACCEPTANCE_FIELDS,
					'estimate'      => JiraCaseSplit::ESTIMATE_FIELDS,
					'tshirt'        => JiraCaseSplit::TSHIRT_FIELD,
					'firstResponse' => JiraCaseSplit::FIRST_RESPONSE_FIELD,
					'boardMeeting'  => JiraCaseSplit::BOARD_MEETING_FIELD,
				],
				'results'       => ['done' => 'Opgelost', 'withoutAction' => 'Geen actie nodig', 'types' => JiraCaseResult::RESULT_TYPES],
				'tempo'         => array_replace(
					$settings['tempo'],
					[
						'accountAttribute'  => '_Acount_',
						'wbsoAttribute'     => '_WBSO_',
						'leaveAccounts'     => TempoLeaveMapper::LEAVE_ACCOUNTS,
						'leaveReasonLabels' => ['holiday' => 'VERLOF', 'sick' => 'CONDUCTION/Verzuim'],
					]
				),
			]
		);
	}//end settings()

	/**
	 * Run the facts mapping and then one more, as the flow does.
	 *
	 * @param string               $slug     The mapping after the facts.
	 * @param array<string, mixed> $issue    The Jira issue.
	 * @param array<string, mixed> $settings The settings.
	 * @param array<string, mixed> $extra    More item fields.
	 *
	 * @return array<string, mixed>
	 */
	private function issueMapping(string $slug, array $issue, array $settings, array $extra=[]): array {
		$item          = ['issue' => $issue, 'settings' => $settings] + $extra;
		$item['facts'] = $this->engine->executeMapping(self::mapping('jira-issue-facts'), $item);

		return $this->engine->executeMapping(self::mapping($slug), $item);
	}//end issueMapping()

	/**
	 * The issues of every Jira fixture.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: array<string, string>, 2: array<string, string>}>
	 */
	public static function issues(): array {
		$cases = [];
		foreach (self::fixture('convergence.json')['issues'] as $issue) {
			$cases['convergence ' . $issue['key']] = [$issue, ['acc-1' => 'ruth'], []];
		}

		foreach (self::fixture('case-type-split.json') as $index => $row) {
			$cases['split ' . $index] = [$row['issue'], [], []];
		}

		foreach (self::fixture('jira-case-results.json') as $index => $row) {
			$cases['results ' . $index] = [$row['issue'], [], []];
		}

		$history = self::fixture('jira-status-history.json');
		$cases['status history'] = [$history['issue'], $history['userMap'], $history['categories']];

		return $cases;
	}//end issues()

	/**
	 * The case of an issue in single mode equals JiraIssueCaseMapper's.
	 *
	 * @param array<string, mixed>  $issue      The issue.
	 * @param array<string, string> $userMap    The user map.
	 * @param array<string, string> $categories Status id => category.
	 *
	 * @return void
	 */
	#[DataProvider('issues')]
	public function testCaseSingleMode(array $issue, array $userMap, array $categories): void {
		$old = (new JiraIssueCaseMapper(userMap: $userMap, site: self::SITE, caseType: self::CASE_TYPE, categories: $categories))->caseFor(issue: $issue);
		unset($old['@self']);
		if ((new JiraCaseResult())->resultFor(issue: $issue, caseId: 'x') !== null) {
			$old['result'] = (string)(new JiraCaseResult())->resultFor(issue: $issue, caseId: 'x')['@self']['id'];
		}

		$new = $this->issueMapping('jira-issue-to-case', $issue, $this->settings('single', $userMap), ['categories' => $categories]);

		$this->assertEquals(self::sorted(self::stored($old)), self::sorted($new));
	}//end testCaseSingleMode()

	/**
	 * The case of an issue in split mode equals JiraIssueCaseMapper's routed by JiraCaseSplit.
	 *
	 * @param array<string, mixed>  $issue      The issue.
	 * @param array<string, string> $userMap    The user map.
	 * @param array<string, string> $categories Status id => category.
	 *
	 * @return void
	 */
	#[DataProvider('issues')]
	public function testCaseSplitMode(array $issue, array $userMap, array $categories): void {
		$mapper = new JiraIssueCaseMapper(userMap: $userMap, site: self::SITE, caseType: self::CASE_TYPE, categories: $categories);
		$old    = (new JiraCaseSplit())->route(case: $mapper->caseFor(issue: $issue), issue: $issue);
		unset($old['@self']);
		if ((new JiraCaseResult())->resultFor(issue: $issue, caseId: 'x') !== null) {
			$old['result'] = (string)(new JiraCaseResult())->resultFor(issue: $issue, caseId: 'x')['@self']['id'];
		}

		$new = $this->issueMapping('jira-issue-to-case', $issue, $this->settings('split', $userMap), ['categories' => $categories]);

		$this->assertEquals(self::sorted(self::stored($old)), self::sorted($new));
	}//end testCaseSplitMode()

	/**
	 * The result of a done issue equals JiraCaseResult's, in both modes.
	 *
	 * @param array<string, mixed>  $issue      The issue.
	 * @param array<string, string> $userMap    The user map.
	 * @param array<string, string> $categories Status id => category.
	 *
	 * @return void
	 */
	#[DataProvider('issues')]
	public function testResult(array $issue, array $userMap, array $categories): void {
		$caseId = (new \OCA\Integriq\Service\JiraTempoSync\JiraIds())->uuid(kind: 'case', ident: (string)$issue['id']);
		$old    = (new JiraCaseResult())->resultFor(issue: $issue, caseId: $caseId);
		if ($old === null) {
			$this->assertNotSame('done', $issue['fields']['status']['statusCategory']['key'] ?? null);
			return;
		}

		foreach (['single' => $old, 'split' => (new JiraCaseSplit())->result(result: $old, issue: $issue)] as $mode => $expected) {
			unset($expected['@self']);
			$new = $this->issueMapping('jira-issue-to-result', $issue, $this->settings($mode, $userMap));
			$this->assertEquals($expected, $new, $mode);
		}
	}//end testResult()

	/**
	 * The notes of a comment equal JiraIssueCaseMapper's note cut by CommentParts, so a
	 * note the old load wrote is adopted on its text.
	 *
	 * @return void
	 */
	public function testCommentNotes(): void {
		$settings = $this->settings('single', ['acc-1' => 'ruth']);
		foreach (self::fixture('comment-parts.json') as $name => $case) {
			$comment = ['id' => '9' . strlen($name), 'body' => $case['job']['fullMessage'] ?? $case['job']['message'], 'author' => ['accountId' => 'acc-1'], 'created' => '2026-12-01T10:00:00.000+0100'];
			$note    = (new JiraIssueCaseMapper(userMap: ['acc-1' => 'ruth']))->noteFor(comment: $comment, caseUuid: 'c');
			$old     = array_column((new CommentParts())->split(note: $note), 'message');

			$new = $this->issueMapping('jira-comment-to-note', ['id' => '10001'], $settings, ['comment' => $comment]);

			$this->assertSame($old, array_column($new['parts'], 'message'), $name);
			$this->assertSame($comment['id'], explode('#', (string)$new['parts'][0]['externalId'])[0], $name);
			$this->assertSame('ruth', $new['author'], $name);
		}
	}//end testCommentNotes()

	/**
	 * The time entries of every worklog equal TempoWorklogMapper's.
	 *
	 * @return void
	 */
	public function testWorklogTimeEntries(): void {
		$fixture   = self::fixture('convergence.json');
		$issueKeys = array_column($fixture['issues'], 'key', 'id');
		$caseIndex = [];
		foreach (array_slice($fixture['issues'], 0, 2) as $issue) {
			$caseIndex[$issue['key']] = (new \OCA\Integriq\Service\JiraTempoSync\JiraIds())->uuid(kind: 'case', ident: (string)$issue['id']);
		}

		$worklogs   = $fixture['worklogs'];
		$worklogs[] = ['tempoWorklogId' => 5999, 'issue' => ['id' => $fixture['issues'][0]['id']], 'author' => ['accountId' => 'acc-1'], 'timeSpentSeconds' => 200000, 'billableSeconds' => 0, 'startDate' => '2026-12-15', 'description' => str_repeat('lang ', 500)];
		// One author is mapped to a Nextcloud user, so both the mapped and the unmapped author are covered.
		$userMap    = ['acc-1' => 'ruth'];
		$settings   = $this->settings('single', $userMap);
		$settings['tempo']['leaveAccounts'] = ['VERLOF' => 'holiday'];
		foreach ($worklogs as $worklog) {
			$old  = (new TempoWorklogMapper(issueKeys: array_map('strval', $issueKeys), caseIndex: $caseIndex))->entries(worklog: $worklog);
			$item = ['worklog' => $worklog, 'settings' => $settings, 'issueKeys' => array_map('strval', $issueKeys)];
			$wfacts = $this->engine->executeMapping(self::mapping('tempo-worklog-facts'), $item);
			if ($wfacts['isLeave'] === true) {
				$this->assertSame([], $old);
				continue;
			}

			$key        = $wfacts['issueKey'];
			$caseExists = isset($caseIndex[$key]);
			$new        = [];
			foreach ($wfacts['parts'] as $part) {
				$new[] = $this->engine->executeMapping(
					self::mapping('tempo-worklog-to-time-entry'),
					$item + ['wfacts' => $wfacts, 'part' => $part, 'caseUuid' => ($caseIndex[$key] ?? ''), 'caseExists' => $caseExists]
				);
			}

			$this->assertSame(array_map(static fn (array $entry): string => (string)$entry['@self']['id'], $old), array_column($new, 'uuid'));
			// Every part carries the worklog id the paged reconcile asks Tempo by; the old mapper had none.
			$this->assertSame(array_fill(0, count($new), (string)$worklog['tempoWorklogId']), array_map('strval', array_column($new, 'sourceRef')));
			// Every part counts for the user the author maps to, and for nobody when the author is not mapped (integriq#5292).
			$user = ($userMap[(string)($worklog['author']['accountId'] ?? '')] ?? null);
			foreach ($new as $entry) {
				$this->assertArrayHasKey('userId', $entry);
				$this->assertSame($user, $entry['userId'], (string)$worklog['tempoWorklogId']);
			}

			$new = array_map(
				static function (array $entry): array {
					unset($entry['sourceRef'], $entry['userId']);
					return $entry;
				},
				$new
			);

			// The package writes `sourceStatus` explicitly, so a new entry does not depend on a schema default.
			$expected = array_map(
				static function (array $entry): array {
					$entry = ['uuid' => $entry['@self']['id'], 'sourceStatus' => 'active'] + $entry;
					unset($entry['@self']);
					return $entry;
				},
				$old
			);
			$this->assertEquals(array_map([self::class, 'sorted'], $expected), array_map([self::class, 'sorted'], $new), (string)$worklog['tempoWorklogId']);
		}//end foreach
	}//end testWorklogTimeEntries()

	/**
	 * A coalesced leave period gives TempoLeaveMapper's leave request.
	 *
	 * @return void
	 */
	public function testLeaveRequests(): void {
		$worklogs = [];
		foreach (['2026-07-01', '2026-07-02', '2026-07-03', '2026-07-10'] as $index => $day) {
			$worklogs[] = ['tempoWorklogId' => (7000 + $index), 'author' => ['accountId' => 'acc:12345678901'], 'timeSpentSeconds' => 28800, 'startDate' => $day, 'attributes' => ['values' => [['key' => '_Acount_', 'value' => 'verlof']]]];
		}

		$worklogs[] = ['tempoWorklogId' => 7100, 'author' => ['accountId' => 'acc-1'], 'timeSpentSeconds' => 3600, 'startDate' => '2026-07-01', 'attributes' => ['values' => [['key' => '_Acount_', 'value' => 'CONDUCTION']]]];
		$userMap  = ['acc-1' => 'ruth'];
		$settings = $this->settings('single', $userMap);
		$old      = (new TempoLeaveMapper())->requests(worklogs: $worklogs, userMap: $userMap);

		$rows = [];
		foreach ($worklogs as $worklog) {
			$rows[] = $this->engine->executeMapping(self::mapping('tempo-worklog-to-leave-row'), ['worklog' => $worklog, 'settings' => $settings]);
		}

		$new = [];
		foreach (self::leaveGroups(rows: $rows) as $group) {
			$entries = array_map(static fn (array $row): array => [$row['day'], $row['hours']], $group['rows']);
			foreach (TempoLeaveMapper::coalesce(entries: $entries) as $range) {
				$range = ['start' => $range['start'], 'end' => $range['end'], 'count' => $range['bookings'], 'sum' => $range['hours']];
				$new[] = $this->engine->executeMapping(
					self::mapping('tempo-leave-to-leave-request'),
					['accountId' => $group['accountId'], 'leaveType' => $group['leaveType'], 'accountKeys' => array_values(array_unique(array_column($group['rows'], 'accountKey'))), 'range' => $range, 'settings' => $settings]
				);
			}
		}

		// Two deliberate differences from the class (Ruben, 22 Dec 2026): the reason names the
		// Tempo account keys, and a user no account resolves is left out, never invented.
		$keys     = ['holiday' => 'VERLOF', 'sick' => 'CONDUCTION'];
		$expected = array_map(
			static function (array $request) use ($keys): array {
				$request = ['uuid' => $request['@self']['id']] + $request;
				unset($request['@self']);
				$request['reason'] = preg_replace('/account .*\)$/', 'account ' . $keys[$request['leaveType']] . ')', $request['reason']);
				if (str_starts_with((string)$request['userId'], 'ex-') === true) {
					unset($request['userId']);
				}

				return $request;
			},
			$old
		);
		$this->assertEquals(array_map([self::class, 'sorted'], $expected), array_map([self::class, 'sorted'], $new));
	}//end testLeaveRequests()

	/**
	 * Leave rows grouped by author and leave type, as the aggregate step groups them.
	 *
	 * @param list<array<string, mixed>> $rows The rows.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function leaveGroups(array $rows): array {
		$groups = [];
		foreach ($rows as $row) {
			if ($row['leaveType'] === '' || $row['accountId'] === '') {
				continue;
			}

			$key = $row['accountId'] . "\0" . $row['leaveType'];
			$groups[$key] ??= ['accountId' => $row['accountId'], 'leaveType' => $row['leaveType'], 'rows' => []];
			$groups[$key]['rows'][] = $row;
		}

		return array_values($groups);
	}//end leaveGroups()

	/**
	 * The old loader's case as the store keeps it: the status history its JSON text (`[]`
	 * without a changelog; dossiq's `statusHistory` is a string), its status time in whole seconds in UTC.
	 *
	 * @param array<string, mixed> $case The old loader's case.
	 *
	 * @return array<string, mixed>
	 */
	private static function stored(array $case): array {
		$case['statusHistory'] = (string) ($case['statusHistory'] ?? '[]');
		if (isset($case['currentStatusEnteredAt']) === true) {
			$case['currentStatusEnteredAt'] = (new \DateTimeImmutable($case['currentStatusEnteredAt']))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:sP');
		}

		return $case;
	}//end stored()

	/**
	 * An array with its keys sorted at every level, lists kept in order.
	 *
	 * @param mixed $value The value.
	 *
	 * @return mixed
	 */
	private static function sorted(mixed $value): mixed {
		if (is_array($value) === false) {
			return $value;
		}

		if (array_is_list($value) === false) {
			ksort($value);
		}

		return array_map([self::class, 'sorted'], $value);
	}//end sorted()
}//end class

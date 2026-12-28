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

use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Tempo leave part of `configurations/atlassian-jira-tempo`, on synthetic data.
 *
 * Pins the leave account limited to issues (leave row and time entry path share one
 * gate), the user resolution of a leave request, the year window that keeps a period's
 * identity across a year boundary, the explicit `sourceStatus` of a time entry, and
 * the flow wiring around them.
 *
 * @spec openspec/changes/integrations-as-flow-configuration/tasks.md
 */
final class TempoLeavePackageTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/atlassian-jira-tempo';

	/**
	 * The engine, built once per test.
	 *
	 * @var MappingService
	 */
	private MappingService $engine;

	/**
	 * Build the engine with three synthetic Nextcloud accounts.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->engine = OpenRegisterMappingEngine::mappingService(
			test: $this,
			accounts: ['mapped' => 'mapped', 'mail@example.org' => 'bymail', 'Display Name' => 'byname']
		);
	}//end setUp()

	/**
	 * A package file, decoded.
	 *
	 * @param string $path The path inside the package.
	 *
	 * @return array<string, mixed>
	 */
	private static function file(string $path): array {
		return json_decode((string)file_get_contents(self::PACKAGE . '/' . $path), true, 512, JSON_THROW_ON_ERROR);
	}//end file()

	/**
	 * Run a package mapping.
	 *
	 * @param string               $slug The mapping slug.
	 * @param array<string, mixed> $item The item.
	 *
	 * @return array<string, mixed>
	 */
	private function map(string $slug, array $item): array {
		return $this->engine->executeMapping(self::file('mappings/' . $slug . '.json'), $item);
	}//end map()

	/**
	 * The package settings with a synthetic organisation's leave accounts.
	 *
	 * @param array<string, list<string>> $issues The leaveAccountIssues setting.
	 *
	 * @return array<string, mixed>
	 */
	private function settings(array $issues): array {
		$settings          = $this->map('jira-tempo-settings', ['trigger' => true]);
		$settings['tempo'] = array_replace(
			$settings['tempo'],
			[
				'accountAttribute'   => '_Account_',
				'leaveAccounts'      => ['ILLNESS' => 'sick', 'HOLIDAY' => 'holiday'],
				'leaveAccountIssues' => $issues,
			]
		);
		$settings['userMap'] = ['acc-mapped' => 'mapped'];

		return $settings;
	}//end settings()

	/**
	 * A synthetic worklog.
	 *
	 * @param string $account The Tempo account key.
	 * @param string $issueId The Jira issue id.
	 *
	 * @return array<string, mixed>
	 */
	private static function worklog(string $account, string $issueId): array {
		return [
			'tempoWorklogId'   => 9001,
			'issue'            => ['id' => (int)$issueId],
			'author'           => ['accountId' => 'acc-mapped'],
			'timeSpentSeconds' => 28800,
			'billableSeconds'  => 0,
			'startDate'        => '2026-12-28',
			'attributes'       => ['values' => [['key' => '_Account_', 'value' => strtolower($account)]]],
		];
	}//end worklog()

	/**
	 * Account, issue, the leave type expected.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function accountIssues(): array {
		return [
			'limited account on its first issue'  => ['ILLNESS', '500', 'sick'],
			'limited account on its second issue' => ['ILLNESS', '501', 'sick'],
			'limited account on another issue'    => ['ILLNESS', '999', ''],
			'unlimited account on any issue'      => ['HOLIDAY', '999', 'holiday'],
			'no leave account'                    => ['PROJECT', '500', ''],
		];
	}//end accountIssues()

	/**
	 * The leave row and the time entry facts share one gate.
	 *
	 * @param string $account  The Tempo account key.
	 * @param string $issueId  The Jira issue id.
	 * @param string $expected The leave type, or '' when not leave.
	 *
	 * @return void
	 */
	#[DataProvider('accountIssues')]
	public function testALeaveAccountCanBeLimitedToIssues(string $account, string $issueId, string $expected): void {
		$item = ['worklog' => self::worklog(account: $account, issueId: $issueId), 'settings' => $this->settings(['ILLNESS' => ['500', '501']]), 'issueKeys' => []];

		$row = $this->map('tempo-worklog-to-leave-row', $item);
		$this->assertSame($expected, $row['leaveType']);
		$this->assertSame($expected === '' ? '' : $account, $row['accountKey']);
		$this->assertSame($expected !== '', $this->map('tempo-worklog-facts', $item)['isLeave']);
	}//end testALeaveAccountCanBeLimitedToIssues()

	/**
	 * Without leaveAccountIssues every leave account counts on every issue.
	 *
	 * @return void
	 */
	public function testWithoutIssueLimitsTheAccountAloneDecides(): void {
		$item = ['worklog' => self::worklog(account: 'ILLNESS', issueId: '999'), 'settings' => $this->settings([])];

		$this->assertSame('sick', $this->map('tempo-worklog-to-leave-row', $item)['leaveType']);
	}//end testWithoutIssueLimitsTheAccountAloneDecides()

	/**
	 * The read window of a leave row runs from December before to January after its year.
	 *
	 * @return void
	 */
	public function testTheReadWindowWidensTheYear(): void {
		$row = $this->map('tempo-worklog-to-leave-row', ['worklog' => self::worklog(account: 'HOLIDAY', issueId: '1'), 'settings' => $this->settings([])]);

		$this->assertSame(['2026', '2025-12-01', '2027-01-31'], [$row['year'], $row['readFrom'], $row['readTo']]);
	}//end testTheReadWindowWidensTheYear()

	/**
	 * Period start, end, the run's year, whether the run writes it.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
	 */
	public static function periods(): array {
		return [
			'inside the year'                => ['2027-03-01', '2027-03-05', '2027', 'yes'],
			'crossing into the year'         => ['2026-12-21', '2027-01-01', '2027', 'yes'],
			'crossing out of the year'       => ['2027-12-30', '2028-01-02', '2027', 'yes'],
			'wholly in the year before'      => ['2026-12-01', '2026-12-10', '2027', 'no'],
			'wholly in the year after'       => ['2028-01-05', '2028-01-10', '2027', 'no'],
			'the same crossing, year before' => ['2026-12-21', '2027-01-01', '2026', 'yes'],
		];
	}//end periods()

	/**
	 * A run writes a period that touches its year, with the period's own first day.
	 *
	 * @param string $start    The first day.
	 * @param string $end      The last day.
	 * @param string $year     The run's year.
	 * @param string $expected 'yes' or 'no'.
	 *
	 * @return void
	 */
	#[DataProvider('periods')]
	public function testARunWritesThePeriodsThatTouchItsYear(string $start, string $end, string $year, string $expected): void {
		$window = $this->map('tempo-leave-period-window', ['range' => ['start' => $start, 'end' => $end], 'run' => ['year' => $year]]);

		$this->assertSame($expected, $window['keep']);
	}//end testARunWritesThePeriodsThatTouchItsYear()

	/**
	 * A period crossing a year has one identity, whichever year a run reads.
	 *
	 * @return void
	 */
	public function testAPeriodCrossingAYearKeepsOneIdentity(): void {
		$range = ['start' => '2026-12-21', 'end' => '2027-01-01', 'count' => 8, 'sum' => 64];
		$uuids = [];
		foreach (['2026', '2027'] as $year) {
			$item    = ['accountId' => 'acc-mapped', 'leaveType' => 'holiday', 'accountKeys' => ['HOLIDAY'], 'range' => $range, 'run' => ['year' => $year], 'settings' => $this->settings([])];
			$uuids[] = $this->map('tempo-leave-to-leave-request', $item)['uuid'];
		}

		$this->assertSame($uuids[0], $uuids[1]);
	}//end testAPeriodCrossingAYearKeepsOneIdentity()

	/**
	 * Author, the user the request gets (null: left out).
	 *
	 * @return array<string, array{0: string, 1: array<string, string>, 2: string|null}>
	 */
	public static function authors(): array {
		return [
			'through the user map'     => ['acc-mapped', [], 'mapped'],
			'through the e-mail'       => ['acc-other', ['emailAddress' => 'mail@example.org', 'displayName' => 'Display Name'], 'bymail'],
			'through the display name' => ['acc-other', ['emailAddress' => 'nobody@example.org', 'displayName' => 'Display Name'], 'byname'],
			'unresolved'               => ['acc-other', ['emailAddress' => 'nobody@example.org', 'displayName' => 'Nobody'], null],
			'no author read'           => ['acc-other', [], null],
		];
	}//end authors()

	/**
	 * A leave request's user is resolved, never invented, and is approved under import.
	 *
	 * @param string                $accountId The Jira account id.
	 * @param array<string, string> $author    The Jira user.
	 * @param string|null           $expected  The user, or null when left out.
	 *
	 * @return void
	 */
	#[DataProvider('authors')]
	public function testALeaveRequestResolvesItsUser(string $accountId, array $author, ?string $expected): void {
		$range   = ['start' => '2026-07-01', 'end' => '2026-07-03', 'count' => 3, 'sum' => 24];
		$person  = $this->map('tempo-leave-person', ['accountId' => $accountId, 'author' => $author, 'settings' => $this->settings([])]);
		$request = $this->map(
			'tempo-leave-to-leave-request',
			['accountId' => $accountId, 'leaveType' => 'sick', 'accountKeys' => ['ILLNESS'], 'range' => $range, 'person' => $person, 'employeeFound' => [], 'settings' => $this->settings([])]
		);

		$this->assertSame($expected ?? '', (string)($person['uid'] ?? ''));

		$this->assertSame($expected, $request['userId'] ?? null);
		$this->assertSame('approved', $request['status']);
		$this->assertSame('Gemigreerd uit Tempo (3 boeking(en), account ILLNESS)', $request['reason']);
	}//end testALeaveRequestResolvesItsUser()

	/**
	 * A time entry is written with an explicit sourceStatus; the flow freezes a stored one.
	 *
	 * @return void
	 */
	public function testATimeEntryCarriesItsSourceStatus(): void {
		$mapping = self::file('mappings/tempo-worklog-to-time-entry.json');
		$this->assertSame('active', $mapping['mapping']['sourceStatus']);

		$write = self::node(flow: self::file('flows/tempo-worklog-upsert.json'), id: 'entry-write');
		$this->assertContains('sourceStatus', $write['config']['keep']['fields']);
	}//end testATimeEntryCarriesItsSourceStatus()

	/**
	 * The tempo-leave flow reads the wide window, re-reads its settings after both
	 * aggregates, writes only the periods of its year, and imports approved requests.
	 *
	 * @return void
	 */
	public function testTheLeaveFlowIsWiredForTheYearWindow(): void {
		$flow  = self::file('flows/tempo-leave.json');
		$edges = array_map(static fn (array $edge): string => $edge['from'] . '>' . $edge['to'], $flow['edges']);

		foreach (['year-read>year-settings', 'year-settings>year-each', 'year-each>tidy', 'tidy>year-row', 'flatten>author-read', 'author-read>request-settings', 'request-settings>person', 'person>person-known', 'person-known>employee-read', 'employee-read>employee-known', 'employee-known>period-each', 'period-each>period-window', 'period-window>period-in-year', 'period-in-year>request-map'] as $edge) {
			$this->assertContains($edge, $edges);
		}

		$this->assertNotContains('period-each>request-map', $edges);
		$this->assertSame(['from' => '{{leaveRow.readFrom}}', 'to' => '{{leaveRow.readTo}}'], array_intersect_key(self::node(flow: $flow, id: 'year-read')['config']['query'], ['from' => 1, 'to' => 1]));
		$this->assertSame(['leaveRow' => 'run'], self::node(flow: $flow, id: 'tidy')['config']['rename']);
		$this->assertContains('run.year', self::node(flow: $flow, id: 'periods')['config']['groupBy']);
		$this->assertContains('leaveRow.readFrom', self::node(flow: $flow, id: 'author-years')['config']['groupBy']);

		$write = self::node(flow: $flow, id: 'request-write')['config'];
		$this->assertSame(['import', true], [$write['lifecycle'], $write['keep']['unmapped']]);
	}//end testTheLeaveFlowIsWiredForTheYearWindow()

	/**
	 * A person's year of worklogs is exploded without copying the year onto every worklog.
	 *
	 * The settings are read once before the explode and kept as a run constant, and each
	 * worklog item keeps only the author-year's leave row. With `keepRecord` each of up to
	 * 5,000 items carried the whole year response and the settings, which ran a 512 MB
	 * worker out of memory on cloud.conduction.nl (integriq#5281).
	 *
	 * @return void
	 */
	public function testTheYearIsExplodedWithoutCopyingItOntoEveryWorklog(): void {
		$flow  = self::file('flows/tempo-leave.json');
		$edges = array_map(static fn (array $edge): string => $edge['from'] . '>' . $edge['to'], $flow['edges']);

		$this->assertNotContains('year-read>year-each', $edges, 'the settings are read before the explode, not per worklog');
		$this->assertNotContains('tidy>year-settings', $edges, 'the settings are read before the explode, not per worklog');

		$explode = self::node(flow: $flow, id: 'year-each')['config'];
		$this->assertArrayNotHasKey('keepRecord', $explode);
		$this->assertSame(['leaveRow'], $explode['keep']);

		$this->assertSame(['settings'], self::node(flow: $flow, id: 'year-settings')['runConstants']);
	}//end testTheYearIsExplodedWithoutCopyingItOntoEveryWorklog()

	/**
	 * A node of a flow by id.
	 *
	 * @param array<string, mixed> $flow The flow.
	 * @param string               $id   The node id.
	 *
	 * @return array<string, mixed>
	 */
	private static function node(array $flow, string $id): array {
		foreach ($flow['nodes'] as $node) {
			if ($node['id'] === $id) {
				return $node;
			}
		}

		self::fail('No node ' . $id);
	}//end node()
}//end class

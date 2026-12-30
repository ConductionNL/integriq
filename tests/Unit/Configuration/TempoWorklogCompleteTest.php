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
 * A Tempo worklog and a Tempo leave period land complete in humaniq.
 *
 * Runs the Tempo mappings through OpenRegister's real mapping engine and reads the
 * flows that look the Employee up, guard the write and name the owner.
 *
 * @spec openspec/changes/tempo-worklog-complete-in-humaniq/specs/jira-tempo-sync/spec.md
 */
final class TempoWorklogCompleteTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/atlassian-jira-tempo';

	private const EMPLOYEE = 'aaaaaaaa-1111-4222-8333-444444444444';

	private const CASE_UUID = 'cccccccc-1111-4222-8333-444444444444';

	/**
	 * The mapping engine.
	 *
	 * @var MappingService
	 */
	private MappingService $engine;

	/**
	 * Build the engine with synthetic Nextcloud accounts.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->engine = OpenRegisterMappingEngine::mappingService(test: $this, accounts: ['ruth' => 'ruth', 'ruth@example.org' => 'ruth']);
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
		return $this->engine->executeMapping(self::file(path: 'mappings/' . $slug . '.json'), $item);
	}//end map()

	/**
	 * The package settings with a synthetic organisation's values.
	 *
	 * @param array<string, mixed> $tempo Tempo settings to replace.
	 *
	 * @return array<string, mixed>
	 */
	private function settings(array $tempo=[]): array {
		$settings            = $this->map(slug: 'jira-tempo-settings', item: ['trigger' => true]);
		$settings['userMap'] = ['acc-ruth' => 'ruth'];
		$settings['tempo']   = array_replace($settings['tempo'], ['accountAttribute' => '_Account_', 'caseObjectType' => 'dossiq:case'], $tempo);

		return $settings;
	}//end settings()

	/**
	 * Map one worklog as `tempo-worklog-upsert` does.
	 *
	 * @param array<string, mixed> $worklog  Worklog fields over a default.
	 * @param array<string, mixed> $settings The settings.
	 * @param array<string, mixed> $item     Item fields over a default.
	 *
	 * @return array<string, mixed> The time entry.
	 */
	private function entry(array $worklog=[], array $settings=[], array $item=[]): array {
		$worklog = array_replace(
			[
				'tempoWorklogId'   => 4711,
				'issue'            => ['id' => 10001],
				'author'           => ['accountId' => 'acc-ruth'],
				'timeSpentSeconds' => 7200,
				'billableSeconds'  => 3600,
				'startDate'        => '2026-12-21',
				'startTime'        => '09:00:00',
				'description'      => 'Reviewed the import',
				'attributes'       => ['values' => []],
			],
			$worklog
		);
		$settings = $settings === [] ? $this->settings() : $settings;
		$wfacts   = $this->map(slug: 'tempo-worklog-facts', item: ['worklog' => $worklog, 'settings' => $settings, 'issueKeys' => ['10001' => 'OC-350']]);

		return $this->map(
			slug: 'tempo-worklog-to-time-entry',
			item: array_replace(
				[
					'worklog'       => $worklog,
					'wfacts'        => $wfacts,
					'part'          => $wfacts['parts'][0],
					'caseUuid'      => self::CASE_UUID,
					'caseExists'    => true,
					'caseFound'     => [['id' => self::CASE_UUID, 'tags' => ['WBSO', 'publicatie:nog-niet']]],
					'settings'      => $settings,
					'authorUid'     => 'ruth',
					'employeeFound' => [['id' => self::EMPLOYEE, 'nextcloudUserId' => 'ruth']],
				],
				$item
			)
		);
	}//end entry()

	/**
	 * A node of a flow by id.
	 *
	 * @param array<string, mixed> $flow The flow.
	 * @param string               $id   The node id.
	 *
	 * @return array<string, mixed>
	 */
	private static function node(array $flow, string $id): array {
		$nodes = array_column($flow['nodes'], null, 'id');
		self::assertArrayHasKey($id, $nodes);

		return $nodes[$id];
	}//end node()

	/**
	 * The edges of a flow as `from>to`.
	 *
	 * @param array<string, mixed> $flow The flow.
	 *
	 * @return array<int, string>
	 */
	private static function edges(array $flow): array {
		return array_map(static fn (array $edge): string => $edge['from'] . '>' . $edge['to'], $flow['edges']);
	}//end edges()

	/**
	 * An entry of an author with an Employee names that Employee and that user.
	 *
	 * @return void
	 */
	public function testTheEntryNamesTheRealEmployee(): void {
		$entry = $this->entry();

		$this->assertSame(self::EMPLOYEE, $entry['employeeId']);
		$this->assertSame('ruth', $entry['userId']);
	}//end testTheEntryNamesTheRealEmployee()

	/**
	 * The upsert books nothing for an author outside the user map or without an Employee, and the write names the employee's account as owner.
	 *
	 * @return void
	 */
	public function testTheUpsertBooksOnlyForARealEmployeeOwnedByThem(): void {
		$flow  = self::file(path: 'flows/tempo-worklog-upsert.json');
		$edges = self::edges(flow: $flow);

		foreach (['author-user>author-known', 'author-known>employee-read', 'employee-read>employee-known', 'employee-known>parts'] as $edge) {
			$this->assertContains($edge, $edges);
		}

		$this->assertNotContains('employee-read>parts', $edges);
		$this->assertSame(['!!' => [['var' => 'json.authorUid']]], self::node(flow: $flow, id: 'author-known')['config']['condition']);
		$this->assertSame(
			['and' => [['!!' => [['var' => 'json.employeeFound.0']]], ['==' => [['var' => 'json.employeeFound.0.nextcloudUserId'], ['var' => 'json.authorUid']]]]],
			self::node(flow: $flow, id: 'employee-known')['config']['condition']
		);

		$write = self::node(flow: $flow, id: 'entry-write')['config'];
		$this->assertSame(['{{authorUid}}'], $write['owner']);
		$this->assertNotContains('domainObjectRef', $write['keep']['fields'], 'a resync must be able to fill the case link');
	}//end testTheUpsertBooksOnlyForARealEmployeeOwnedByThem()

	/**
	 * Tempo attribute value, the WBSO flag expected (null: left out).
	 *
	 * @return array<string, array{0: array<int, array<string, mixed>>, 1: bool|null}>
	 */
	public static function wbsoAttributes(): array {
		return [
			'checked'          => [[['key' => '_WBSO_', 'value' => 'true']], true],
			'listed yes'       => [[['key' => '_WBSO_', 'value' => 'WBSO']], true],
			'unchecked'        => [[['key' => '_WBSO_', 'value' => 'false']], false],
			'other value'      => [[['key' => '_WBSO_', 'value' => 'nee']], false],
			'attribute absent' => [[['key' => '_Account_', 'value' => 'DEV']], null],
		];
	}//end wbsoAttributes()

	/**
	 * The WBSO flag follows the Tempo work attribute, and is left out when the worklog does not carry it.
	 *
	 * @param array<int, array<string, mixed>> $values   The worklog's attribute values.
	 * @param bool|null                        $expected The flag, or null when left out.
	 *
	 * @return void
	 */
	#[DataProvider('wbsoAttributes')]
	public function testWbsoFollowsTheTempoAttribute(array $values, ?bool $expected): void {
		$entry = $this->entry(worklog: ['attributes' => ['values' => $values]], settings: $this->settings(tempo: ['wbsoAttribute' => '_WBSO_']));

		$this->assertSame($expected, $entry['wbso'] ?? null);
		$this->assertSame($expected !== null, array_key_exists('wbso', $entry));
	}//end testWbsoFollowsTheTempoAttribute()

	/**
	 * Without a configured attribute the flag is left out, so a stored or hand-set value stays.
	 *
	 * @return void
	 */
	public function testWithoutAWbsoAttributeTheFlagIsLeftOut(): void {
		$entry = $this->entry(worklog: ['attributes' => ['values' => [['key' => '_WBSO_', 'value' => 'true']]]]);

		$this->assertArrayNotHasKey('wbso', $entry);
	}//end testWithoutAWbsoAttributeTheFlagIsLeftOut()

	/**
	 * The case tag decides WBSO only when the organisation opts in, and only when the attribute is missing.
	 *
	 * @return void
	 */
	public function testACaseTagDecidesWbsoOnlyWhenOptedIn(): void {
		$optIn = $this->settings(tempo: ['wbsoAttribute' => '_WBSO_', 'wbsoCaseTags' => ['wbso']]);

		$this->assertTrue($this->entry(settings: $optIn)['wbso']);
		$this->assertFalse($this->entry(settings: $optIn, item: ['caseFound' => [['id' => self::CASE_UUID, 'tags' => ['bug']]]])['wbso']);
		$this->assertFalse($this->entry(worklog: ['attributes' => ['values' => [['key' => '_WBSO_', 'value' => 'false']]]], settings: $optIn)['wbso'], 'the attribute wins over the tag');
		$this->assertArrayNotHasKey('wbso', $this->entry(settings: $optIn, item: ['caseExists' => false, 'caseFound' => []]));
		$this->assertArrayNotHasKey('wbso', $this->entry(settings: $this->settings(tempo: ['wbsoAttribute' => '_WBSO_'])), 'off by default');
	}//end testACaseTagDecidesWbsoOnlyWhenOptedIn()

	/**
	 * A worklog with a start time is clocked in UTC from the organisation's time zone.
	 *
	 * @return void
	 */
	public function testAWorklogWithAStartTimeIsClocked(): void {
		$winter = $this->entry();
		$summer = $this->entry(worklog: ['startDate' => '2026-07-01', 'startTime' => '13:30:00', 'timeSpentSeconds' => 5400]);

		$this->assertSame('2026-12-21T08:00:00+00:00', $winter['startedAt']);
		$this->assertSame('2026-12-21T10:00:00+00:00', $winter['endedAt']);
		$this->assertSame('2026-07-01T11:30:00+00:00', $summer['startedAt']);
		$this->assertSame('2026-07-01T13:00:00+00:00', $summer['endedAt']);
	}//end testAWorklogWithAStartTimeIsClocked()

	/**
	 * Worklog fields, why the entry stays booked to its day.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function dayBookings(): array {
		return [
			'no start time'                 => [['startTime' => null]],
			'local midnight is another UTC day' => [['startTime' => '00:30:00']],
			'split over the daily maximum'  => [['timeSpentSeconds' => 30 * 3600]],
			'no seconds'                    => [['timeSpentSeconds' => 0]],
		];
	}//end dayBookings()

	/**
	 * A worklog humaniq would stamp on another day, or that is split, stays booked to its day.
	 *
	 * @param array<string, mixed> $worklog The worklog fields.
	 *
	 * @return void
	 */
	#[DataProvider('dayBookings')]
	public function testSomeWorklogsStayBookedToTheirDay(array $worklog): void {
		$entry = $this->entry(worklog: $worklog);

		$this->assertNull($entry['startedAt']);
		$this->assertNull($entry['endedAt']);
		$this->assertSame('2026-12-21', $entry['date']);
	}//end testSomeWorklogsStayBookedToTheirDay()

	/**
	 * Worklog description, the entry description expected.
	 *
	 * @return array<string, array{0: string|null, 1: string|null}>
	 */
	public static function descriptions(): array {
		return [
			'own text'                => ['Reviewed the import', 'Reviewed the import'],
			'none'                    => [null, null],
			'empty'                   => ['', null],
			'Tempo default in Dutch'  => ['Werken aan issue OC-350', null],
			'Tempo default in English' => ['Working on issue OC-350', null],
			'own text naming a key'   => ['Werken aan issue OC-350 en de review', 'Werken aan issue OC-350 en de review'],
		];
	}//end descriptions()

	/**
	 * The description is the worklog's own, never the Jira key standing in for a missing one.
	 *
	 * @param string|null $description The worklog description.
	 * @param string|null $expected    The entry description.
	 *
	 * @return void
	 */
	#[DataProvider('descriptions')]
	public function testTheDescriptionIsNeverTheJiraKey(?string $description, ?string $expected): void {
		$this->assertSame($expected, $this->entry(worklog: ['description' => $description])['description']);
	}//end testTheDescriptionIsNeverTheJiraKey()

	/**
	 * An entry links its case whenever the case exists, so a resync links an entry written before its case.
	 *
	 * @return void
	 */
	public function testAResyncLinksTheCaseThatArrivedLater(): void {
		$before = $this->entry(item: ['caseExists' => false, 'caseFound' => []]);
		$after  = $this->entry();

		$this->assertNull($before['domainObjectRef']);
		$this->assertSame(self::CASE_UUID, $after['domainObjectRef']);
		$this->assertSame('dossiq:case', $after['domainObjectType']);
	}//end testAResyncLinksTheCaseThatArrivedLater()

	/**
	 * A mapped Jira project books to the organisation's project; an unmapped one keeps the derived id.
	 *
	 * @return void
	 */
	public function testAMappedProjectBooksToTheRealProject(): void {
		$mapped   = $this->entry(settings: $this->settings(tempo: ['projectMap' => ['OC' => 'dddddddd-1111-4222-8333-444444444444']]));
		$unmapped = $this->entry();

		$this->assertSame('dddddddd-1111-4222-8333-444444444444', $mapped['projectId']);
		$this->assertNotSame('', (string)$unmapped['projectId']);
		$this->assertNotSame($mapped['projectId'], $unmapped['projectId']);
	}//end testAMappedProjectBooksToTheRealProject()

	/**
	 * Billable stays a yes or no: humaniq has no field for partly billable hours.
	 *
	 * @return void
	 */
	public function testBillableIsAnyBillableSeconds(): void {
		$this->assertTrue($this->entry()['billable']);
		$this->assertFalse($this->entry(worklog: ['billableSeconds' => 0])['billable']);
	}//end testBillableIsAnyBillableSeconds()

	/**
	 * The entry carries no approval state: humaniq copies it from the timesheet and ignores a written one.
	 *
	 * @return void
	 */
	public function testTheEntryLeavesTheApprovalStateToHumaniq(): void {
		$this->assertArrayNotHasKey('approvalState', $this->entry());
	}//end testTheEntryLeavesTheApprovalStateToHumaniq()

	/**
	 * A leave request names the person's real Employee, and none when the lookup found another.
	 *
	 * @return void
	 */
	public function testALeaveRequestNamesTheRealEmployee(): void {
		$person = $this->map(slug: 'tempo-leave-person', item: ['accountId' => 'acc-ruth', 'author' => [], 'settings' => $this->settings()]);
		$item   = [
			'accountId'     => 'acc-ruth',
			'leaveType'     => 'holiday',
			'accountKeys'   => ['HOLIDAY'],
			'range'         => ['start' => '2026-08-03', 'end' => '2026-08-07', 'count' => 5, 'sum' => 40],
			'person'        => $person,
			'employeeFound' => [['id' => self::EMPLOYEE, 'nextcloudUserId' => 'ruth']],
			'settings'      => $this->settings(),
		];

		$this->assertSame('ruth', $person['uid']);
		$this->assertSame(self::EMPLOYEE, $this->map(slug: 'tempo-leave-to-leave-request', item: $item)['employeeId']);
		$this->assertSame('ruth', $this->map(slug: 'tempo-leave-to-leave-request', item: $item)['userId']);
		$this->assertNull($this->map(slug: 'tempo-leave-to-leave-request', item: [...$item, 'employeeFound' => [['id' => self::EMPLOYEE, 'nextcloudUserId' => 'other']]])['employeeId']);
	}//end testALeaveRequestNamesTheRealEmployee()

	/**
	 * The leave flow writes requests only for a person with an Employee, owned by their account.
	 *
	 * @return void
	 */
	public function testTheLeaveFlowWritesOnlyForARealEmployeeOwnedByThem(): void {
		$flow  = self::file(path: 'flows/tempo-leave.json');
		$edges = self::edges(flow: $flow);

		$this->assertNotContains('request-settings>period-each', $edges);
		$this->assertSame(['nextcloudUserId' => '{{person.uid}}'], self::node(flow: $flow, id: 'employee-read')['config']['filters']);
		$this->assertSame('humaniq', self::node(flow: $flow, id: 'employee-read')['config']['register']);
		$this->assertSame(['!!' => [['var' => 'json.person.uid']]], self::node(flow: $flow, id: 'person-known')['config']['condition']);
		$this->assertSame(['{{person.uid}}'], self::node(flow: $flow, id: 'request-write')['config']['owner']);

		$package = self::file(path: 'integriq-configuration.json');
		$this->assertContains('mappings/tempo-leave-person.json', $package['files']['mappings']);
	}//end testTheLeaveFlowWritesOnlyForARealEmployeeOwnedByThem()

	/**
	 * Map an entry back to Tempo as `tempo-worklog-outbound` does.
	 *
	 * @param array<string, mixed>             $entry    The entry fields over a default.
	 * @param array<int, array<string, mixed>> $employee What the Employee read returned.
	 *
	 * @return array<string, mixed> The worklog.
	 */
	private function outbound(array $entry, array $employee): array {
		$settings            = $this->settings();
		$settings['userMap'] = ['acc-ruth' => 'ruth', 'acc-ann' => 'ann'];
		$case                = ['uuid' => self::CASE_UUID, 'originSystem' => 'jira-cloud', 'originIdentifier' => 'OC-350'];
		$entry               = array_replace(
			[
				'uuid'             => 'eeeeeeee-1111-4222-8333-444444444444',
				'employeeId'       => self::EMPLOYEE,
				'domainObjectType' => 'dossiq:case',
				'domainObjectRef'  => self::CASE_UUID,
				'hours'            => 2,
				'date'             => '2026-12-21',
				'@self'            => ['owner' => 'ann'],
			],
			$entry
		);

		return $this->map(slug: 'time-entry-to-tempo-worklog', item: ['entry' => $entry, 'employeeFound' => $employee, 'case' => $case, 'contract' => null, 'settings' => $settings]);
	}//end outbound()

	/**
	 * The worklog's author is the Jira account of the entry's Employee, before its owner.
	 *
	 * @return void
	 */
	public function testTheOutboundAuthorIsTheEmployeesAccount(): void {
		$this->assertSame('acc-ruth', $this->outbound(entry: [], employee: [['id' => self::EMPLOYEE, 'nextcloudUserId' => 'ruth']])['authorAccountId']);
		$this->assertSame('acc-ruth', $this->outbound(entry: ['userId' => 'ruth'], employee: [])['authorAccountId'], 'the entry\'s copy of the account stands in');
		$this->assertSame('acc-ann', $this->outbound(entry: [], employee: [['id' => 'another', 'nextcloudUserId' => 'ruth']])['authorAccountId'], 'another Employee is not taken');
	}//end testTheOutboundAuthorIsTheEmployeesAccount()

	/**
	 * An entry imported with a derived employee id still finds its Jira account.
	 *
	 * @return void
	 */
	public function testAnOldImportedEntryStillFindsItsAccount(): void {
		$derived = (string)$this->engine->executeMapping(['mapping' => ['id' => "{{ uuidFor('jira:employee:acc-ruth', 'url') }}"], 'passThrough' => false], [])['id'];

		$this->assertSame('acc-ruth', $this->outbound(entry: ['employeeId' => $derived], employee: [])['authorAccountId']);
	}//end testAnOldImportedEntryStillFindsItsAccount()

	/**
	 * A clocked entry tells Tempo its local start; a day booking gives only the day.
	 *
	 * @return void
	 */
	public function testAClockedEntryGivesTempoItsLocalStart(): void {
		$clocked = $this->outbound(entry: ['startedAt' => '2026-12-21T08:00:00+00:00'], employee: [])['payload'];
		$day     = $this->outbound(entry: [], employee: [])['payload'];

		$this->assertSame(['2026-12-21', '09:00:00'], [$clocked['startDate'], $clocked['startTime']]);
		$this->assertSame('2026-12-21', $day['startDate']);
		$this->assertArrayNotHasKey('startTime', $day);
	}//end testAClockedEntryGivesTempoItsLocalStart()

	/**
	 * The outbound flow reads the entry's Employee and goes on when it cannot.
	 *
	 * @return void
	 */
	public function testTheOutboundFlowReadsTheEmployee(): void {
		$read = self::node(flow: self::file(path: 'flows/tempo-worklog-outbound.json'), id: 'employee-read');

		$this->assertSame(['id' => '{{entry.employeeId}}'], $read['config']['filters']);
		$this->assertSame('continue', $read['onError']);
	}//end testTheOutboundFlowReadsTheEmployee()
}//end class

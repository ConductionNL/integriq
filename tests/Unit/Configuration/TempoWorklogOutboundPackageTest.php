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
use PHPUnit\Framework\TestCase;

/**
 * The Tempo worklog write-back of `configurations/atlassian-jira-tempo`, on synthetic data.
 *
 * Pins the mapping from a humaniq time entry to a Tempo worklog (issue, author, seconds,
 * description naming the cloud author, the stored Tempo id) and the flow wiring: created
 * and edited entries start it, a delete does not, the inbound Tempo flows' writes are
 * ignored, and only a new worklog stamps its id on the entry.
 *
 * @spec openspec/specs/jira-tempo-sync/spec.md
 */
final class TempoWorklogOutboundPackageTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/atlassian-jira-tempo';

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
		$this->engine = OpenRegisterMappingEngine::mappingService(test: $this, accounts: ['mapped' => 'mapped']);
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
	 * The employee uuid an imported entry carries for a Jira account.
	 *
	 * @param string $account The Jira account id.
	 *
	 * @return string
	 */
	private function employeeOf(string $account): string {
		$mapping = ['mapping' => ['id' => "{{ uuidFor('jira:employee:" . $account . "', 'url') }}"], 'passThrough' => false];
		return (string)$this->engine->executeMapping($mapping, [])['id'];
	}//end employeeOf()

	/**
	 * The worklog mapping for an entry, with a synthetic organisation's user map.
	 *
	 * @param array<string, mixed>      $entry The time entry.
	 * @param array<string, mixed>|null $case  The entry's case.
	 *
	 * @return array<string, mixed>
	 */
	private function worklog(array $entry, ?array $case, ?array $contract=null): array {
		$settings            = $this->map(slug: 'jira-tempo-settings', item: ['trigger' => true]);
		$settings['userMap'] = ['acc-ann' => 'ann', 'acc-bob' => 'bob'];

		return $this->map(slug: 'time-entry-to-tempo-worklog', item: ['entry' => $entry, 'case' => $case, 'contract' => $contract, 'settings' => $settings]);
	}//end worklog()

	/**
	 * A case linked to Jira issue PRJ-12.
	 *
	 * @return array<string, mixed>
	 */
	private static function jiraCase(): array {
		return ['uuid' => 'case-1', 'originSystem' => 'jira-cloud', 'originIdentifier' => 'PRJ-12'];
	}//end jiraCase()

	/**
	 * An entry on a Jira case becomes a worklog naming the employee's Jira account.
	 *
	 * @return void
	 */
	public function testAnEntryOnAJiraCaseBecomesAWorklog(): void {
		$worklog = $this->worklog(
			entry: [
				'uuid'             => 'entry-1',
				'employeeId'       => $this->employeeOf(account: 'acc-bob'),
				'domainObjectType' => 'dossiq:case',
				'domainObjectRef'  => 'case-1',
				'hours'            => 1.5,
				'billable'         => true,
				'date'             => '2027-01-04',
				'description'      => 'Fixed the import',
				'@self'            => ['owner' => 'ann'],
			],
			case: self::jiraCase()
		);

		$this->assertSame(expected: 'PRJ-12', actual: $worklog['issueKey']);
		$this->assertSame(expected: 'acc-bob', actual: $worklog['authorAccountId']);
		$this->assertNull(actual: $worklog['tempoId']);
		$this->assertSame(expected: 5400, actual: $worklog['payload']['timeSpentSeconds']);
		$this->assertSame(expected: 5400, actual: $worklog['payload']['billableSeconds']);
		$this->assertSame(expected: '2027-01-04', actual: $worklog['payload']['startDate']);
		$this->assertSame(expected: "Fixed the import\n\nWritten in cloud by ann", actual: $worklog['payload']['description']);
	}//end testAnEntryOnAJiraCaseBecomesAWorklog()

	/**
	 * An entry made in cloud is booked on the account mapped to its owner, and the worklog id on its contract updates.
	 *
	 * @return void
	 */
	public function testACloudEntryUsesItsOwnerAndItsContractsWorklogId(): void {
		$worklog = $this->worklog(
			entry: [
				'uuid'             => 'entry-2',
				'employeeId'       => 'some-humaniq-employee',
				'domainObjectType' => 'dossiq:case',
				'domainObjectRef'  => 'case-1',
				'hours'            => 2,
				'billable'         => false,
				'date'             => '2027-01-05',
				'@self'            => ['owner' => 'ann'],
			],
			case: self::jiraCase(),
			contract: ['originId' => '7701', 'targetId' => 'entry-2']
		);

		$this->assertSame(expected: 'acc-ann', actual: $worklog['authorAccountId']);
		$this->assertSame(expected: 7701, actual: $worklog['tempoId']);
		$this->assertSame(expected: 0, actual: $worklog['payload']['billableSeconds']);
		$this->assertSame(expected: 'Written in cloud by ann', actual: $worklog['payload']['description']);
	}//end testACloudEntryUsesItsOwnerAndItsContractsWorklogId()

	/**
	 * An entry without a Jira case, or without a known account, is not written.
	 *
	 * @return void
	 */
	public function testAnEntryWithoutAJiraCaseOrAccountIsLeftAlone(): void {
		$entry = [
			'uuid'             => 'entry-3',
			'domainObjectType' => 'dossiq:case',
			'domainObjectRef'  => 'case-2',
			'hours'            => 1,
			'date'             => '2027-01-06',
			'@self'            => ['owner' => 'nobody'],
		];

		$github = ['uuid' => 'case-2', 'originSystem' => 'github', 'originIdentifier' => 'x#1'];
		$this->assertNull(actual: $this->worklog(entry: $entry, case: $github)['issueKey']);
		$this->assertNull(actual: $this->worklog(entry: [...$entry, 'domainObjectType' => 'other:thing'], case: self::jiraCase())['issueKey']);
		$this->assertNull(actual: $this->worklog(entry: $entry, case: self::jiraCase())['authorAccountId']);
	}//end testAnEntryWithoutAJiraCaseOrAccountIsLeftAlone()

	/**
	 * The request sent to Tempo carries the Jira issue id and the author account, which Tempo requires.
	 *
	 * @return void
	 */
	public function testTheRequestCarriesTheIssueIdAndTheAuthor(): void {
		$worklog = $this->worklog(
			entry: [
				'uuid'             => 'entry-4',
				'employeeId'       => $this->employeeOf(account: 'acc-bob'),
				'domainObjectType' => 'dossiq:case',
				'domainObjectRef'  => 'case-1',
				'hours'            => 1,
				'date'             => '2027-01-07',
				'@self'            => ['owner' => 'ann'],
			],
			case: self::jiraCase()
		);

		$request = $this->map(slug: 'tempo-worklog-request', item: ['worklog' => $worklog, 'issueRef' => ['id' => '10042', 'key' => 'PRJ-12']]);

		$this->assertSame(expected: 10042, actual: $request['payload']['issueId']);
		$this->assertSame(expected: 'acc-bob', actual: $request['payload']['authorAccountId']);
		$this->assertSame(expected: 3600, actual: $request['payload']['timeSpentSeconds']);
		$this->assertSame(expected: '2027-01-07', actual: $request['payload']['startDate']);

		$nodes = array_column(self::file(path: 'flows/tempo-worklog-outbound.json')['nodes'], null, 'id');
		$this->assertSame(expected: 'tempo-worklog-request', actual: $nodes['body-map']['config']['mapping']);
		$this->assertSame(expected: 'request.payload', actual: $nodes['create']['config']['bodyFrom']);
		$this->assertSame(expected: 'request.payload', actual: $nodes['update']['config']['bodyFrom']);
	}//end testTheRequestCarriesTheIssueIdAndTheAuthor()

	/**
	 * Tempo's answer for a new worklog is kept on the contract, and the entry only loses its refusal mark.
	 *
	 * @return void
	 */
	public function testANewWorklogIdIsKeptOnTheContractNotTheEntry(): void {
		$stamp = $this->map(slug: 'tempo-worklog-sent-to-entry', item: ['sent' => ['tempoWorklogId' => 8802]]);
		$this->assertSame(expected: ['writeRefusal' => ''], actual: $stamp);

		$nodes = array_column(self::file(path: 'flows/tempo-worklog-outbound.json')['nodes'], null, 'id');
		$this->assertSame(expected: 'openconnector.contract', actual: $nodes['sent-contract']['type']);
		$this->assertSame(expected: 'sent.tempoWorklogId', actual: $nodes['sent-contract']['config']['idPosition']);
		$this->assertSame(expected: 'tempo-worklogs', actual: $nodes['sent-contract']['config']['synchronization']);
		$this->assertSame(expected: 'openconnector.contract-commit', actual: $nodes['sent-commit']['type']);
		$this->assertSame(expected: 'entry.uuid', actual: $nodes['sent-commit']['config']['targetIdPosition']);
		$this->assertSame(expected: 'tempo-worklogs', actual: $nodes['sent-commit']['config']['synchronization']);
	}//end testANewWorklogIdIsKeptOnTheContractNotTheEntry()

	/**
	 * An entry an inbound sync wrote that has no contract is one part of a split worklog: it is not written back.
	 *
	 * @return void
	 */
	public function testASplitPartWithoutAContractIsNotWrittenBack(): void {
		$entry = [
			'uuid'             => 'part-2',
			'origin'           => 'migration',
			'employeeId'       => $this->employeeOf(account: 'acc-bob'),
			'domainObjectType' => 'dossiq:case',
			'domainObjectRef'  => 'case-1',
			'hours'            => 4,
			'date'             => '2027-01-08',
			'@self'            => ['owner' => 'ann'],
		];

		$this->assertNull(actual: $this->worklog(entry: $entry, case: self::jiraCase())['issueKey']);
		$this->assertSame(
			expected: 'PRJ-12',
			actual: $this->worklog(entry: $entry, case: self::jiraCase(), contract: ['originId' => '7701', 'targetId' => 'part-2'])['issueKey']
		);
	}//end testASplitPartWithoutAContractIsNotWrittenBack()

	/**
	 * The entry's Employee and then its contract are read before the worklog is mapped.
	 *
	 * @return void
	 */
	public function testTheEntrysContractIsReadFirst(): void {
		$flow  = self::file(path: 'flows/tempo-worklog-outbound.json');
		$nodes = array_column($flow['nodes'], null, 'id');
		$edges = array_map(static fn (array $edge): string => $edge['from'] . '>' . $edge['to'], $flow['edges']);

		$this->assertSame(expected: 'synchronization_contract', actual: $nodes['contract-read']['config']['schema']);
		$this->assertSame(expected: ['synchronizationId' => 'tempo-worklogs', 'targetId' => '{{entry.uuid}}'], actual: $nodes['contract-read']['config']['filters']);
		$this->assertContains(needle: 'entry>employee-read', haystack: $edges);
		$this->assertContains(needle: 'employee-read>contract-read', haystack: $edges);
		$this->assertContains(needle: 'contract>case-read', haystack: $edges);
	}//end testTheEntrysContractIsReadFirst()

	/**
	 * The flow starts on create and edit only, ignores the inbound flows, and stamps only a new worklog.
	 *
	 * @return void
	 */
	public function testTheFlowIsWiredForWriteBackWithoutEcho(): void {
		$flow  = self::file(path: 'flows/tempo-worklog-outbound.json');
		$nodes = array_column($flow['nodes'], null, 'id');

		$events = [];
		foreach (['tempo-entry-created', 'tempo-entry-edited'] as $entryFlow) {
			$start   = self::file(path: 'flows/' . $entryFlow . '.json');
			$trigger = $start['nodes'][0];
			$this->assertSame(expected: 'openregister.trigger-object', actual: $trigger['type']);
			$this->assertSame(expected: 'timeEntry', actual: $trigger['config']['schema']);
			foreach (['tempo-worklog-upsert', 'tempo-webhook', 'tempo-worklog-outbound', $entryFlow] as $writer) {
				$this->assertContains(needle: $writer, haystack: $trigger['config']['ignoreWritesFrom']);
			}

			$this->assertSame(expected: 'tempo-worklog-outbound', actual: $start['nodes'][1]['config']['flow']);
			$events[] = $trigger['config']['event'];
		}

		$this->assertSame(expected: ['object.created', 'object.updated'], actual: $events);

		$this->assertSame(expected: 'POST', actual: $nodes['create']['config']['method']);
		$this->assertSame(expected: 'PUT', actual: $nodes['update']['config']['method']);
		$this->assertSame(expected: '/worklogs/{{worklog.tempoId}}', actual: $nodes['update']['config']['endpoint']);

		$edges = array_map(static fn (array $edge): string => $edge['from'] . '>' . $edge['to'], $flow['edges']);
		$this->assertContains(needle: 'create>sent-contract', haystack: $edges);
		$this->assertContains(needle: 'sent-commit>stamp-map', haystack: $edges);
		$this->assertNotContains(needle: 'create>stamp-map', haystack: $edges);
		$this->assertNotContains(needle: 'update>stamp-map', haystack: $edges);
		$shipped = self::file(path: 'integriq-configuration.json')['files']['flows'];
		foreach (['tempo-worklog-outbound', 'tempo-entry-created', 'tempo-entry-edited'] as $slug) {
			$this->assertContains(needle: 'flows/' . $slug . '.json', haystack: $shipped);
		}
	}//end testTheFlowIsWiredForWriteBackWithoutEcho()

	/**
	 * A refused write is marked on the entry with the reason, cut to what the property holds,
	 * and a write that is taken clears the mark (REQ-JTS-026).
	 *
	 * @return void
	 */
	public function testARefusalIsMarkedOnTheEntry(): void {
		$mark = $this->map(slug: 'tempo-worklog-refusal', item: ['error' => ['message' => ' HTTP 400: issueId is required ']]);
		$this->assertSame(expected: ['writeRefusal' => 'HTTP 400: issueId is required'], actual: $mark);

		$long = $this->map(slug: 'tempo-worklog-refusal', item: ['error' => ['message' => str_repeat('x', 1200)]]);
		$this->assertSame(expected: 1000, actual: strlen($long['writeRefusal']));

		$this->assertSame(expected: ['writeRefusal' => ''], actual: $this->map(slug: 'tempo-worklog-refusal', item: []));
	}//end testARefusalIsMarkedOnTheEntry()

	/**
	 * Every refused branch of `tempo-worklog-outbound` leaves a note on the case and marks the entry
	 * before the run fails; an update Tempo takes clears a mark (REQ-JTS-026).
	 *
	 * @return void
	 */
	public function testARefusedWriteIsNotedAndMarked(): void {
		$flow  = self::file(path: 'flows/tempo-worklog-outbound.json');
		$nodes = array_column($flow['nodes'], null, 'id');
		$edges = array_map(static fn (array $edge): string => $edge['from'] . '>' . ($edge['fromExit'] ?? 'ok') . '>' . $edge['to'], $flow['edges']);

		foreach (['issue-read', 'create', 'update'] as $step) {
			$this->assertSame(expected: 'branch', actual: $nodes[$step]['onError'], message: $step);
			$this->assertContains(needle: $step . '>error>' . $step . '-refused-note', haystack: $edges, message: $step);
			$this->assertContains(needle: $step . '-refused-note>ok>' . $step . '-mark-map', haystack: $edges, message: $step);
			$this->assertContains(needle: $step . '-mark-map>ok>' . $step . '-mark', haystack: $edges, message: $step);
			$this->assertContains(needle: $step . '-mark>ok>' . $step . '-refused', haystack: $edges, message: $step);

			$note = $nodes[$step . '-refused-note'];
			$this->assertSame(expected: 'openregister.object-note', actual: $note['type']);
			$this->assertSame(expected: '{{case.uuid}}', actual: $note['config']['uuid']);
			$this->assertSame(expected: 'internal', actual: $note['config']['visibility']);
			$this->assertSame(expected: $nodes[$step . '-refused']['config']['message'], actual: $note['config']['message']);
			$this->assertTrue(condition: $nodes[$step . '-refused']['config']['error'], message: $step);

			$this->assertSame(expected: 'tempo-worklog-refusal', actual: $nodes[$step . '-mark-map']['config']['mapping']);
			$this->assertSame(expected: 'refusal', actual: $nodes[$step . '-mark']['config']['payloadFrom']);
			$this->assertSame(expected: 'timeEntry', actual: $nodes[$step . '-mark']['config']['schema']);
			$this->assertSame(expected: '{{entry.uuid}}', actual: $nodes[$step . '-mark']['config']['match'][0]['value']);
		}

		$this->assertContains(needle: 'update>ok>update-marked', haystack: $edges);
		$this->assertContains(needle: 'update-marked>ok>clear-map', haystack: $edges);
		$this->assertContains(needle: 'clear-map>ok>clear', haystack: $edges);
		$this->assertSame(expected: ['!!' => [['var' => 'json.entry.writeRefusal']]], actual: $nodes['update-marked']['config']['condition']);
		$this->assertSame(expected: 'refusal', actual: $nodes['clear']['config']['payloadFrom']);
	}//end testARefusedWriteIsNotedAndMarked()

	/**
	 * The nightly `tempo-worklog-outbound-retry` runs the write-back again for every marked entry,
	 * and one refused entry does not stop the others (REQ-JTS-026).
	 *
	 * @return void
	 */
	public function testAMarkedEntryIsRetriedAtNight(): void {
		$retry = self::file(path: 'flows/tempo-worklog-outbound-retry.json');
		$nodes = array_column($retry['nodes'], null, 'id');
		$this->assertSame(expected: 'openregister.trigger-schedule', actual: $nodes['trigger']['type']);
		$this->assertMatchesRegularExpression(pattern: '/^\d+ \d+ \* \* \*$/', string: $nodes['trigger']['config']['cron']);

		$this->assertSame(expected: 'timeEntry', actual: $nodes['pages']['config']['source']['config']['schema']);
		$body = array_column($nodes['pages']['config']['body'], null, 'id');
		$this->assertSame(expected: ['each-entry', 'marked', 'write'], actual: array_keys($body));
		$this->assertSame(expected: 'object', actual: $body['each-entry']['config']['as']);
		$this->assertSame(expected: ['!!' => [['var' => 'json.object.writeRefusal']]], actual: $body['marked']['config']['condition']);
		$this->assertSame(expected: 'tempo-worklog-outbound', actual: $body['write']['config']['flow']);
		$this->assertSame(expected: 'continue', actual: $body['write']['onError']);

		foreach (['tempo-entry-created', 'tempo-entry-edited'] as $entryFlow) {
			$trigger = self::file(path: 'flows/' . $entryFlow . '.json')['nodes'][0];
			$this->assertContains(needle: 'tempo-worklog-outbound-retry', haystack: $trigger['config']['ignoreWritesFrom'], message: $entryFlow);
		}

		$files = self::file(path: 'integriq-configuration.json')['files'];
		$this->assertContains(needle: 'flows/tempo-worklog-outbound-retry.json', haystack: $files['flows']);
		$this->assertContains(needle: 'mappings/tempo-worklog-refusal.json', haystack: $files['mappings']);
	}//end testAMarkedEntryIsRetriedAtNight()
}//end class

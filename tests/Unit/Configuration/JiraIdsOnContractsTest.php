<?php

/**
 * Jira ids live on the issue's contract: inbound writes none on the case, outbound and the GitHub guard read the contract.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Configuration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * Runs the packages' mappings through OpenRegister's real mapping engine, with the contracts a case is the target of.
 *
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-a-synced-jira-issues-ids-live-on-its-contract-not-on-its-case
 */
final class JiraIdsOnContractsTest extends TestCase {

	private const JIRA = __DIR__ . '/../../../configurations/atlassian-jira-tempo';

	private const GITHUB = __DIR__ . '/../../../configurations/github-issues';

	private const CASE_UUID = '0b5d6a1e-5c3f-4b1d-9a7e-000000000082';

	/**
	 * The contracts per target uuid the engine's `contractLinks` answers from.
	 *
	 * @var array<string, list<array<string, mixed>>>
	 */
	private array $contracts = [];

	/**
	 * The engine.
	 *
	 * @var MappingService
	 */
	private MappingService $engine;

	/**
	 * Build the engine over an in-memory contract store.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$store = $this->getMockBuilder(SynchronizationContractService::class)->disableOriginalConstructor()->getMock();
		$store->method('findAllObjects')->willReturnCallback(
			fn (array $filters = []): array => array_map(
				function (array $data): ObjectEntity {
					$entity = $this->createMock(ObjectEntity::class);
					$entity->method('jsonSerialize')->willReturn($data);
					return $entity;
				},
				($this->contracts[(string)($filters['targetId'] ?? '')] ?? [])
			)
		);
		$this->engine = OpenRegisterMappingEngine::mappingService(test: $this, synchronizationContractService: $store, emails: ['anna' => 'anna@example.com']);
	}//end setUp()

	/**
	 * A package mapping run on an item.
	 *
	 * @param string               $package The package directory.
	 * @param string               $slug    The mapping slug.
	 * @param array<string, mixed> $item    The item.
	 *
	 * @return array<string, mixed>
	 */
	private function map(string $package, string $slug, array $item): array {
		$mapping = json_decode((string)file_get_contents($package . '/mappings/' . $slug . '.json'), true, 512, JSON_THROW_ON_ERROR);
		return $this->engine->executeMapping($mapping, $item);
	}//end map()

	/**
	 * The case is the target of a `jira-issues` contract with this key.
	 *
	 * @param string $key The issue key on the contract.
	 *
	 * @return void
	 */
	private function jiraContract(string $key): void {
		$this->contracts[self::CASE_UUID][] = [
			'synchronizationId' => 'jira-issues',
			'originId'          => '10082',
			'targetId'          => self::CASE_UUID,
			'originKey'         => $key,
			'originUrl'         => 'https://example.atlassian.net/browse/' . $key,
		];
	}//end jiraContract()

	/**
	 * The Jira package's settings.
	 *
	 * @return array<string, mixed>
	 */
	private function jiraSettings(): array {
		$settings                = $this->map(package: self::JIRA, slug: 'jira-tempo-settings', item: ['trigger' => true]);
		$settings['transitions'] = ['*' => ['done' => '31']];
		$settings['projects']    = ['CON'];
		return $settings;
	}//end jiraSettings()

	/**
	 * Every outbound mapping finds the issue key on the contract of a case that holds no Jira field.
	 *
	 * @return void
	 */
	public function testOutboundReadsTheKeyFromTheContract(): void {
		$this->jiraContract(key: 'CON-42');
		$case     = ['uuid' => self::CASE_UUID, 'title' => 'New title', 'assignee' => 'anna', 'status' => 'done'];
		$settings = $this->jiraSettings();

		$this->assertSame('CON-42', $this->map(self::JIRA, 'case-to-jira-issue-fields', ['case' => $case, 'changedFields' => ['title'], 'settings' => $settings])['target']);
		$this->assertSame('CON-42', $this->map(self::JIRA, 'case-to-jira-assignee', ['case' => $case, 'settings' => $settings])['target']);
		$transition = $this->map(self::JIRA, 'case-to-jira-transition', ['case' => $case, 'changedFields' => ['status'], 'settings' => $settings]);
		$this->assertSame('CON-42', $transition['target']);
		$this->assertSame(['transition' => ['id' => '31']], $transition['request']);
		$this->assertSame('CON-42', $this->map(self::JIRA, 'note-to-jira-comment', ['case' => $case, 'note' => ['message' => 'hello']])['target']);
		$this->assertSame('CON-42', $this->map(self::JIRA, 'jira-note-pending', ['case' => $case])['target']);
	}//end testOutboundReadsTheKeyFromTheContract()

	/**
	 * A Tempo worklog names the issue key the case's contract holds.
	 *
	 * @return void
	 */
	public function testTheWorklogNamesTheContractsKey(): void {
		$this->jiraContract(key: 'CON-7');
		$settings            = $this->jiraSettings();
		$settings['userMap'] = ['acc-ann' => 'ann'];
		$entry               = ['uuid' => 'entry-1', 'userId' => 'ann', 'domainObjectType' => 'dossiq:case', 'domainObjectRef' => self::CASE_UUID, 'hours' => 1, 'date' => '2027-01-04'];

		$worklog = $this->map(self::JIRA, 'time-entry-to-tempo-worklog', ['entry' => $entry, 'case' => ['uuid' => self::CASE_UUID], 'contract' => null, 'settings' => $settings]);

		$this->assertSame('CON-7', $worklog['issueKey']);
	}//end testTheWorklogNamesTheContractsKey()

	/**
	 * The contract's key wins over a stale field; a case written before the move still works from its fields.
	 *
	 * @return void
	 */
	public function testTheContractWinsAndOldFieldsStillWork(): void {
		$settings = $this->jiraSettings();
		$old      = ['uuid' => self::CASE_UUID, 'originSystem' => 'jira-cloud', 'originIdentifier' => 'CON-1'];

		$this->assertSame('CON-1', $this->map(self::JIRA, 'case-to-jira-assignee', ['case' => $old, 'settings' => $settings])['target']);

		$this->jiraContract(key: 'CON-2');
		$this->assertSame('CON-2', $this->map(self::JIRA, 'case-to-jira-assignee', ['case' => $old, 'settings' => $settings])['target']);
	}//end testTheContractWinsAndOldFieldsStillWork()

	/**
	 * A case linked only to a GitHub issue has no Jira target.
	 *
	 * @return void
	 */
	public function testAGitHubContractIsNoJiraLink(): void {
		$this->contracts[self::CASE_UUID][] = ['synchronizationId' => 'github-issues', 'originId' => 'github:o/r#5', 'originKey' => 'o/r#5', 'targetId' => self::CASE_UUID];

		$out = $this->map(self::JIRA, 'case-to-jira-assignee', ['case' => ['uuid' => self::CASE_UUID, 'assignee' => 'anna'], 'settings' => $this->jiraSettings()]);

		$this->assertNull($out['target']);
	}//end testAGitHubContractIsNoJiraLink()

	/**
	 * The reconcile reads a stored case's key from its contract.
	 *
	 * @return void
	 */
	public function testTheReconcileReadsTheKeyFromTheContract(): void {
		$this->jiraContract(key: 'CON-42');
		$settings = $this->jiraSettings();
		$case     = ['uuid' => self::CASE_UUID, 'properties' => []];

		$stored = $this->map(self::JIRA, 'jira-case-stored', ['case' => $case, 'settings' => $settings]);
		$this->assertSame('CON-42', $stored['key']);
		$this->assertTrue((bool)$stored['inScope']);

		$ask = $this->map(self::JIRA, 'jira-reconcile-page-ask', ['cases' => [$case], 'settings' => $settings]);
		$this->assertSame(1, (int)$ask['keyCount']);
	}//end testTheReconcileReadsTheKeyFromTheContract()

	/**
	 * A case with a Jira contract is never published to GitHub, also without `originSystem`.
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-the-github-publish-guard-reads-the-contract
	 *
	 * @return void
	 */
	public function testAJiraContractKeepsTheCaseOffGitHub(): void {
		$settings = $this->map(package: self::GITHUB, slug: 'github-issues-settings', item: ['trigger' => true]);
		$case     = [
			'uuid'       => self::CASE_UUID,
			'title'      => 'A Jira story',
			'tags'       => [],
			'properties' => [['name' => 'publishTarget', 'value' => 'example-org/example-repo'], ['name' => 'publicatieStatus', 'value' => 'klaar']],
		];

		$free = $this->map(self::GITHUB, 'case-to-github-issue', ['case' => $case, 'notes' => [], 'settings' => $settings]);
		$this->assertNotSame('synced from another tracker', $free['skipReason']);

		$this->contracts[self::CASE_UUID][] = ['synchronizationId' => 'github-issues', 'originId' => 'github:o/r#5', 'targetId' => self::CASE_UUID];
		$github = $this->map(self::GITHUB, 'case-to-github-issue', ['case' => $case, 'notes' => [], 'settings' => $settings]);
		$this->assertNotSame('synced from another tracker', $github['skipReason'], 'its own GitHub contract does not block a case');

		$this->jiraContract(key: 'CON-42');
		$jira = $this->map(self::GITHUB, 'case-to-github-issue', ['case' => $case, 'notes' => [], 'settings' => $settings]);
		$this->assertSame('synced from another tracker', $jira['skipReason']);
	}//end testAJiraContractKeepsTheCaseOffGitHub()

	/**
	 * A synced Jira issue's case carries no Jira id; its identifier stays the issue key.
	 *
	 * @return void
	 */
	public function testInboundWritesNoJiraIdOnTheCase(): void {
		$settings         = $this->jiraSettings();
		$settings['site'] = 'https://example.atlassian.net';
		$issue            = [
			'id'     => '10082',
			'key'    => 'CON-42',
			'fields' => ['summary' => 'Synthetic issue', 'issuetype' => ['name' => 'Task'], 'status' => ['name' => 'Open', 'statusCategory' => ['key' => 'new']]],
		];
		$facts = $this->map(self::JIRA, 'jira-issue-facts', ['issue' => $issue, 'settings' => $settings]);

		$case = $this->map(self::JIRA, 'jira-issue-to-case', ['issue' => $issue, 'facts' => $facts, 'settings' => $settings]);

		$this->assertArrayNotHasKey('originSystem', $case);
		$this->assertArrayNotHasKey('originIdentifier', $case);
		$names = array_column(($case['properties'] ?? []), 'name');
		$this->assertNotContains('externeSleutel', $names);
		$this->assertNotContains('issueUrl', $names);
		$this->assertSame('CON-42', $case['identifier']);
		$this->assertSame('https://example.atlassian.net/browse/CON-42', $facts['url'], 'the contract keeps the address instead');
	}//end testInboundWritesNoJiraIdOnTheCase()

	/**
	 * The package ships the `jira-comments` synchronization that holds the comment ids.
	 *
	 * @return void
	 */
	public function testPackageShipsTheJiraCommentsSynchronization(): void {
		$sync = json_decode(json: (string) file_get_contents(filename: self::JIRA . '/synchronizations/jira-comments.json'), associative: true);
		$this->assertSame('jira-comments', $sync['slug']);
		$this->assertSame('jira-cloud', $sync['sourceId']);
		$this->assertSame('dossiq/case', $sync['targetId']);

		$package = json_decode(json: (string) file_get_contents(filename: self::JIRA . '/integriq-configuration.json'), associative: true);
		$this->assertStringContainsString('synchronizations/jira-comments.json', (string) json_encode(value: $package));
	}//end testPackageShipsTheJiraCommentsSynchronization()
}//end class

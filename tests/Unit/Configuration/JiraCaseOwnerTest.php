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
 * A Jira case is assigned to, and owned by, the account of its Jira assignee, and nobody when it is unassigned.
 *
 * Runs the package's `jira-issue-facts`, `jira-issue-to-case` and `jira-issue-to-initiator`
 * mappings through OpenRegister's real mapping engine, and reads the `jira-issue-upsert`
 * flow the poll and the webhook both call.
 *
 * @spec openspec/changes/jira-case-assignee/specs/jira-tempo-sync/spec.md
 */
final class JiraCaseOwnerTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/atlassian-jira-tempo';

	private const USER_MAP = ['acc-ruth' => 'ruth', 'acc-kees' => 'kees', 'acc-gone' => 'gone'];

	/**
	 * What `resolveUser` finds: ids, e-mail addresses and display names of existing accounts.
	 */
	private const ACCOUNTS = [
		'ruth'              => 'ruth',
		'kees'              => 'kees',
		'sync'              => 'sync',
		'mila@example.test' => 'mila',
		'Piet Pieters'      => 'piet',
	];

	/**
	 * The account the sync runs as, set as `caseOwner`.
	 */
	private const SERVICE = 'sync';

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
		$this->engine = OpenRegisterMappingEngine::mappingService(test: $this, accounts: self::ACCOUNTS);
	}//end setUp()

	/**
	 * A package file, decoded.
	 *
	 * @param string $path The path inside the package.
	 *
	 * @return array<string, mixed>
	 */
	private static function packageFile(string $path): array {
		return json_decode((string)file_get_contents(self::PACKAGE . '/' . $path), true, 512, JSON_THROW_ON_ERROR);
	}//end packageFile()

	/**
	 * The package's default settings with the test's user map, case type and service owner.
	 *
	 * @return array<string, mixed>
	 */
	private function settings(): array {
		$settings = $this->engine->executeMapping(mapping: self::packageFile(path: 'mappings/jira-tempo-settings.json'), input: ['trigger' => true]);
		$settings['userMap']            = self::USER_MAP;
		$settings['caseType']           = '11111111-2222-5333-8444-555555555555';
		$settings['caseOwner']          = self::SERVICE;
		$settings['initiatorRoleTypes'] = ['11111111-2222-5333-8444-555555555555' => 'ba85f617-e696-5f65-b6ce-b55f801032d6'];

		return $settings;
	}//end settings()

	/**
	 * A synthetic issue with the given people.
	 *
	 * @param array<string, mixed>|null $assignee The assignee, or null.
	 * @param array<string, mixed>|null $reporter The reporter, or null.
	 *
	 * @return array<string, mixed>
	 */
	private static function issue(?array $assignee, ?array $reporter): array {
		return [
			'id'     => '10042',
			'key'    => 'GO-42',
			'fields' => [
				'summary'   => 'Synthetic issue',
				'assignee'  => $assignee,
				'reporter'  => $reporter,
				'creator'   => null,
				'issuetype' => ['name' => 'Task'],
				'status'    => ['name' => 'In Progress', 'statusCategory' => ['key' => 'indeterminate']],
			],
		];
	}//end issue()

	/**
	 * The item the upsert flow carries once its facts and case are mapped.
	 *
	 * @param array<string, mixed> $issue The issue.
	 *
	 * @return array<string, mixed>
	 */
	private function item(array $issue): array {
		$item          = ['issue' => $issue, 'settings' => $this->settings(), 'categories' => []];
		$item['facts'] = $this->engine->executeMapping(mapping: self::packageFile(path: 'mappings/jira-issue-facts.json'), input: $item);
		$item['case']  = $this->engine->executeMapping(mapping: self::packageFile(path: 'mappings/jira-issue-to-case.json'), input: $item);

		return $item;
	}//end item()

	/**
	 * The config of a node of the upsert flow.
	 *
	 * @param string $id The node id.
	 *
	 * @return array<string, mixed>
	 */
	private static function upsertNode(string $id): array {
		foreach (self::packageFile(path: 'flows/jira-issue-upsert.json')['nodes'] as $node) {
			if ($node['id'] === $id) {
				return $node['config'];
			}
		}

		self::fail(message: 'jira-issue-upsert has no node ' . $id);
	}//end upsertNode()

	/**
	 * The owner the case write sets: OpenRegister takes the first candidate that names an existing account.
	 *
	 * Mirrors how the object-write step reads its `owner` list (openregister#17154):
	 * each candidate is a `{{path}}` into the item, and a path that holds nothing
	 * or names no account is skipped. Null means the write keeps the stored owner
	 * (an update) or gives the object to the run identity (a create).
	 *
	 * @param array<string, mixed> $item     The item.
	 * @param array<int, string>   $accounts The existing accounts.
	 *
	 * @return string|null The owner, or null when no candidate names an account.
	 */
	private static function ownerFor(array $item, array $accounts): ?string {
		foreach ((array)self::upsertNode(id: 'case-write')['owner'] as $candidate) {
			$value = $item;
			foreach (explode('.', trim((string)$candidate, '{} ')) as $segment) {
				$value = ((array)$value)[$segment] ?? null;
			}

			if (is_string($value) === true && in_array($value, $accounts, true) === true) {
				return $value;
			}
		}

		return null;
	}//end ownerFor()

	/**
	 * An assignee who maps to an account is the case's assignee and owner.
	 *
	 * @return void
	 */
	public function testAMappedAssigneeIsTheAssigneeAndOwner(): void {
		$item = $this->item(issue: self::issue(assignee: ['accountId' => 'acc-kees'], reporter: ['accountId' => 'acc-ruth']));

		$this->assertSame(expected: 'kees', actual: $item['case']['assignee']);
		$this->assertSame(expected: 'kees', actual: self::ownerFor(item: $item, accounts: ['kees', 'ruth', 'sync']));
	}//end testAMappedAssigneeIsTheAssigneeAndOwner()

	/**
	 * An assignee outside the user map resolves by e-mail address, then by display name.
	 *
	 * @return void
	 */
	public function testAnAssigneeOutsideTheUserMapResolvesThroughResolveUser(): void {
		$byMail = $this->item(issue: self::issue(assignee: ['accountId' => 'acc-mila', 'emailAddress' => 'mila@example.test'], reporter: null));
		$byName = $this->item(issue: self::issue(assignee: ['accountId' => 'acc-piet', 'displayName' => 'Piet Pieters'], reporter: null));

		$this->assertSame(expected: 'mila', actual: $byMail['case']['assignee']);
		$this->assertSame(expected: 'piet', actual: $byName['case']['assignee']);
	}//end testAnAssigneeOutsideTheUserMapResolvesThroughResolveUser()

	/**
	 * An unassigned issue gives an unassigned case, owned by the service account, never by the reporter.
	 *
	 * @return void
	 */
	public function testAnUnassignedIssueIsUnassignedAndNotOwnedByTheReporter(): void {
		$item = $this->item(issue: self::issue(assignee: null, reporter: ['accountId' => 'acc-ruth']));

		$this->assertArrayHasKey(key: 'assignee', array: $item['case'], message: 'the write clears a stored assignee');
		$this->assertNull(actual: $item['case']['assignee']);
		$this->assertSame(expected: self::SERVICE, actual: self::ownerFor(item: $item, accounts: ['kees', 'ruth', 'sync']));
	}//end testAnUnassignedIssueIsUnassignedAndNotOwnedByTheReporter()

	/**
	 * Without a service owner configured, an unassigned issue names no owner at all, still never the reporter.
	 *
	 * @return void
	 */
	public function testWithoutACaseOwnerAnUnassignedIssueNamesNoOwner(): void {
		$item = $this->item(issue: self::issue(assignee: null, reporter: ['accountId' => 'acc-ruth']));
		$item['settings']['caseOwner'] = '';

		$this->assertNull(actual: self::ownerFor(item: $item, accounts: ['kees', 'ruth', 'sync']));
	}//end testWithoutACaseOwnerAnUnassignedIssueNamesNoOwner()

	/**
	 * A person without an account gives no uid: no slug of the display name, no `ex-` id.
	 *
	 * @return void
	 */
	public function testAPersonWithoutAnAccountGivesNoUid(): void {
		$gone = ['accountId' => '557058:abcdef', 'displayName' => 'Jan de Vries'];
		$item = $this->item(issue: self::issue(assignee: $gone, reporter: $gone));

		$this->assertArrayNotHasKey(key: 'behandelaar', array: $item['facts']);
		$this->assertArrayNotHasKey(key: 'melder', array: $item['facts']);
		$this->assertNull(actual: $item['case']['assignee']);
		$this->assertSame(expected: self::SERVICE, actual: self::ownerFor(item: $item, accounts: ['ruth', 'sync', 'jan-de-vries']));
	}//end testAPersonWithoutAnAccountGivesNoUid()

	/**
	 * A user map entry whose account no longer exists resolves to nobody.
	 *
	 * @return void
	 */
	public function testAUserMapEntryWithoutAnAccountResolvesToNobody(): void {
		$item = $this->item(issue: self::issue(assignee: ['accountId' => 'acc-gone'], reporter: null));

		$this->assertNull(actual: $item['case']['assignee']);
	}//end testAUserMapEntryWithoutAnAccountResolvesToNobody()

	/**
	 * A reassignment moves the assignee and the owner; a removed assignee empties the assignee.
	 *
	 * @return void
	 */
	public function testAReassignmentOrRemovalFollowsJira(): void {
		$before  = $this->item(issue: self::issue(assignee: ['accountId' => 'acc-ruth'], reporter: ['accountId' => 'acc-ruth']));
		$after   = $this->item(issue: self::issue(assignee: ['accountId' => 'acc-kees'], reporter: ['accountId' => 'acc-ruth']));
		$removed = $this->item(issue: self::issue(assignee: null, reporter: ['accountId' => 'acc-ruth']));

		$this->assertSame(expected: 'ruth', actual: $before['case']['assignee']);
		$this->assertSame(expected: 'kees', actual: $after['case']['assignee']);
		$this->assertSame(expected: 'kees', actual: self::ownerFor(item: $after, accounts: ['kees', 'ruth', 'sync']));
		$this->assertNull(actual: $removed['case']['assignee']);
		$this->assertSame(expected: self::SERVICE, actual: self::ownerFor(item: $removed, accounts: ['kees', 'ruth', 'sync']));
	}//end testAReassignmentOrRemovalFollowsJira()

	/**
	 * The case write names the assignee's account, then the service owner; never the reporter.
	 *
	 * @return void
	 */
	public function testTheCaseWritePassesTheOwnerCandidates(): void {
		$config = self::upsertNode(id: 'case-write');

		$this->assertSame(expected: ['{{facts.behandelaar}}', '{{settings.unassignedOwner}}', '{{settings.caseOwner}}'], actual: $config['owner']);
		$this->assertSame(expected: 'upsert', actual: $config['operation']);
		$defaults = $this->engine->executeMapping(mapping: self::packageFile(path: 'mappings/jira-tempo-settings.json'), input: ['trigger' => true]);
		$this->assertSame(expected: '', actual: $defaults['caseOwner']);
		$this->assertSame(expected: 'integriq-sync', actual: $defaults['unassignedOwner'], message: 'the service account integriq provides');
	}//end testTheCaseWritePassesTheOwnerCandidates()

	/**
	 * `unassignedOwner` owns an unassigned case, the name GitHub uses too, and wins over the former `caseOwner`.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/unassigned-owner-one-name/specs/jira-tempo-sync/spec.md
	 */
	public function testUnassignedOwnerOwnsAnUnassignedCaseAndCaseOwnerStaysAnAlias(): void {
		$item = $this->item(issue: self::issue(assignee: null, reporter: ['accountId' => 'acc-ruth']));
		$item['settings']['caseOwner']       = '';
		$item['settings']['unassignedOwner'] = 'robot';
		$this->assertSame(expected: 'robot', actual: self::ownerFor(item: $item, accounts: ['ruth', 'sync', 'robot']));

		$item['settings']['caseOwner'] = self::SERVICE;
		$this->assertSame(expected: 'robot', actual: self::ownerFor(item: $item, accounts: ['ruth', 'sync', 'robot']), message: 'the new name wins');

		$item['settings']['unassignedOwner'] = '';
		$this->assertSame(expected: self::SERVICE, actual: self::ownerFor(item: $item, accounts: ['ruth', 'sync', 'robot']), message: 'the former name still works');

		$github = json_decode((string)file_get_contents(self::PACKAGE . '/../github-issues/mappings/github-issues-settings.json'), true, 512, JSON_THROW_ON_ERROR);
		$this->assertArrayHasKey(key: 'unassignedOwner', array: $github['mapping'], message: 'GitHub uses the same name');
	}//end testUnassignedOwnerOwnsAnUnassignedCaseAndCaseOwnerStaysAnAlias()

	/**
	 * The reporter is the case's requester and its initiator role, not a free property.
	 *
	 * @return void
	 */
	public function testTheReporterIsTheInitiator(): void {
		$item = $this->item(issue: self::issue(assignee: null, reporter: ['accountId' => 'acc-ruth', 'displayName' => 'Ruth Rood']));
		$item['facts']['restricted'] = false;
		$role = $this->engine->executeMapping(mapping: self::packageFile(path: 'mappings/jira-issue-to-initiator.json'), input: $item);

		$this->assertSame(expected: 'Ruth Rood', actual: $item['case']['initiatorDisplayName']);
		$names = array_column($item['case']['properties'], 'name');
		$this->assertSame(expected: [], actual: array_values(array_intersect(['melder', 'behandelaar'], $names)));
		$this->assertFalse(condition: $role['skip']);
		$this->assertSame(
			expected: [
				'name'        => 'Ruth Rood',
				'roleType'    => 'ba85f617-e696-5f65-b6ce-b55f801032d6',
				'case'        => $item['facts']['caseUuid'],
				'participant' => 'ruth',
			],
			actual: $role['role']
		);
		$this->assertMatchesRegularExpression(pattern: '/^[0-9a-f-]{36}$/', string: $role['uuid']);
	}//end testTheReporterIsTheInitiator()

	/**
	 * A reporter without an account, or a case type without a reporter role type, writes no role.
	 *
	 * @return void
	 */
	public function testNoRoleWithoutAnAccountOrARoleType(): void {
		$mapping = self::packageFile(path: 'mappings/jira-issue-to-initiator.json');

		$unknown = $this->item(issue: self::issue(assignee: null, reporter: ['accountId' => 'acc-x', 'displayName' => 'Klaas Klant']));
		$unknown['facts']['restricted'] = false;
		$this->assertSame(expected: 'Klaas Klant', actual: $unknown['case']['initiatorDisplayName']);
		$this->assertTrue(condition: $this->engine->executeMapping(mapping: $mapping, input: $unknown)['skip']);

		$untyped = $this->item(issue: self::issue(assignee: null, reporter: ['accountId' => 'acc-ruth']));
		$untyped['facts']['restricted']         = false;
		$untyped['settings']['initiatorRoleTypes'] = [];
		$this->assertTrue(condition: $this->engine->executeMapping(mapping: $mapping, input: $untyped)['skip']);
	}//end testNoRoleWithoutAnAccountOrARoleType()

	/**
	 * The upsert writes the initiator role after the contract commit, skipping it when the mapping says so.
	 *
	 * @return void
	 */
	public function testTheUpsertWritesTheInitiatorRole(): void {
		$flow  = self::packageFile(path: 'flows/jira-issue-upsert.json');
		$edges = array_map(static fn (array $edge): string => $edge['from'] . '>' . $edge['to'], $flow['edges']);
		$write = self::upsertNode(id: 'initiator-write');

		$this->assertContains(needle: 'commit>initiator-map', haystack: $edges);
		$this->assertContains(needle: 'initiator-map>initiator-write', haystack: $edges);
		$this->assertSame(expected: 'role', actual: $write['schema']);
		$this->assertSame(expected: 'initiator.role', actual: $write['payloadFrom']);
		$this->assertSame(expected: 'initiator.skip', actual: $write['skipWhen']);
		$this->assertSame(expected: '{{initiator.uuid}}', actual: $write['match'][0]['value']);
	}//end testTheUpsertWritesTheInitiatorRole()

	/**
	 * The status history names an actor only when the Jira author has an account.
	 *
	 * @return void
	 */
	public function testTheHistoryInventsNoActor(): void {
		$issue = self::issue(assignee: null, reporter: ['accountId' => 'acc-ruth']);
		$issue['fields']['created']  = '2024-01-02T10:00:00.000+0100';
		$issue['fields']['creator']  = ['accountId' => 'acc-ruth'];
		$issue['changelog']          = ['histories' => [[
			'created' => '2024-01-03T10:00:00.000+0100',
			'author'  => ['accountId' => '557058:abcdef', 'displayName' => 'Jan de Vries'],
			'items'   => [['field' => 'status', 'from' => '1', 'fromString' => 'To Do', 'to' => '3', 'toString' => 'In Progress']],
		]]];
		$settings = $this->settings();
		$settings['status'] = [
			'byCategory' => ['new' => 's-new', 'indeterminate' => 's-busy'],
			'byName'     => ['to do' => 's-new', 'in progress' => 's-busy'],
		];
		$input = ['issue' => $issue, 'settings' => $settings, 'categories' => []];
		$facts = $this->engine->executeMapping(mapping: self::packageFile(path: 'mappings/jira-issue-facts.json'), input: $input);

		$this->assertCount(expectedCount: 2, haystack: $facts['history']);
		$this->assertSame(expected: 'ruth', actual: $facts['history'][0]['actor']);
		$this->assertArrayNotHasKey(key: 'actor', array: $facts['history'][1]);
	}//end testTheHistoryInventsNoActor()

	/**
	 * A resync writes no Jira id on the case: the issue's contract holds it.
	 *
	 * The case write has no skip rule and keeps no origin field, and the payload carries
	 * neither `originSystem` nor `originIdentifier`.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-a-synced-jira-issues-ids-live-on-its-contract-not-on-its-case
	 */
	public function testAResyncWritesNoJiraIdOnTheCase(): void {
		$config = self::upsertNode(id: 'case-write');
		$this->assertArrayNotHasKey(key: 'skipWhen', array: $config);
		$this->assertSame(expected: 'case', actual: $config['payloadFrom']);
		$this->assertNotContains(needle: 'originSystem', haystack: $config['keep']['fields']);
		$this->assertNotContains(needle: 'originIdentifier', haystack: $config['keep']['fields']);

		$case = $this->item(issue: self::issue(assignee: ['accountId' => 'acc-kees'], reporter: null))['case'];

		$this->assertArrayNotHasKey(key: 'originSystem', array: $case);
		$this->assertArrayNotHasKey(key: 'originIdentifier', array: $case);
		$this->assertSame(expected: 'GO-42', actual: $case['identifier'], message: 'the identifier stays the issue key, the Jira value people search by');
	}//end testAResyncWritesNoJiraIdOnTheCase()
}//end class

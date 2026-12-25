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
 * A Jira case is owned by its assignee, or its reporter, and a resync stamps its origin.
 *
 * Runs the package's `jira-issue-facts` and `jira-issue-to-case` mappings through
 * OpenRegister's real mapping engine, and reads the `jira-issue-upsert` flow the
 * poll and the webhook both call.
 *
 * @spec openspec/changes/jira-case-owner/specs/jira-tempo-sync/spec.md
 */
final class JiraCaseOwnerTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/atlassian-jira-tempo';

	private const USER_MAP = ['acc-ruth' => 'ruth', 'acc-kees' => 'kees'];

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
	 * The package's default settings with the test's user map.
	 *
	 * @return array<string, mixed>
	 */
	private function settings(): array {
		$settings = $this->engine->executeMapping(mapping: self::packageFile(path: 'mappings/jira-tempo-settings.json'), input: ['trigger' => true]);
		$settings['userMap']  = self::USER_MAP;
		$settings['caseType'] = '11111111-2222-5333-8444-555555555555';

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
	 * The facts of an issue, as the flow's first step computes them.
	 *
	 * @param array<string, mixed> $issue The issue.
	 *
	 * @return array<string, mixed>
	 */
	private function facts(array $issue): array {
		return $this->engine->executeMapping(
			mapping: self::packageFile(path: 'mappings/jira-issue-facts.json'),
			input: ['issue' => $issue, 'settings' => $this->settings()]
		);
	}//end facts()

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
	 * An assignee in the user map owns the case.
	 *
	 * @return void
	 */
	public function testTheAssigneeOwnsTheCase(): void {
		$facts = $this->facts(issue: self::issue(assignee: ['accountId' => 'acc-kees'], reporter: ['accountId' => 'acc-ruth']));

		$this->assertSame(expected: 'kees', actual: $facts['owner']);
		$this->assertSame(expected: 'kees', actual: $facts['behandelaar']);
	}//end testTheAssigneeOwnsTheCase()

	/**
	 * Without an assignee the reporter owns the case.
	 *
	 * @return void
	 */
	public function testWithoutAnAssigneeTheReporterOwnsTheCase(): void {
		$facts = $this->facts(issue: self::issue(assignee: null, reporter: ['accountId' => 'acc-ruth']));

		$this->assertSame(expected: 'ruth', actual: $facts['owner']);
		$this->assertSame(expected: $facts['melder'], actual: $facts['owner']);
	}//end testWithoutAnAssigneeTheReporterOwnsTheCase()

	/**
	 * A person outside the user map resolves to the uid made from their display name, as `behandelaar` does.
	 *
	 * @return void
	 */
	public function testAPersonOutsideTheUserMapResolvesAsBehandelaarDoes(): void {
		$facts = $this->facts(issue: self::issue(assignee: ['accountId' => 'acc-gone', 'displayName' => 'Jan de Vries'], reporter: null));

		$this->assertSame(expected: 'jan-de-vries', actual: $facts['owner']);
		$this->assertSame(expected: $facts['behandelaar'], actual: $facts['owner']);
	}//end testAPersonOutsideTheUserMapResolvesAsBehandelaarDoes()

	/**
	 * A reassignment in Jira changes the owner the next write sets.
	 *
	 * @return void
	 */
	public function testAReassignmentMovesTheOwner(): void {
		$before = $this->facts(issue: self::issue(assignee: ['accountId' => 'acc-ruth'], reporter: ['accountId' => 'acc-ruth']));
		$after  = $this->facts(issue: self::issue(assignee: ['accountId' => 'acc-kees'], reporter: ['accountId' => 'acc-ruth']));

		$this->assertSame(expected: 'ruth', actual: $before['owner']);
		$this->assertSame(expected: 'kees', actual: $after['owner']);
	}//end testAReassignmentMovesTheOwner()

	/**
	 * An issue with nobody on it carries no owner, so the write keeps the one the case has.
	 *
	 * @return void
	 */
	public function testAnIssueWithNobodyCarriesNoOwner(): void {
		$facts = $this->facts(issue: self::issue(assignee: null, reporter: null));

		$this->assertArrayNotHasKey(key: 'owner', array: $facts);
	}//end testAnIssueWithNobodyCarriesNoOwner()

	/**
	 * The case write sets the owner from the facts, on every write.
	 *
	 * @return void
	 */
	public function testTheCaseWritePassesTheOwner(): void {
		$config = self::upsertNode(id: 'case-write');

		$this->assertSame(expected: '{{facts.owner}}', actual: $config['owner']);
		$this->assertSame(expected: 'upsert', actual: $config['operation']);
	}//end testTheCaseWritePassesTheOwner()

	/**
	 * A resync rewrites every readable issue's case with its origin, so a case written before the marker gets it.
	 *
	 * The case write has no skip rule and its payload always carries the origin,
	 * so `compare: semantic` sees a stored case without `originSystem` as changed.
	 *
	 * @return void
	 */
	public function testAResyncStampsTheOriginOnEveryCase(): void {
		$config = self::upsertNode(id: 'case-write');
		$this->assertArrayNotHasKey(key: 'skipWhen', array: $config);
		$this->assertSame(expected: 'case', actual: $config['payloadFrom']);
		$this->assertNotContains(needle: 'originSystem', haystack: $config['keep']['fields']);
		$this->assertNotContains(needle: 'originIdentifier', haystack: $config['keep']['fields']);

		$issue = self::issue(assignee: ['accountId' => 'acc-kees'], reporter: null);
		$item  = ['issue' => $issue, 'settings' => $this->settings(), 'categories' => []];
		$item['facts'] = $this->engine->executeMapping(mapping: self::packageFile(path: 'mappings/jira-issue-facts.json'), input: $item);
		$case = $this->engine->executeMapping(mapping: self::packageFile(path: 'mappings/jira-issue-to-case.json'), input: $item);

		$this->assertSame(expected: 'jira-cloud', actual: $case['originSystem']);
		$this->assertSame(expected: 'GO-42', actual: $case['originIdentifier']);
	}//end testAResyncStampsTheOriginOnEveryCase()
}//end class

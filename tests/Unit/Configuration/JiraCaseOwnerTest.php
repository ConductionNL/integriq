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
	 * The owner the case write sets: OpenRegister takes the first candidate that names an existing account.
	 *
	 * Mirrors how the object-write step reads its `owner` list (openregister#17154):
	 * each candidate is a `{{path}}` into the item, and a path that holds nothing
	 * or names no account is skipped.
	 *
	 * @param array<string, mixed> $facts    The issue's facts.
	 * @param array<int, string>   $accounts The existing accounts.
	 *
	 * @return string|null The owner, or null when no candidate names an account.
	 */
	private static function ownerFor(array $facts, array $accounts): ?string {
		foreach ((array)self::upsertNode(id: 'case-write')['owner'] as $candidate) {
			$path  = explode('.', trim((string)$candidate, '{} '));
			$value = ['facts' => $facts];
			foreach ($path as $segment) {
				$value = ((array)$value)[$segment] ?? null;
			}

			if (is_string($value) === true && in_array($value, $accounts, true) === true) {
				return $value;
			}
		}

		return null;
	}//end ownerFor()

	/**
	 * An assignee in the user map owns the case.
	 *
	 * @return void
	 */
	public function testTheAssigneeOwnsTheCase(): void {
		$facts = $this->facts(issue: self::issue(assignee: ['accountId' => 'acc-kees'], reporter: ['accountId' => 'acc-ruth']));

		$this->assertSame(expected: 'kees', actual: self::ownerFor(facts: $facts, accounts: ['kees', 'ruth']));
	}//end testTheAssigneeOwnsTheCase()

	/**
	 * Without an assignee the reporter owns the case.
	 *
	 * @return void
	 */
	public function testWithoutAnAssigneeTheReporterOwnsTheCase(): void {
		$facts = $this->facts(issue: self::issue(assignee: null, reporter: ['accountId' => 'acc-ruth']));

		$this->assertSame(expected: 'ruth', actual: self::ownerFor(facts: $facts, accounts: ['kees', 'ruth']));
	}//end testWithoutAnAssigneeTheReporterOwnsTheCase()

	/**
	 * An assignee who names no existing account falls back to the reporter.
	 *
	 * @return void
	 */
	public function testAnAssigneeWithoutAnAccountFallsBackToTheReporter(): void {
		$gone  = ['accountId' => 'acc-gone', 'displayName' => 'Jan de Vries'];
		$facts = $this->facts(issue: self::issue(assignee: $gone, reporter: ['accountId' => 'acc-ruth']));

		$this->assertSame(expected: 'jan-de-vries', actual: $facts['behandelaar']);
		$this->assertSame(expected: 'ruth', actual: self::ownerFor(facts: $facts, accounts: ['kees', 'ruth']));
		$this->assertSame(
			expected: 'jan-de-vries',
			actual: self::ownerFor(facts: $facts, accounts: ['ruth', 'jan-de-vries']),
			message: 'with a (disabled) account for the departed colleague, they keep the case'
		);
	}//end testAnAssigneeWithoutAnAccountFallsBackToTheReporter()

	/**
	 * A reassignment in Jira changes the owner the next write sets.
	 *
	 * @return void
	 */
	public function testAReassignmentMovesTheOwner(): void {
		$before = $this->facts(issue: self::issue(assignee: ['accountId' => 'acc-ruth'], reporter: ['accountId' => 'acc-ruth']));
		$after  = $this->facts(issue: self::issue(assignee: ['accountId' => 'acc-kees'], reporter: ['accountId' => 'acc-ruth']));

		$this->assertSame(expected: 'ruth', actual: self::ownerFor(facts: $before, accounts: ['kees', 'ruth']));
		$this->assertSame(expected: 'kees', actual: self::ownerFor(facts: $after, accounts: ['kees', 'ruth']));
	}//end testAReassignmentMovesTheOwner()

	/**
	 * An issue with nobody on it names no owner, so the write keeps the one the case has.
	 *
	 * @return void
	 */
	public function testAnIssueWithNobodyNamesNoOwner(): void {
		$facts = $this->facts(issue: self::issue(assignee: null, reporter: null));

		$this->assertNull(actual: self::ownerFor(facts: $facts, accounts: ['kees', 'ruth']));
	}//end testAnIssueWithNobodyNamesNoOwner()

	/**
	 * The case write passes the behandelaar, then the melder, as owner candidates.
	 *
	 * @return void
	 */
	public function testTheCaseWritePassesTheOwnerCandidates(): void {
		$config = self::upsertNode(id: 'case-write');

		$this->assertSame(expected: ['{{facts.behandelaar}}', '{{facts.melder}}'], actual: $config['owner']);
		$this->assertSame(expected: 'upsert', actual: $config['operation']);
	}//end testTheCaseWritePassesTheOwnerCandidates()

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

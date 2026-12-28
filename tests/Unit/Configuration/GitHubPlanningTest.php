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
 * A GitHub milestone lands as a planninq release and an issue as a planninq task in it.
 *
 * Runs the package's mappings through OpenRegister's real mapping engine and reads the flows that write them.
 *
 * @spec openspec/changes/github-planning-in-planninq/specs/issue-tracker-sync/spec.md
 */
final class GitHubPlanningTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/github-issues';

	private const CASE_UUID = 'cccccccc-3333-5333-8444-555555555555';

	private const CASE_TYPE = '11111111-3333-5333-8444-555555555555';

	private const FOUND_PROJECT = 'eeeeeeee-3333-5333-8444-555555555555';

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
		$this->engine = OpenRegisterMappingEngine::mappingService(test: $this, accounts: []);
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
	 * A package mapping run over an item.
	 *
	 * @param string               $slug The mapping slug.
	 * @param array<string, mixed> $item The item.
	 *
	 * @return array<string, mixed>
	 */
	private function map(string $slug, array $item): array {
		return $this->engine->executeMapping(mapping: self::file(path: 'mappings/' . $slug . '.json'), input: $item);
	}//end map()

	/**
	 * The package's settings with planning on for one repository.
	 *
	 * @param array<string, string> $projects Repository to project key.
	 *
	 * @return array<string, mixed>
	 */
	private function settings(array $projects = ['example-org/example-repo' => 'EXR']): array {
		$settings                         = $this->map(slug: 'github-issues-settings', item: ['trigger' => true]);
		$settings['repositories']         = ['example-org/example-repo'];
		$settings['defaultCaseType']      = self::CASE_TYPE;
		$settings['planning']['enabled']  = true;
		$settings['planning']['projects'] = $projects;

		return $settings;
	}//end settings()

	/**
	 * A GitHub issue as the search gives it.
	 *
	 * @param array<string, mixed> $extra Fields to set.
	 *
	 * @return array<string, mixed>
	 */
	private static function issue(array $extra = []): array {
		return $extra + [
			'number'         => 12,
			'title'          => 'Plan the milestone',
			'state'          => 'open',
			'state_reason'   => null,
			'repository_url' => 'https://api.github.com/repos/Example-Org/Example-Repo',
			'labels'         => [],
			'assignees'      => [],
			'milestone'      => ['number' => 3, 'title' => 'v2', 'description' => 'The second', 'state' => 'open', 'due_on' => '2027-01-31T08:00:00Z'],
		];
	}//end issue()

	/**
	 * The item the planning flow builds for an issue.
	 *
	 * @param array<string, mixed>      $issue       The issue.
	 * @param array<string, mixed>|null $settings    The settings, or the defaults.
	 * @param array<int, mixed>         $projectRows What the project read finds.
	 *
	 * @return array<string, mixed>
	 */
	private function planned(array $issue, ?array $settings = null, array $projectRows = []): array {
		$item                 = ['issue' => $issue, 'stored' => null, 'settings' => ($settings ?? $this->settings()), 'written' => ['uuid' => self::CASE_UUID]];
		$item['facts']        = $this->map(slug: 'github-issue-facts', item: $item);
		$item['plan']         = $this->map(slug: 'github-issue-plan-facts', item: $item);
		$item['projectFound'] = $projectRows;
		$item['planned']      = $this->map(slug: 'github-issue-plan-objects', item: $item);
		$item['task']         = $this->map(slug: 'github-issue-to-planninq-task', item: $item);

		return $item;
	}//end planned()

	/**
	 * A deterministic uuid as the engine derives it.
	 *
	 * @param string $name The name.
	 *
	 * @return string
	 */
	private function uuidFor(string $name): string {
		return (string)$this->engine->executeMapping(mapping: ['mapping' => ['id' => "{{ uuidFor('" . $name . "', 'url') }}"], 'passThrough' => false], input: [])['id'];
	}//end uuidFor()

	/**
	 * The milestone becomes a release of the repository's project, and the task sits in it.
	 *
	 * @return void
	 */
	public function testTheMilestoneBecomesARelease(): void {
		$item = $this->planned(issue: self::issue());

		$this->assertSame(expected: 'EXR', actual: $item['plan']['projectKey']);
		$this->assertTrue(condition: $item['plan']['plannable']);
		$this->assertSame(expected: ['title' => 'Example-Org/Example-Repo', 'key' => 'EXR', 'status' => 'active'], actual: $item['planned']['project']);
		$this->assertSame(
			expected: ['title' => 'v2', 'project' => $item['planned']['projectUuid'], 'status' => 'planned', 'description' => 'The second', 'releaseDate' => '2027-01-31'],
			actual: $item['planned']['release']
		);
		$this->assertSame(expected: $this->uuidFor(name: 'github:milestone:example-org/example-repo#3:EXR'), actual: $item['task']['release']);

		$closed = $this->planned(issue: self::issue(extra: ['milestone' => ['number' => 2, 'title' => 'v1', 'state' => 'closed']]));
		$this->assertSame(expected: 'released', actual: $closed['planned']['release']['status']);
	}//end testTheMilestoneBecomesARelease()

	/**
	 * The task plans the case with its title, status and release, and holds no GitHub reference.
	 *
	 * @return void
	 */
	public function testTheTaskPlansTheCase(): void {
		$task = $this->planned(issue: self::issue())['task'];

		$this->assertSame(expected: 'Plan the milestone', actual: $task['title']);
		$this->assertSame(expected: 'open', actual: $task['status']);
		$this->assertSame(expected: self::CASE_UUID, actual: $task['zaakUuid']);
		$this->assertSame(expected: '2027-01-31', actual: $task['dueDate']);
		$this->assertArrayNotHasKey(key: 'key', array: $task);

		$done = $this->planned(issue: self::issue(extra: ['state' => 'closed', 'state_reason' => 'completed']))['task'];
		$this->assertSame(expected: 'done', actual: $done['status']);
		$dropped = $this->planned(issue: self::issue(extra: ['state' => 'closed', 'state_reason' => 'not_planned']))['task'];
		$this->assertSame(expected: 'cancelled', actual: $dropped['status']);

		$none = $this->planned(issue: self::issue(extra: ['milestone' => null]));
		$this->assertTrue(condition: $none['plan']['noRelease']);
		$this->assertNull(actual: $none['task']['release'], message: 'an issue taken out of its milestone leaves the release');
	}//end testTheTaskPlansTheCase()

	/**
	 * A project with the key is reused; the `*` entry plans every repository; a repository without an entry is not planned.
	 *
	 * @return void
	 */
	public function testTheRepositoryNamesTheProject(): void {
		$found = $this->planned(issue: self::issue(), projectRows: [['id' => self::FOUND_PROJECT, 'key' => 'EXR']]);
		$this->assertSame(expected: self::FOUND_PROJECT, actual: $found['task']['project']);
		$this->assertTrue(condition: $found['planned']['projectExists']);

		$all = $this->planned(issue: self::issue(), settings: $this->settings(projects: ['*' => 'fleet']));
		$this->assertSame(expected: 'FLEET', actual: $all['plan']['projectKey']);
		$this->assertSame(expected: 'FLEET', actual: $all['planned']['project']['title']);

		$other = $this->planned(issue: self::issue(), settings: $this->settings(projects: ['example-org/other' => 'OTH']));
		$this->assertFalse(condition: $other['plan']['plannable']);
	}//end testTheRepositoryNamesTheProject()

	/**
	 * With planning on the case gets no `mijlpaal` property; without, it keeps it.
	 *
	 * @return void
	 */
	public function testPlanningMovesTheMilestoneOffTheCase(): void {
		$names = function (array $settings): array {
			$item          = ['issue' => self::issue(), 'stored' => null, 'settings' => $settings];
			$item['facts'] = $this->map(slug: 'github-issue-facts', item: $item);
			return array_column($this->map(slug: 'github-issue-to-case', item: $item)['properties'], 'name');
		};

		$settings = $this->settings();
		$this->assertNotContains(needle: 'mijlpaal', haystack: $names($settings));
		$this->assertContains(needle: 'trackerStatus', haystack: $names($settings));
		$settings['planning']['enabled'] = false;
		$this->assertContains(needle: 'mijlpaal', haystack: $names($settings));
	}//end testPlanningMovesTheMilestoneOffTheCase()

	/**
	 * The inbound flow plans after the case write, only with planning on, and writes as an import.
	 *
	 * @return void
	 */
	public function testThePlanningFlowRunsAfterTheCase(): void {
		$inbound = self::file(path: 'flows/github-issue-inbound.json');
		$this->assertContains(needle: ['from' => 'commit', 'id' => 'commit-planning', 'to' => 'planning'], haystack: $inbound['edges']);

		$nodes = array_column(self::file(path: 'flows/github-issue-planning.json')['nodes'], null, 'id');
		$this->assertSame(expected: ['==' => [['var' => 'json.settings.planning.enabled'], true]], actual: $nodes['enabled']['config']['condition']['and'][0]);
		$this->assertSame(expected: 'planned.projectExists', actual: $nodes['project-write']['config']['skipWhen']);
		$this->assertSame(expected: 'plan.noRelease', actual: $nodes['release-write']['config']['skipWhen']);
		$this->assertSame(expected: 'import', actual: $nodes['task-write']['config']['lifecycle']);
		$this->assertSame(expected: 'github-planning-tasks', actual: $nodes['task-commit']['config']['synchronization']);

		$defaults = $this->map(slug: 'github-issues-settings', item: ['trigger' => true]);
		$this->assertFalse(condition: $defaults['planning']['enabled'], message: 'the package ships with planning off');
		$this->assertSame(expected: [], actual: $defaults['planning']['projects']);
	}//end testThePlanningFlowRunsAfterTheCase()
}//end class

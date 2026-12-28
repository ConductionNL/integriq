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
 * A Jira issue's project, sprint, fixVersion and estimate land in planninq, and Tempo hours book to that project.
 *
 * Runs the package's mappings through OpenRegister's real mapping engine and reads the flows that write them.
 *
 * @spec openspec/changes/jira-planning-in-planninq/specs/jira-tempo-sync/spec.md
 */
final class JiraPlanningTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/atlassian-jira-tempo';

	private const CASE_UUID = 'cccccccc-2222-5333-8444-555555555555';

	private const FOUND_PROJECT = 'eeeeeeee-2222-5333-8444-555555555555';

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
		$this->engine = OpenRegisterMappingEngine::mappingService(test: $this, accounts: ['kees' => 'kees']);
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
	 * The package's settings with planning on and the custom fields set.
	 *
	 * @return array<string, mixed>
	 */
	private function settings(): array {
		$settings                        = $this->map(slug: 'jira-tempo-settings', item: ['trigger' => true]);
		$settings['caseType']            = '11111111-2222-5333-8444-555555555555';
		$settings['planning']['enabled'] = true;
		$settings['fields']              = array_replace($settings['fields'], ['sprint' => 'sprints', 'estimate' => ['points'], 'tshirt' => 'size']);

		return $settings;
	}//end settings()

	/**
	 * A synthetic issue of project CON, with fields merged over the defaults.
	 *
	 * @param array<string, mixed> $fields The fields to set.
	 *
	 * @return array<string, mixed>
	 */
	private static function issue(array $fields = []): array {
		return [
			'id'     => '20042',
			'key'    => 'CON-42',
			'fields' => array_merge(
				[
					'summary'   => 'Plan the import',
					'project'   => ['id' => '10000', 'key' => 'CON', 'name' => 'Conduction'],
					'issuetype' => ['name' => 'Task'],
					'priority'  => ['name' => 'High'],
					'status'    => ['name' => 'In Progress', 'statusCategory' => ['key' => 'indeterminate']],
				],
				$fields
			),
		];
	}//end issue()

	/**
	 * The item the planning flow builds for an issue, up to the task.
	 *
	 * @param array<string, mixed>      $issue       The issue.
	 * @param array<string, mixed>|null $settings    The settings, or the defaults.
	 * @param array<int, mixed>         $projectRows What the project read finds.
	 * @param array<int, mixed>         $epicRows    What the epic read finds.
	 *
	 * @return array<string, mixed>
	 */
	private function planned(array $issue, ?array $settings = null, array $projectRows = [], array $epicRows = []): array {
		$item          = ['issue' => $issue, 'settings' => ($settings ?? $this->settings()), 'categories' => []];
		$item['facts'] = $this->map(slug: 'jira-issue-facts', item: $item);
		$item['facts']['caseUuid'] = self::CASE_UUID;
		$item['plan']              = $this->map(slug: 'jira-issue-plan-facts', item: $item);
		$item['projectFound']      = $projectRows;
		$item['planned']           = $this->map(slug: 'jira-issue-plan-objects', item: $item);
		$item['epicFound']         = $epicRows;
		$item['task']              = $this->map(slug: 'jira-issue-to-planninq-task', item: $item);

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
	 * A flow's nodes by id.
	 *
	 * @param string $slug The flow slug.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function nodes(string $slug): array {
		return array_column(self::file(path: 'flows/' . $slug . '.json')['nodes'], null, 'id');
	}//end nodes()

	/**
	 * A new Jira project becomes a planninq project with its key, its name and the uuid Tempo books to.
	 *
	 * @return void
	 */
	public function testAJiraProjectBecomesAPlanninqProjectWithItsKey(): void {
		$item = $this->planned(issue: self::issue());

		$this->assertSame(expected: 'CON', actual: $item['plan']['projectKey']);
		$this->assertTrue(condition: $item['plan']['plannable']);
		$this->assertSame(expected: $this->uuidFor(name: 'jira:project:CON'), actual: $item['planned']['projectUuid']);
		$this->assertFalse(condition: $item['planned']['projectExists']);
		$this->assertSame(expected: ['title' => 'Conduction', 'key' => 'CON', 'status' => 'active'], actual: $item['planned']['project']);
		$this->assertSame(expected: $item['planned']['projectUuid'], actual: $item['task']['project']);
	}//end testAJiraProjectBecomesAPlanninqProjectWithItsKey()

	/**
	 * A planninq project that already has the key is reused, and the write step leaves it as it is.
	 *
	 * @return void
	 */
	public function testAnExistingProjectWithTheKeyIsReused(): void {
		$item = $this->planned(issue: self::issue(), projectRows: [['id' => self::FOUND_PROJECT, 'key' => 'CON', 'title' => 'Own title']]);

		$this->assertSame(expected: self::FOUND_PROJECT, actual: $item['planned']['projectUuid']);
		$this->assertTrue(condition: $item['planned']['projectExists']);
		$this->assertSame(expected: self::FOUND_PROJECT, actual: $item['planned']['iteration']['project'] ?? self::FOUND_PROJECT);
		$this->assertSame(expected: self::FOUND_PROJECT, actual: $item['task']['project']);
		$this->assertSame(expected: 'planned.projectExists', actual: self::nodes(slug: 'jira-issue-planning')['project-write']['config']['skipWhen']);
	}//end testAnExistingProjectWithTheKeyIsReused()

	/**
	 * A key planninq does not accept as a project key is not planned.
	 *
	 * @return void
	 */
	public function testAKeyPlanninqRefusesIsNotPlanned(): void {
		$item = $this->planned(issue: array_replace(self::issue(), ['key' => 'LONG_PROJECT-1']) + ['fields' => []]);
		$long = $this->planned(issue: self::issue(fields: ['project' => ['key' => 'LONG_PROJECT']]));

		$this->assertFalse(condition: $long['plan']['plannable']);
		$this->assertTrue(condition: $item['plan']['plannable'], message: 'the project field wins over the issue key');
	}//end testAKeyPlanninqRefusesIsNotPlanned()

	/**
	 * The active sprint becomes an iteration of the project with its name, goal, dates and state, and holds the task.
	 *
	 * @return void
	 */
	public function testTheSprintBecomesAnIterationOfTheProject(): void {
		$sprints = [
			['id' => 11, 'name' => 'Sprint 11', 'state' => 'closed', 'startDate' => '2026-11-30T09:00:00.000Z', 'endDate' => '2026-12-13T17:00:00.000Z'],
			['id' => 12, 'name' => 'Sprint 12', 'state' => 'active', 'goal' => 'Import done', 'startDate' => '2026-12-14T09:00:00.000Z', 'endDate' => '2026-12-27T17:00:00.000Z'],
			['id' => 13, 'name' => 'Sprint 13', 'state' => 'future'],
		];
		$item = $this->planned(issue: self::issue(fields: ['sprints' => $sprints]));

		$this->assertFalse(condition: $item['plan']['noSprint']);
		$this->assertSame(
			expected: ['name' => 'Sprint 12', 'project' => $item['planned']['projectUuid'], 'status' => 'active', 'goal' => 'Import done', 'startDate' => '2026-12-14', 'endDate' => '2026-12-27'],
			actual: $item['planned']['iteration']
		);
		$this->assertSame(expected: $this->uuidFor(name: 'jira:sprint:12:CON'), actual: $item['plan']['sprintUuid'], message: 'one iteration per sprint and project');
		$this->assertSame(expected: $item['plan']['sprintUuid'], actual: $item['task']['iteration']);

		$closed = $this->planned(issue: self::issue(fields: ['sprints' => [$sprints[0]]]));
		$this->assertSame(expected: 'closed', actual: $closed['planned']['iteration']['status']);
		$future = $this->planned(issue: self::issue(fields: ['sprints' => [$sprints[0], $sprints[2]]]));
		$this->assertSame(expected: 'Sprint 13', actual: $future['planned']['iteration']['name'], message: 'an open sprint wins over a closed one');
		$this->assertSame(expected: 'planned', actual: $future['planned']['iteration']['status']);
	}//end testTheSprintBecomesAnIterationOfTheProject()

	/**
	 * An issue without a sprint or fixVersion writes none, and its task leaves both.
	 *
	 * @return void
	 */
	public function testWithoutASprintOrVersionTheTaskLeavesBoth(): void {
		$item = $this->planned(issue: self::issue());

		$this->assertTrue(condition: $item['plan']['noSprint']);
		$this->assertTrue(condition: $item['plan']['noRelease']);
		$this->assertArrayHasKey(key: 'iteration', array: $item['task']);
		$this->assertNull(actual: $item['task']['iteration'], message: 'an issue taken out of its sprint leaves the iteration');
		$this->assertNull(actual: $item['task']['release']);
		$nodes = self::nodes(slug: 'jira-issue-planning');
		$this->assertSame(expected: 'plan.noSprint', actual: $nodes['iteration-write']['config']['skipWhen']);
		$this->assertSame(expected: 'plan.noRelease', actual: $nodes['release-write']['config']['skipWhen']);
	}//end testWithoutASprintOrVersionTheTaskLeavesBoth()

	/**
	 * The open fixVersion becomes a release of the project; a released or archived one carries that status.
	 *
	 * @return void
	 */
	public function testTheFixVersionBecomesARelease(): void {
		$versions = [
			['id' => '501', 'name' => '1.3', 'released' => true, 'releaseDate' => '2026-11-01'],
			['id' => '502', 'name' => '1.4', 'released' => false, 'archived' => false, 'description' => 'Planning', 'releaseDate' => '2027-01-15'],
		];
		$item = $this->planned(issue: self::issue(fields: ['fixVersions' => $versions]));

		$this->assertSame(
			expected: ['title' => '1.4', 'project' => $item['planned']['projectUuid'], 'status' => 'planned', 'description' => 'Planning', 'releaseDate' => '2027-01-15'],
			actual: $item['planned']['release']
		);
		$this->assertSame(expected: $this->uuidFor(name: 'jira:version:502'), actual: $item['task']['release']);

		$shipped = $this->planned(issue: self::issue(fields: ['fixVersions' => [$versions[0]]]));
		$this->assertSame(expected: 'released', actual: $shipped['planned']['release']['status']);
		$archived = $this->planned(issue: self::issue(fields: ['fixVersions' => [['id' => '503', 'name' => '0.9', 'released' => true, 'archived' => true]]]));
		$this->assertSame(expected: 'archived', actual: $archived['planned']['release']['status']);
	}//end testTheFixVersionBecomesARelease()

	/**
	 * The task carries the issue's title, status, priority, type, case, estimate and size, and no Jira key.
	 *
	 * @return void
	 */
	public function testTheTaskPlansTheCase(): void {
		$item = $this->planned(issue: self::issue(fields: ['points' => 5, 'size' => ['value' => 'm'], 'duedate' => '2027-01-10']));
		$task = $item['task'];

		$this->assertSame(expected: 'Plan the import', actual: $task['title']);
		$this->assertSame(expected: 'in_progress', actual: $task['status']);
		$this->assertSame(expected: 'high', actual: $task['priority']);
		$this->assertSame(expected: 'taak', actual: $task['issueType']);
		$this->assertSame(expected: self::CASE_UUID, actual: $task['zaakUuid']);
		$this->assertSame(expected: 5.0, actual: $task['storyPoints']);
		$this->assertSame(expected: 'M', actual: $task['estimateSize']);
		$this->assertSame(expected: '2027-01-10', actual: $task['dueDate']);
		$this->assertArrayNotHasKey(key: 'key', array: $task, message: 'the Jira key lives on the contract');
		$this->assertArrayNotHasKey(key: 'metadata', array: $task);
		$this->assertSame(expected: $this->uuidFor(name: 'jira:task:20042'), actual: $item['plan']['taskUuid']);

		$done = $this->planned(issue: self::issue(fields: ['status' => ['name' => 'Done', 'statusCategory' => ['key' => 'done']]]))['task'];
		$this->assertSame(expected: 'done', actual: $done['status']);
		$this->assertArrayNotHasKey(key: 'storyPoints', array: $done, message: 'no estimate writes none');
		$this->assertArrayNotHasKey(key: 'estimateSize', array: $done);

		$settings = $this->settings();
		$settings['planning']['taskStatus']['byName'] = ['afgewezen' => 'cancelled'];
		$rejected = $this->planned(issue: self::issue(fields: ['status' => ['name' => 'Afgewezen', 'statusCategory' => ['key' => 'done']]]), settings: $settings)['task'];
		$this->assertSame(expected: 'cancelled', actual: $rejected['status'], message: 'a status name wins over its category');
	}//end testTheTaskPlansTheCase()

	/**
	 * A task sits under its parent epic's task once that task exists in the same project; an epic is marked and sits in none.
	 *
	 * @return void
	 */
	public function testTheTaskSitsUnderItsEpic(): void {
		$parent   = ['id' => '20001', 'key' => 'CON-1', 'fields' => ['issuetype' => ['name' => 'Epic', 'hierarchyLevel' => 1]]];
		$epicTask = $this->uuidFor(name: 'jira:task:20001');
		$project  = $this->uuidFor(name: 'jira:project:CON');

		$found = $this->planned(issue: self::issue(fields: ['parent' => $parent]), epicRows: [['id' => $epicTask, 'issueType' => 'epic', 'project' => $project]]);
		$this->assertSame(expected: $epicTask, actual: $found['plan']['epicLookup']);
		$this->assertSame(expected: $epicTask, actual: $found['task']['epic']);

		$missing = $this->planned(issue: self::issue(fields: ['parent' => $parent]));
		$this->assertArrayNotHasKey(key: 'epic', array: $missing['task'], message: 'an epic task not written yet leaves the stored epic');

		$elsewhere = $this->planned(issue: self::issue(fields: ['parent' => $parent]), epicRows: [['id' => $epicTask, 'issueType' => 'epic', 'project' => self::FOUND_PROJECT]]);
		$this->assertArrayNotHasKey(key: 'epic', array: $elsewhere['task'], message: 'planninq refuses an epic of another project');

		$story = $this->planned(issue: self::issue(fields: ['parent' => ['id' => '20002', 'fields' => ['issuetype' => ['name' => 'Story']]]]));
		$this->assertNull(actual: $story['task']['epic'], message: 'a parent that is no epic gives no epic');
		$this->assertNotSame(expected: $this->uuidFor(name: 'jira:task:20002'), actual: $story['plan']['epicLookup']);

		$epic = $this->planned(issue: self::issue(fields: ['issuetype' => ['name' => 'Epic', 'hierarchyLevel' => 1]]));
		$this->assertSame(expected: 'epic', actual: $epic['task']['issueType']);
		$this->assertNull(actual: $epic['task']['epic']);
	}//end testTheTaskSitsUnderItsEpic()

	/**
	 * With planning on the case gets no sprint, estimate or size property; without, it keeps them.
	 *
	 * @return void
	 */
	public function testPlanningMovesSprintAndEstimateOffTheCase(): void {
		$settings = $this->settings();
		$settings['caseTypes']      = 'split';
		$settings['defaultProfile'] = 'issue';
		$settings['profiles']       = ['issue' => [
			'caseType'   => '11111111-2222-5333-8444-555555555555',
			'properties' => ['sprint' => 'p-sprint', 'schatting' => 'p-schatting', 'tshirt' => 'p-tshirt', 'externeSleutel' => 'p-key'],
			'statuses'   => ['nieuw' => 's-nieuw'],
			'byCategory' => ['new' => 'nieuw', 'indeterminate' => 'nieuw'],
			'byName'     => [],
		]];
		$issue = self::issue(fields: ['sprints' => [['id' => 12, 'name' => 'Sprint 12', 'state' => 'active']], 'points' => 3, 'size' => ['value' => 'S']]);

		$names = function (array $settings) use ($issue): array {
			$item          = ['issue' => $issue, 'settings' => $settings, 'categories' => []];
			$item['facts'] = $this->map(slug: 'jira-issue-facts', item: $item);
			return array_column($this->map(slug: 'jira-issue-to-case', item: $item)['properties'], 'name');
		};

		$planned = $names($settings);
		$this->assertContains(needle: 'externeSleutel', haystack: $planned);
		$this->assertNotContains(needle: 'sprint', haystack: $planned);
		$this->assertNotContains(needle: 'schatting', haystack: $planned);
		$this->assertNotContains(needle: 'tshirt', haystack: $planned);

		$settings['planning']['enabled'] = false;
		$this->assertSame(expected: ['externeSleutel', 'sprint', 'schatting', 'tshirt'], actual: array_values(array_intersect($names($settings), ['externeSleutel', 'sprint', 'schatting', 'tshirt'])));
	}//end testPlanningMovesSprintAndEstimateOffTheCase()

	/**
	 * The planning runs after the case write, only with planning on and never for a restricted issue, and writes as an import.
	 *
	 * @return void
	 */
	public function testThePlanningFlowRunsAfterTheCaseAndOnlyWhenOn(): void {
		$upsert = self::file(path: 'flows/jira-issue-upsert.json');
		$this->assertContains(needle: ['from' => 'commit', 'id' => 'commit-planning', 'to' => 'planning'], haystack: $upsert['edges']);
		$this->assertSame(expected: 'jira-issue-planning', actual: array_column($upsert['nodes'], null, 'id')['planning']['config']['flow']);

		$nodes = self::nodes(slug: 'jira-issue-planning');
		$this->assertSame(
			expected: ['and' => [['==' => [['var' => 'json.settings.planning.enabled'], true]], ['==' => [['var' => 'json.facts.restricted'], false]]]],
			actual: $nodes['enabled']['config']['condition']
		);
		foreach (['iteration-write', 'release-write', 'task-write'] as $id) {
			$this->assertSame(expected: 'import', actual: $nodes[$id]['config']['lifecycle'], message: $id);
			$this->assertFalse(condition: $nodes[$id]['config']['replace'], message: $id . ' keeps what planninq owns');
		}

		$this->assertSame(expected: 'jira-planning-tasks', actual: $nodes['task-commit']['config']['synchronization']);
		$this->assertSame(expected: 'plan.key', actual: $nodes['task-commit']['config']['originKeyPosition']);
		$defaults = $this->map(slug: 'jira-tempo-settings', item: ['trigger' => true]);
		$this->assertFalse(condition: $defaults['planning']['enabled'], message: 'the package ships with planning off');
	}//end testThePlanningFlowRunsAfterTheCaseAndOnlyWhenOn()

	/**
	 * A Tempo entry books to the planninq project of its Jira key: the map first, then the found project, then the uuid a new one gets.
	 *
	 * @return void
	 */
	public function testTempoHoursBookToThePlanninqProject(): void {
		$settings = $this->settings();
		$worklog  = ['tempoWorklogId' => 4711, 'issue' => ['id' => 20042], 'author' => ['accountId' => 'acc-kees'], 'timeSpentSeconds' => 3600, 'startDate' => '2026-12-21', 'attributes' => ['values' => []]];
		$wfacts   = $this->map(slug: 'tempo-worklog-facts', item: ['worklog' => $worklog, 'settings' => $settings, 'issueKeys' => ['20042' => 'CON-42']]);
		$this->assertSame(expected: 'CON', actual: $wfacts['projectLookup']);

		$entry = function (array $found, array $settings) use ($worklog, $wfacts): string {
			$item = ['worklog' => $worklog, 'wfacts' => $wfacts, 'part' => $wfacts['parts'][0], 'caseUuid' => self::CASE_UUID, 'caseExists' => true, 'caseFound' => [], 'settings' => $settings, 'authorUid' => 'kees', 'employeeFound' => [], 'projectFound' => $found];
			return (string)$this->map(slug: 'tempo-worklog-to-time-entry', item: $item)['projectId'];
		};

		$this->assertSame(expected: self::FOUND_PROJECT, actual: $entry([['id' => self::FOUND_PROJECT, 'key' => 'CON']], $settings));
		$this->assertSame(expected: $this->planned(issue: self::issue())['planned']['projectUuid'], actual: $entry([], $settings), message: 'the uuid the planning flow creates the project with');
		$settings['tempo']['projectMap'] = ['CON' => 'ffffffff-2222-5333-8444-555555555555'];
		$this->assertSame(expected: 'ffffffff-2222-5333-8444-555555555555', actual: $entry([['id' => self::FOUND_PROJECT, 'key' => 'CON']], $settings), message: 'the map wins');

		$none = $this->map(slug: 'tempo-worklog-facts', item: ['worklog' => $worklog, 'settings' => $settings, 'issueKeys' => []]);
		$this->assertSame(expected: 'jira:no-project', actual: $none['projectLookup'], message: 'a read filter never gets an empty key');

		$flow = self::file(path: 'flows/tempo-worklog-upsert.json');
		$route = array_column($flow['nodes'], null, 'id')['plan-route']['config'];
		$this->assertSame(expected: 'project-join', actual: $route['default'], message: 'without planning no planninq read is made');
		$this->assertSame(expected: 'project-read', actual: $route['rules'][0]['output']);
	}//end testTempoHoursBookToThePlanninqProject()
}//end class

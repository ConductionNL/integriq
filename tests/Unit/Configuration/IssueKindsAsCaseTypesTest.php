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
 * A Jira or GitHub issue lands on the dossiq case type of its kind (Bug, Wens, Vraag or Taak).
 *
 * Runs the packages' mappings through OpenRegister's real mapping engine with the Conduction values of
 * `examples/conduction-issues/`, whose case type and property definition ids are dossiq's fixed ones.
 *
 * @spec openspec/changes/jira-property-definitions-per-case-type/specs/jira-tempo-sync/spec.md
 */
final class IssueKindsAsCaseTypesTest extends TestCase {

	private const ROOT = __DIR__ . '/../../../';

	private const JIRA = 'configurations/atlassian-jira-tempo/mappings/';

	private const GITHUB = 'configurations/github-issues/mappings/';

	private const ISSUE = '0be24be1-2157-58fb-9e70-3757dbe32f61';

	private const TAAK = 'd38663fc-6869-5748-95ed-b0ba11d79186';

	private const BUG = '8e7b10a0-a178-599c-a996-dc27f51958d3';

	private const WENS = '4e67e4da-2c88-5260-8211-4cb03f438648';

	private const VRAAG = '3ded704c-3a9b-5a22-b963-0934cf4c404e';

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
		$this->engine = OpenRegisterMappingEngine::mappingService(test: $this);
	}//end setUp()

	/**
	 * A JSON file, decoded.
	 *
	 * @param string $path The path from the repository root.
	 *
	 * @return array<string, mixed>
	 */
	private static function json(string $path): array {
		$file = self::ROOT . $path;
		self::assertFileExists(filename: $file);

		return json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
	}//end json()

	/**
	 * A package's shipped settings with the Conduction values over them.
	 *
	 * @param string $package The package directory name.
	 * @param string $slug    The settings mapping slug.
	 *
	 * @return array<string, mixed>
	 */
	private function settings(string $package, string $slug): array {
		$shipped = $this->engine->executeMapping(
			mapping: self::json(path: 'configurations/' . $package . '/mappings/' . $slug . '.json'),
			input: ['trigger' => true]
		);

		return array_replace($shipped, self::json(path: 'examples/conduction-issues/' . $slug . '.json'));
	}//end settings()

	/**
	 * The case a Jira issue of this type maps to.
	 *
	 * @param string               $type     The Jira issue type name.
	 * @param array<string, mixed> $settings The settings.
	 *
	 * @return array<string, mixed>
	 */
	private function jiraCase(string $type, array $settings): array {
		$issue = [
			'id'     => '10042',
			'key'    => 'GO-42',
			'fields' => [
				'summary'    => 'Synthetic issue',
				'issuetype'  => ['name' => $type],
				'status'     => ['name' => 'In Progress', 'statusCategory' => ['key' => 'indeterminate']],
				'components' => [['name' => 'API']],
			],
		];
		$item          = ['issue' => $issue, 'settings' => $settings, 'categories' => []];
		$item['facts'] = $this->engine->executeMapping(mapping: self::json(path: self::JIRA . 'jira-issue-facts.json'), input: $item);

		return $this->engine->executeMapping(mapping: self::json(path: self::JIRA . 'jira-issue-to-case.json'), input: $item);
	}//end jiraCase()

	/**
	 * Jira issue types with the case type they land on.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function jiraKinds(): array {
		return [
			'Bug is Bug'                => ['Bug', self::BUG],
			'Story is Wens'             => ['Story', self::WENS],
			'Improvement is Wens'       => ['Improvement', self::WENS],
			'New Feature is Wens'       => ['New Feature', self::WENS],
			'Task is Taak'              => ['Task', self::TAAK],
			'Sub-task is Taak'          => ['Sub-task', self::TAAK],
			'Question is Vraag'         => ['Question', self::VRAAG],
			'An unknown type is Issue'  => ['Release', self::ISSUE],
		];
	}//end jiraKinds()

	/**
	 * Each Jira issue type lands on the case type of its kind, with that case type's property definitions.
	 *
	 * @param string $type     The Jira issue type.
	 * @param string $caseType The expected case type.
	 *
	 * @return void
	 */
	#[DataProvider('jiraKinds')]
	public function testAJiraIssueLandsOnTheCaseTypeOfItsKind(string $type, string $caseType): void {
		$settings = $this->settings(package: 'atlassian-jira-tempo', slug: 'jira-tempo-settings');
		$case     = $this->jiraCase(type: $type, settings: $settings);

		$this->assertSame(expected: $caseType, actual: $case['caseType']);

		$properties = array_column($case['properties'], null, 'name');
		$expected   = $settings['propertyDefinitions'][$caseType]['component'];
		$this->assertSame(
			expected: $expected,
			actual: $properties['component']['propertyDefinition'],
			message: 'the definition is the one of the routed case type'
		);

		if ($caseType === self::ISSUE) {
			$this->assertSame(
				expected: $settings['propertyDefinitions'][self::ISSUE]['type'],
				actual: $properties['type']['propertyDefinition'],
				message: 'an unrouted case keeps its type property'
			);
			return;
		}

		$this->assertArrayNotHasKey(key: 'type', array: $properties, message: 'a routed case carries no type property');
	}//end testAJiraIssueLandsOnTheCaseTypeOfItsKind()

	/**
	 * The shipped Jira settings hold no case type id: those belong in an organisation's overlay.
	 *
	 * @return void
	 */
	public function testThePackageStaysFreeOfCaseTypeIds(): void {
		$shipped = $this->engine->executeMapping(
			mapping: self::json(path: self::JIRA . 'jira-tempo-settings.json'),
			input: ['trigger' => true]
		);

		$this->assertSame(expected: [], actual: $shipped['typeCaseTypes']);
		$this->assertSame(expected: 'vraag', actual: $shipped['types']['Question']);
		$this->assertSame(expected: 'taak', actual: $shipped['types']['Sub-task']);
	}//end testThePackageStaysFreeOfCaseTypeIds()

	/**
	 * GitHub issues land on Bug, Wens, Vraag or Taak by their label, else on Issue.
	 *
	 * @return array<string, array{list<string>, string}>
	 */
	public static function githubKinds(): array {
		return [
			'bug label'         => [['bug'], self::BUG],
			'enhancement label' => [['enhancement'], self::WENS],
			'question label'    => [['question'], self::VRAAG],
			'story label'       => [['story', 'points:3'], self::TAAK],
			'no known label'    => [['documentation'], self::ISSUE],
		];
	}//end githubKinds()

	/**
	 * A GitHub issue follows its label to a case type, and its properties carry that type's definitions.
	 *
	 * @param list<string> $labels   The issue's labels.
	 * @param string       $caseType The expected case type.
	 *
	 * @return void
	 */
	#[DataProvider('githubKinds')]
	public function testAGithubIssueFollowsItsLabel(array $labels, string $caseType): void {
		$settings = $this->settings(package: 'github-issues', slug: 'github-issues-settings');
		$settings['repositories'] = ['example-org/example-repo'];
		$issue = [
			'number'         => 12,
			'title'          => 'An issue',
			'body'           => 'It happens.',
			'state'          => 'open',
			'state_reason'   => null,
			'html_url'       => 'https://github.com/example-org/example-repo/issues/12',
			'repository_url' => 'https://api.github.com/repos/Example-Org/Example-Repo',
			'user'           => ['login' => 'octocat'],
			'labels'         => array_map(static fn (string $name): array => ['name' => $name], $labels),
			'assignees'      => [],
			'milestone'      => null,
			'created_at'     => '2026-03-01T09:30:00Z',
			'closed_at'      => null,
			'updated_at'     => '2026-03-05T10:00:00Z',
		];
		$item          = ['issue' => $issue, 'stored' => null, 'settings' => $settings];
		$item['facts'] = $this->engine->executeMapping(mapping: self::json(path: self::GITHUB . 'github-issue-facts.json'), input: $item);
		$case          = $this->engine->executeMapping(mapping: self::json(path: self::GITHUB . 'github-issue-to-case.json'), input: $item);

		$this->assertSame(expected: $caseType, actual: $item['facts']['caseType']);
		$this->assertSame(expected: $caseType, actual: $case['caseType']);

		$properties = array_column($case['properties'], null, 'name');
		$this->assertSame(
			expected: $settings['propertyDefinitions'][$caseType]['trackerStatus'],
			actual: $properties['trackerStatus']['propertyDefinition']
		);
	}//end testAGithubIssueFollowsItsLabel()

	/**
	 * A story issue's sections still fill their properties under the Taak type's definitions.
	 *
	 * @return void
	 */
	public function testAStoryKeepsItsSectionsUnderTheTaakDefinitions(): void {
		$settings = $this->settings(package: 'github-issues', slug: 'github-issues-settings');
		$body     = implode(
			"\n\n",
			[
				'As a user, I want a thing, so that it helps.',
				"## Acceptance criteria\n\n- [ ] **Scenario: It works**",
				"## Definition of done\n\n- [x] CI green",
				"## Spec\n\n`openspec/changes/example/`",
				"## Branch\n\nBase `main`.",
				"## Tasks\n\n- [ ] Write the spec\n",
			]
		);
		$case     = [
			'caseType'          => self::TAAK,
			'title'             => 'A story',
			'description'       => $body,
			'externalReference' => 'github:example-org/example-repo#7',
			'tags'              => ['story'],
			'properties'        => [],
		];
		$result   = $this->engine->executeMapping(
			mapping: self::json(path: self::GITHUB . 'github-story-to-case.json'),
			input: ['case' => $case, 'stored' => ['tags' => ['story'], 'properties' => []], 'settings' => $settings]
		);

		$properties = array_column($result['properties'], null, 'name');
		foreach (['acceptatiecriteria', 'definitionOfDone', 'specificatie', 'branch', 'taken'] as $name) {
			$this->assertArrayHasKey(key: $name, array: $properties, message: $name . ' is filled');
			$this->assertSame(
				expected: $settings['propertyDefinitions'][self::TAAK][$name],
				actual: $properties[$name]['propertyDefinition'],
				message: $name . ' carries the Taak definition'
			);
		}
	}//end testAStoryKeepsItsSectionsUnderTheTaakDefinitions()
}//end class

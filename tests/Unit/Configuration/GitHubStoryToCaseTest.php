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
 * The `github-story-to-case` mapping puts a story issue's structure on its case.
 *
 * Runs the package mapping through OpenRegister's real mapping engine on synthetic cases.
 *
 * @spec openspec/changes/issue-tracker-story-structure/specs/issue-tracker-sync/spec.md#requirement-a-story-issue-lands-on-its-case-with-its-structure-req-its-030
 */
final class GitHubStoryToCaseTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/github-issues';

	private const BODY = "As a user, I want a thing, so that it helps.\r\n\r\n## Acceptance criteria\r\n\r\n- [ ] **Scenario: It works**\r\n  - Given a\r\n  - When b\r\n  - Then c\r\n\r\n## Definition of done\r\n\r\n- [x] CI green\r\n\r\n## Tasks\r\n\r\n- [ ] Write the spec\r\n- [X] Build the mapping\r\n- not a task\r\n\r\n## Spec\r\n\r\n`openspec/changes/example/`\r\n\r\n## Notes\r\n\r\nNot mapped.";

	/**
	 * The engine.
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
	 * A package mapping by slug.
	 *
	 * @param string $slug The mapping slug.
	 *
	 * @return array<string, mixed>
	 */
	private static function mapping(string $slug): array {
		$path = self::PACKAGE . '/mappings/' . $slug . '.json';
		self::assertFileExists($path);

		return json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
	}//end mapping()

	/**
	 * The shipped settings, with one property definition.
	 *
	 * @return array<string, mixed>
	 */
	private function settings(): array {
		$settings = $this->engine->executeMapping(self::mapping('github-issues-settings'), ['trigger' => true]);
		$settings['propertyDefinitions'] = ['taken' => 'd-tasks'];

		return $settings;
	}//end settings()

	/**
	 * A merged case with these labels and this body.
	 *
	 * @param list<string> $labels The labels.
	 * @param string       $body   The description.
	 *
	 * @return array<string, mixed>
	 */
	private static function mergedCase(array $labels, string $body): array {
		return [
			'caseType'          => 'ct-story',
			'title'             => 'A story',
			'description'       => $body,
			'externalReference' => 'github:example-org/example-repo#7',
			'properties'        => [
				['name' => 'eigen', 'value' => 'own value'],
				['name' => 'labels', 'value' => json_encode($labels)],
				['name' => 'taken', 'value' => '[{"text":"stale","done":false}]'],
			],
		];
	}//end mergedCase()

	/**
	 * The value of a property entry by name.
	 *
	 * @param array<string, mixed> $case The case fields.
	 * @param string               $name The property name.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function entries(array $case, string $name): array {
		return array_values(array_filter($case['properties'], static fn (array $e): bool => ($e['name'] ?? null) === $name));
	}//end entries()

	/**
	 * A story's sections and checklist become case properties, its labels case tags.
	 *
	 * @return void
	 */
	public function testStoryStructureLandsOnTheCase(): void {
		$stored = ['tags' => ['publicatie:klaar', 'old-label'], 'properties' => [['name' => 'labels', 'value' => '["old-label"]']]];
		$item   = ['case' => self::mergedCase(['story', 'points:3'], self::BODY), 'stored' => $stored, 'settings' => $this->settings()];
		$case   = $this->engine->executeMapping(self::mapping('github-story-to-case'), $item);

		$this->assertSame(['publicatie:klaar', 'story', 'points:3'], $case['tags']);
		$this->assertSame(self::BODY, $case['description']);
		$this->assertSame('A story', $case['title']);
		$this->assertSame('own value', self::entries($case, 'eigen')[0]['value']);
		$this->assertStringContainsString('**Scenario: It works**', self::entries($case, 'acceptatiecriteria')[0]['value']);
		$this->assertSame('- [x] CI green', self::entries($case, 'definitionOfDone')[0]['value']);
		$this->assertSame('`openspec/changes/example/`', self::entries($case, 'specificatie')[0]['value']);
		$this->assertSame([], self::entries($case, 'Notes'));

		$tasks = self::entries($case, 'taken');
		$this->assertCount(1, $tasks);
		$this->assertSame('d-tasks', $tasks[0]['propertyDefinition']);
		$this->assertSame(
			[['text' => 'Write the spec', 'done' => false], ['text' => 'Build the mapping', 'done' => true]],
			json_decode($tasks[0]['value'], true)
		);
	}//end testStoryStructureLandsOnTheCase()

	/**
	 * An issue without the story label passes through unchanged.
	 *
	 * @return void
	 */
	public function testOtherIssuePassesThrough(): void {
		$merged = self::mergedCase(['bug'], self::BODY);
		$stored = ['tags' => ['publicatie:klaar'], 'properties' => []];
		$case   = $this->engine->executeMapping(self::mapping('github-story-to-case'), ['case' => $merged, 'stored' => $stored, 'settings' => $this->settings()]);

		$this->assertSame(['publicatie:klaar'], $case['tags']);
		$this->assertEquals($merged['properties'], $case['properties']);
		$this->assertNull($case['parentCase']);

		$stored['parentCase'] = 'kept-parent';
		$case = $this->engine->executeMapping(self::mapping('github-story-to-case'), ['case' => $merged, 'stored' => $stored, 'settings' => $this->settings()]);
		$this->assertSame('kept-parent', $case['parentCase']);
	}//end testOtherIssuePassesThrough()

	/**
	 * A new story case without a stored case still gets its labels as tags.
	 *
	 * @return void
	 */
	public function testNewStoryCase(): void {
		$case = $this->engine->executeMapping(self::mapping('github-story-to-case'), ['case' => self::mergedCase(['Story'], "Text only."), 'stored' => null, 'settings' => $this->settings()]);

		$this->assertSame(['Story'], $case['tags']);
		$this->assertSame('[]', self::entries($case, 'taken')[0]['value']);
	}//end testNewStoryCase()

	/**
	 * A story's parent issue resolves to a reference, and its case becomes the parent case.
	 *
	 * @return void
	 */
	public function testEpicIsTheParentCase(): void {
		$settings = $this->settings();
		$facts    = $this->engine->executeMapping(
			self::mapping('github-issue-facts'),
			['issue' => ['number' => 7, 'repository_url' => 'https://api.github.com/repos/Example-Org/Example-Repo', 'parent_issue_url' => 'https://api.github.com/repos/Example-Org/Example-Repo/issues/3'], 'settings' => $settings]
		);
		$this->assertSame('github:example-org/example-repo#3', $facts['parentReference']);
		$this->assertSame('github:example-org/example-repo#3', $facts['parentLookup']);

		$epic = ['uuid' => 'epic-case-uuid', 'externalReference' => 'github:example-org/example-repo#3'];
		$item = ['case' => self::mergedCase(['story'], 'Text.'), 'stored' => ['parentCase' => 'old'], 'facts' => $facts, 'parentList' => [$epic], 'settings' => $settings];
		$this->assertSame('epic-case-uuid', $this->engine->executeMapping(self::mapping('github-story-to-case'), $item)['parentCase']);

		$item['parentList'] = [['uuid' => 'other', 'externalReference' => 'github:example-org/example-repo#9']];
		$this->assertSame('old', $this->engine->executeMapping(self::mapping('github-story-to-case'), $item)['parentCase']);

		$item['stored'] = null;
		$this->assertNull($this->engine->executeMapping(self::mapping('github-story-to-case'), $item)['parentCase']);
	}//end testEpicIsTheParentCase()

	/**
	 * An issue that is no sub-issue has no parent reference.
	 *
	 * @return void
	 */
	public function testNoParentReference(): void {
		$facts = $this->engine->executeMapping(
			self::mapping('github-issue-facts'),
			['issue' => ['number' => 7, 'repository_url' => 'https://api.github.com/repos/example-org/example-repo'], 'settings' => $this->settings()]
		);

		$this->assertSame('', ($facts['parentReference'] ?? ''));
		$this->assertSame('github:no-parent', $facts['parentLookup']);
	}//end testNoParentReference()

	/**
	 * A tick made on the case's task list is written into the issue body's checklist.
	 *
	 * @return void
	 */
	public function testTickOnTheCaseReachesTheBody(): void {
		$taken = '[{"text":"Write the spec","done":true},{"text":"Build the mapping","done":false}]';
		$case  = ['description' => self::BODY, 'properties' => [['name' => 'taken', 'value' => $taken]]];
		$out   = $this->engine->executeMapping(self::mapping('github-case-changes'), ['case' => $case, 'changedFields' => ['properties'], 'settings' => $this->settings()]);

		$expected = str_replace(["- [ ] Write the spec\r", "- [X] Build the mapping\r"], ["- [x] Write the spec\r", "- [ ] Build the mapping\r"], self::BODY);
		$this->assertNotSame(self::BODY, $expected);
		$this->assertSame($expected, $out['changed']['description']);
	}//end testTickOnTheCaseReachesTheBody()

	/**
	 * A property change that leaves the ticks as they are carries no description.
	 *
	 * @return void
	 */
	public function testUnchangedTicksCarryNoBody(): void {
		$taken = '[{"text":"Write the spec","done":false},{"text":"Build the mapping","done":true}]';
		$case  = ['description' => self::BODY, 'properties' => [['name' => 'taken', 'value' => $taken]]];
		$out   = $this->engine->executeMapping(self::mapping('github-case-changes'), ['case' => $case, 'changedFields' => ['properties'], 'settings' => $this->settings()]);

		$this->assertArrayNotHasKey('description', $out['changed']);
	}//end testUnchangedTicksCarryNoBody()

	/**
	 * While the body is the stored one, the case's own task list is kept on the next inbound run.
	 *
	 * @return void
	 */
	public function testCaseTicksSurviveAnUnchangedBody(): void {
		$own    = '[{"text":"Write the spec","done":true},{"text":"Build the mapping","done":true}]';
		$stored = ['description' => self::BODY, 'tags' => [], 'properties' => [['name' => 'taken', 'value' => $own]]];
		$case   = $this->engine->executeMapping(self::mapping('github-story-to-case'), ['case' => self::mergedCase(['story'], self::BODY), 'stored' => $stored, 'settings' => $this->settings()]);

		$this->assertSame($own, self::entries($case, 'taken')[0]['value']);
	}//end testCaseTicksSurviveAnUnchangedBody()
}//end class

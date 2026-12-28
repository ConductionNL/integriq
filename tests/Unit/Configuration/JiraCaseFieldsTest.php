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
 * A Jira issue's priority, confidentiality, custom fields, links, watchers and type land in dossiq's own case fields.
 *
 * Runs the package's mappings through OpenRegister's real mapping engine.
 *
 * @spec openspec/changes/jira-case-assignee/specs/jira-tempo-sync/spec.md
 */
final class JiraCaseFieldsTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/atlassian-jira-tempo';

	private const CASE_TYPE = '11111111-2222-5333-8444-555555555555';

	private const BUG_TYPE = '22222222-2222-5333-8444-555555555555';

	private const EPIC_TYPE = '33333333-2222-5333-8444-555555555555';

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
		$this->engine = OpenRegisterMappingEngine::mappingService(
			test: $this,
			accounts: ['kees' => 'kees', 'mila@example.test' => 'mila', 'Piet Pieters' => 'piet']
		);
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
	 * A package mapping run over an input.
	 *
	 * @param string               $slug  The mapping slug.
	 * @param array<string, mixed> $input The input.
	 *
	 * @return array<string, mixed>
	 */
	private function mapped(string $slug, array $input): array {
		return $this->engine->executeMapping(mapping: self::packageFile(path: 'mappings/' . $slug . '.json'), input: $input);
	}//end mapped()

	/**
	 * The package's default settings, in single mode with a case type.
	 *
	 * @return array<string, mixed>
	 */
	private function settings(): array {
		$settings = $this->engine->executeMapping(mapping: self::packageFile(path: 'mappings/jira-tempo-settings.json'), input: ['trigger' => true]);
		$settings['caseType'] = self::CASE_TYPE;
		$settings['userMap']  = ['acc-kees' => 'kees'];

		return $settings;
	}//end settings()

	/**
	 * A synthetic issue, with fields merged over the defaults.
	 *
	 * @param array<string, mixed> $fields The fields to set.
	 *
	 * @return array<string, mixed>
	 */
	private static function issue(array $fields = []): array {
		return [
			'id'     => '10042',
			'key'    => 'GO-42',
			'fields' => array_merge(
				[
					'summary'   => 'Synthetic issue',
					'issuetype' => ['name' => 'Task'],
					'status'    => ['name' => 'In Progress', 'statusCategory' => ['key' => 'indeterminate']],
				],
				$fields
			),
		];
	}//end issue()

	/**
	 * The case an issue maps to, with its facts.
	 *
	 * @param array<string, mixed>      $issue    The issue.
	 * @param array<string, mixed>|null $settings The settings, or the defaults.
	 *
	 * @return array{facts: array<string, mixed>, case: array<string, mixed>}
	 */
	private function map(array $issue, ?array $settings = null): array {
		$item          = ['issue' => $issue, 'settings' => ($settings ?? $this->settings()), 'categories' => []];
		$item['facts'] = $this->engine->executeMapping(mapping: self::packageFile(path: 'mappings/jira-issue-facts.json'), input: $item);

		return ['facts' => $item['facts'], 'case' => $this->mapped(slug: 'jira-issue-to-case', input: $item)];
	}//end map()

	/**
	 * A case's properties by name.
	 *
	 * @param array<string, mixed> $case The case.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function properties(array $case): array {
		return array_column($case['properties'], null, 'name');
	}//end properties()

	/**
	 * Jira priorities with the dossiq priority, impact and urgency they land in.
	 *
	 * @return array<string, array{?string, string, string, string}>
	 */
	public static function priorities(): array {
		return [
			'highest is urgent' => ['Highest', 'urgent', 'high', 'high'],
			'high is high'      => ['High', 'high', 'high', 'medium'],
			'medium is normal'  => ['Medium', 'normal', 'medium', 'medium'],
			'low is low'        => ['Low', 'low', 'medium', 'low'],
			'none is normal'    => [null, 'normal', 'medium', 'medium'],
		];
	}//end priorities()

	/**
	 * The Jira priority is the case's priority, through the impact and urgency dossiq derives it from.
	 *
	 * @param string|null $jira     The Jira priority name.
	 * @param string      $priority The case priority.
	 * @param string      $impact   The case impact.
	 * @param string      $urgency  The case urgency.
	 *
	 * @return void
	 */
	#[DataProvider('priorities')]
	public function testThePriorityLandsInThePriorityField(?string $jira, string $priority, string $impact, string $urgency): void {
		$field = null;
		if ($jira !== null) {
			$field = ['name' => $jira];
		}

		$case = $this->map(issue: self::issue(fields: ['priority' => $field]))['case'];

		$this->assertSame(expected: [$priority, $impact, $urgency], actual: [$case['priority'], $case['impact'], $case['urgency']]);
		$this->assertArrayNotHasKey(key: 'prioriteit', array: self::properties(case: $case));
	}//end testThePriorityLandsInThePriorityField()

	/**
	 * The impact and urgency pairs derive the intended priority under dossiq's default matrix.
	 *
	 * The matrix is dossiq's `CasePriorityService::DEFAULT_MATRIX`, keyed impact then urgency.
	 *
	 * @return void
	 */
	public function testThePairsDeriveThePriorityUnderTheDefaultMatrix(): void {
		$matrix = [
			'high'   => ['low' => 'normal', 'medium' => 'high', 'high' => 'urgent'],
			'medium' => ['low' => 'low', 'medium' => 'normal', 'high' => 'high'],
			'low'    => ['low' => 'low', 'medium' => 'low', 'high' => 'normal'],
		];
		foreach ($this->settings()['priorityPairs'] as $priority => $pair) {
			$this->assertSame(expected: $priority, actual: $matrix[$pair['impact']][$pair['urgency']]);
		}
	}//end testThePairsDeriveThePriorityUnderTheDefaultMatrix()

	/**
	 * In single mode the acceptance criteria, first response and board meeting are written, not dropped.
	 *
	 * Estimate and t-shirt size stay split-only.
	 *
	 * @return void
	 */
	public function testSingleModeKeepsTheCustomFields(): void {
		$settings           = $this->settings();
		$settings['fields'] = array_merge(
			$settings['fields'],
			[
				'acceptance'    => ['customfield_1'],
				'estimate'      => ['customfield_2'],
				'tshirt'        => 'customfield_3',
				'firstResponse' => 'customfield_4',
				'boardMeeting'  => 'customfield_5',
			]
		);
		$issue              = self::issue(fields: [
			'customfield_1' => 'Works on Friday',
			'customfield_2' => 3,
			'customfield_3' => ['value' => 'M'],
			'customfield_4' => '2024-02-01T09:30:00.000+0100',
			'customfield_5' => '2024-03-04',
		]);

		$props = self::properties(case: $this->map(issue: $issue, settings: $settings)['case']);

		$this->assertSame(expected: 'Works on Friday', actual: $props['acceptatiecriteria']['value']);
		$this->assertSame(expected: '2024-02-01', actual: $props['eersteReactie']['value']);
		$this->assertSame(expected: '2024-03-04', actual: $props['vergaderdatum']['value']);
		$this->assertArrayNotHasKey(key: 'schatting', array: $props);
		$this->assertArrayNotHasKey(key: 'tshirt', array: $props);
	}//end testSingleModeKeepsTheCustomFields()

	/**
	 * In single mode a property whose name has a definition carries its id; others stay name-only.
	 *
	 * @return void
	 */
	public function testSingleModeWritesThePropertyDefinitions(): void {
		$settings                        = $this->settings();
		$settings['propertyDefinitions'] = ['type' => '160367e8-8a4d-5c19-ae08-9053aba079d3', 'issueUrl' => 'aaaaaaaa-8a4d-5c19-ae08-9053aba079d3', 'trackerStatus' => 'bbbbbbbb-8a4d-5c19-ae08-9053aba079d3'];
		$settings['site']                = 'https://example.atlassian.net';

		$props = self::properties(case: $this->map(issue: self::issue(), settings: $settings)['case']);

		$this->assertSame(
			expected: ['propertyDefinition' => '160367e8-8a4d-5c19-ae08-9053aba079d3', 'name' => 'type', 'value' => 'taak'],
			actual: $props['type']
		);
		$this->assertSame(expected: 'bbbbbbbb-8a4d-5c19-ae08-9053aba079d3', actual: $props['trackerStatus']['propertyDefinition']);
		$this->assertArrayNotHasKey(key: 'issueUrl', array: $props, message: 'the browse address lives on the contract');
		$this->assertArrayNotHasKey(key: 'externeSleutel', array: $props, message: 'the issue key lives on the contract');
	}//end testSingleModeWritesThePropertyDefinitions()

	/**
	 * Issue types route to their case type; a routed case carries no `type` property, an unrouted one keeps it.
	 *
	 * @return void
	 */
	public function testTheIssueTypeSelectsTheCaseType(): void {
		$settings                  = $this->settings();
		$settings['typeCaseTypes'] = ['bug' => self::BUG_TYPE, 'epic' => self::EPIC_TYPE];

		$bug = $this->map(issue: self::issue(fields: ['issuetype' => ['name' => 'Bug']]), settings: $settings)['case'];
		$this->assertSame(expected: self::BUG_TYPE, actual: $bug['caseType']);
		$this->assertArrayNotHasKey(key: 'type', array: self::properties(case: $bug));

		$epic = $this->map(issue: self::issue(fields: ['issuetype' => ['name' => 'Epic', 'hierarchyLevel' => 1]]), settings: $settings)['case'];
		$this->assertSame(expected: self::EPIC_TYPE, actual: $epic['caseType'], message: 'an epic routes on its own key, not on wens');

		$task = $this->map(issue: self::issue(), settings: $settings)['case'];
		$this->assertSame(expected: self::CASE_TYPE, actual: $task['caseType']);
		$this->assertSame(expected: 'taak', actual: self::properties(case: $task)['type']['value']);
	}//end testTheIssueTypeSelectsTheCaseType()

	/**
	 * With definitions per case type, each property carries the definition of the case type its issue routes to.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-property-definitions-per-case-type/specs/jira-tempo-sync/spec.md
	 */
	public function testDefinitionsPerCaseTypeFollowTheRoutedCaseType(): void {
		$settings                        = $this->settings();
		$settings['site']                = 'https://example.atlassian.net';
		$settings['typeCaseTypes']       = ['bug' => self::BUG_TYPE];
		$settings['propertyDefinitions'] = [
			self::BUG_TYPE  => ['trackerStatus' => 'bbbbbbbb-0000-5000-8000-000000000001', 'component' => 'bbbbbbbb-0000-5000-8000-000000000002'],
			self::CASE_TYPE => ['trackerStatus' => 'cccccccc-0000-5000-8000-000000000001', 'type' => 'cccccccc-0000-5000-8000-000000000003'],
		];
		$fields = ['components' => [['name' => 'API']]];

		$bug = self::properties(case: $this->map(issue: self::issue(fields: $fields + ['issuetype' => ['name' => 'Bug']]), settings: $settings)['case']);
		$this->assertSame(expected: 'bbbbbbbb-0000-5000-8000-000000000001', actual: $bug['trackerStatus']['propertyDefinition']);
		$this->assertSame(expected: 'bbbbbbbb-0000-5000-8000-000000000002', actual: $bug['component']['propertyDefinition']);

		$task = self::properties(case: $this->map(issue: self::issue(fields: $fields), settings: $settings)['case']);
		$this->assertSame(expected: 'cccccccc-0000-5000-8000-000000000001', actual: $task['trackerStatus']['propertyDefinition'], message: 'the default case type has its own definitions');
		$this->assertSame(expected: 'cccccccc-0000-5000-8000-000000000003', actual: $task['type']['propertyDefinition']);
		$this->assertSame(expected: ['name' => 'component', 'value' => 'API'], actual: $task['component'], message: 'a name the type does not define stays name-only');
	}//end testDefinitionsPerCaseTypeFollowTheRoutedCaseType()

	/**
	 * A flat name => uuid map still types the properties of every case type.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-property-definitions-per-case-type/specs/jira-tempo-sync/spec.md
	 */
	public function testAFlatDefinitionMapStillWorksForARoutedType(): void {
		$settings                        = $this->settings();
		$settings['typeCaseTypes']       = ['bug' => self::BUG_TYPE];
		$settings['propertyDefinitions'] = ['trackerStatus' => 'dddddddd-0000-5000-8000-000000000001'];

		$bug = self::properties(case: $this->map(issue: self::issue(fields: ['issuetype' => ['name' => 'Bug']]), settings: $settings)['case']);
		$this->assertSame(expected: 'dddddddd-0000-5000-8000-000000000001', actual: $bug['trackerStatus']['propertyDefinition']);
	}//end testAFlatDefinitionMapStillWorksForARoutedType()

	/**
	 * Jira component names map onto the component choice list; an unknown name is `components.unknown`, an empty map passes the name.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-property-definitions-per-case-type/specs/jira-tempo-sync/spec.md
	 */
	public function testTheComponentMapsOntoTheChoiceList(): void {
		$settings               = $this->settings();
		$settings['components'] = ['values' => ['backend' => 'openregister', 'portaal' => 'portaliq'], 'unknown' => 'overig'];

		$mapped = self::properties(case: $this->map(issue: self::issue(fields: ['components' => [['name' => 'Backend']]]), settings: $settings)['case']);
		$this->assertSame(expected: 'openregister', actual: $mapped['component']['value'], message: 'the name matches in lower case');

		$unknown = self::properties(case: $this->map(issue: self::issue(fields: ['components' => [['name' => 'Facturatie']]]), settings: $settings)['case']);
		$this->assertSame(expected: 'overig', actual: $unknown['component']['value']);

		$none = self::properties(case: $this->map(issue: self::issue(), settings: $settings)['case']);
		$this->assertArrayNotHasKey(key: 'component', array: $none, message: 'an issue without a component writes none');

		$plain = self::properties(case: $this->map(issue: self::issue(fields: ['components' => [['name' => 'Facturatie']]]))['case']);
		$this->assertSame(expected: 'Facturatie', actual: $plain['component']['value'], message: 'without a map the Jira name passes through');
	}//end testTheComponentMapsOntoTheChoiceList()

	/**
	 * A restricted issue's case is confidential; an issue not known to be unrestricted is too.
	 *
	 * @return void
	 */
	public function testARestrictedIssueIsConfidential(): void {
		$restricted = self::issue(fields: ['issuerestriction' => ['issuerestrictions' => ['projectrole' => [['id' => 10002]]]]]);

		$this->assertSame(expected: 'vertrouwelijk', actual: $this->map(issue: $restricted)['case']['confidentiality']);
		$this->assertSame(expected: 'intern', actual: $this->map(issue: self::issue())['case']['confidentiality']);

		$facts = ['restricted' => null, 'route' => ['issue', null], 'key' => 'GO-42'];
		$case  = $this->mapped(slug: 'jira-issue-to-case', input: ['issue' => self::issue(), 'settings' => $this->settings(), 'facts' => $facts]);
		$this->assertSame(expected: 'vertrouwelijk', actual: $case['confidentiality'], message: 'fails closed');
	}//end testARestrictedIssueIsConfidential()

	/**
	 * The upsert imports a restricted issue instead of filtering it out, and writes no reporter role for it.
	 *
	 * @return void
	 */
	public function testARestrictedIssueIsImportedWithoutAReporterRole(): void {
		$flow = self::packageFile(path: 'flows/jira-issue-upsert.json');
		$filters = array_filter($flow['nodes'], static fn (array $node): bool => $node['type'] === 'openregister.filter');
		$edges   = array_map(static fn (array $edge): string => $edge['from'] . '>' . $edge['to'], $flow['edges']);
		$this->assertSame(expected: [], actual: array_values($filters));
		$this->assertContains(needle: 'facts>contract', haystack: $edges);

		$item = [
			'issue'    => self::issue(),
			'settings' => array_merge($this->settings(), ['initiatorRoleTypes' => [self::CASE_TYPE => 'ba85f617-e696-5f65-b6ce-b55f801032d6']]),
			'facts'    => ['restricted' => true, 'melder' => 'kees', 'melderName' => 'Kees', 'caseUuid' => 'c'],
			'case'     => ['caseType' => self::CASE_TYPE],
		];
		$this->assertTrue(condition: $this->mapped(slug: 'jira-issue-to-initiator', input: $item)['skip']);
	}//end testARestrictedIssueIsImportedWithoutAReporterRole()

	/**
	 * Duplicate and Cloners links are related cases with their nature; blocks stays blocking, relates stays associated.
	 *
	 * @return void
	 */
	public function testLinksKeepTheirType(): void {
		$uuid  = fn (string $id): string => $this->mapped(slug: 'jira-case-relation-candidates', input: ['issue' => ['id' => $id]])['caseUuid'];
		$links = [
			['type' => ['name' => 'Duplicate', 'inward' => 'is duplicated by', 'outward' => 'duplicates'], 'outwardIssue' => ['id' => '2']],
			['type' => ['name' => 'Cloners', 'inward' => 'is cloned by', 'outward' => 'clones'], 'inwardIssue' => ['id' => '3']],
			['type' => ['name' => 'Blocks', 'inward' => 'is blocked by', 'outward' => 'blocks'], 'inwardIssue' => ['id' => '4']],
			['type' => ['name' => 'Relates', 'inward' => 'relates to', 'outward' => 'relates to'], 'outwardIssue' => ['id' => '5']],
		];
		$input = [
			'issue'    => ['id' => '1', 'fields' => ['issuelinks' => $links]],
			'rel'      => ['caseUuid' => $uuid('1')],
			'existing' => [$uuid('1'), $uuid('2'), $uuid('3'), $uuid('4'), $uuid('5')],
			'settings' => $this->settings(),
		];

		$out = $this->mapped(slug: 'jira-case-relations', input: $input);

		$related = array_column(json_decode($out['relatedCases'], true, 512, JSON_THROW_ON_ERROR), null, 'caseId');
		$this->assertSame(expected: ['caseId' => $uuid('2'), 'aardRelatie' => 'onderwerp', 'toelichting' => 'duplicates'], actual: $related[$uuid('2')]);
		$this->assertSame(expected: ['caseId' => $uuid('3'), 'aardRelatie' => 'vervolg', 'toelichting' => 'is cloned by'], actual: $related[$uuid('3')]);
		$this->assertCount(expectedCount: 2, haystack: $related);
		$this->assertSame(expected: [$uuid('4')], actual: $out['blockingCases']);
		$this->assertSame(expected: [$uuid('5')], actual: $out['associatedCases']);

		$input['issue']['fields']['issuelinks'] = [$links[3]];
		$this->assertArrayNotHasKey(
			key: 'relatedCases',
			array: $this->mapped(slug: 'jira-case-relations', input: $input),
			message: 'without such a link the stored related cases stay'
		);
	}//end testLinksKeepTheirType()

	/**
	 * A watcher follows through `resolveUser`: the user map, then e-mail, then display name; an unknown one follows nothing.
	 *
	 * @return void
	 */
	public function testWatchersResolveThroughResolveUser(): void {
		$watchers = ['watchers' => [
			['accountId' => 'acc-kees'],
			['accountId' => 'acc-mila', 'emailAddress' => 'mila@example.test'],
			['accountId' => 'acc-piet', 'displayName' => 'Piet Pieters'],
			['accountId' => 'acc-x', 'displayName' => 'Nobody Here'],
			['accountId' => 'acc-kees'],
		]];

		$out = $this->mapped(slug: 'jira-watchers-to-followers', input: ['watchers' => $watchers, 'settings' => $this->settings()]);

		$this->assertSame(expected: ['kees', 'mila', 'piet'], actual: $out['followers']);
	}//end testWatchersResolveThroughResolveUser()

	/**
	 * The case's tags no longer repeat the Jira status, resolution or component; the publication tag stays.
	 *
	 * @return void
	 */
	public function testTheTagsDropTheDuplicates(): void {
		$issue = self::issue(fields: ['labels' => ['urgent-klant'], 'components' => [['name' => 'API']], 'resolution' => ['name' => 'Done']]);

		$tags = $this->map(issue: $issue)['case']['tags'];

		$this->assertSame(expected: ['publicatie:nog-niet', 'urgent-klant'], actual: $tags);
		$this->assertSame(expected: 'API', actual: self::properties(case: $this->map(issue: $issue)['case'])['component']['value']);
	}//end testTheTagsDropTheDuplicates()
}//end class

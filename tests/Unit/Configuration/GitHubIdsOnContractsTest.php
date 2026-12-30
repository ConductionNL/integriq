<?php

/**
 * GitHub ids live on the issue's contract: inbound writes none on the case, outbound and the publish guard read the contract.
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
 * Runs the github-issues mappings through OpenRegister's real mapping engine over an in-memory contract store.
 *
 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-github-cases-hold-no-github-ids
 */
final class GitHubIdsOnContractsTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/github-issues';

	private const CASE_UUID = '0b5d6a1e-5c3f-4b1d-9a7e-000000000099';

	private const REFERENCE = 'github:example-org/example-repo#7';

	/**
	 * The contracts the store answers from.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $contracts = [];

	/**
	 * The engine.
	 *
	 * @var MappingService
	 */
	private MappingService $engine;

	/**
	 * Build the engine over an in-memory contract store that applies every filter.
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
				array_values(
					array_filter(
						$this->contracts,
						static fn (array $contract): bool => array_intersect_assoc($filters, $contract) === $filters
					)
				)
			)
		);
		$this->engine = OpenRegisterMappingEngine::mappingService(test: $this, synchronizationContractService: $store);
	}//end setUp()

	/**
	 * A package mapping run on an item.
	 *
	 * @param string               $slug The mapping slug.
	 * @param array<string, mixed> $item The item.
	 *
	 * @return array<string, mixed>
	 */
	private function map(string $slug, array $item): array {
		$mapping = json_decode((string)file_get_contents(self::PACKAGE . '/mappings/' . $slug . '.json'), true, 512, JSON_THROW_ON_ERROR);
		return $this->engine->executeMapping($mapping, $item);
	}//end map()

	/**
	 * A package flow, decoded.
	 *
	 * @param string $slug The flow slug.
	 *
	 * @return array<string, mixed>
	 */
	private static function flow(string $slug): array {
		return json_decode((string)file_get_contents(self::PACKAGE . '/flows/' . $slug . '.json'), true, 512, JSON_THROW_ON_ERROR);
	}//end flow()

	/**
	 * One node of a flow by id.
	 *
	 * @param array<string, mixed> $flow The flow.
	 * @param string               $id   The node id.
	 *
	 * @return array<string, mixed>
	 */
	private static function node(array $flow, string $id): array {
		foreach ($flow['nodes'] as $node) {
			if ($node['id'] === $id) {
				return $node;
			}
		}

		self::fail('No node ' . $id);
	}//end node()

	/**
	 * The package settings with one repository in scope.
	 *
	 * @return array<string, mixed>
	 */
	private function settings(): array {
		$settings                    = $this->map(slug: 'github-issues-settings', item: ['trigger' => true]);
		$settings['repositories']    = ['example-org/example-repo'];
		$settings['defaultCaseType'] = 'ct-1';
		return $settings;
	}//end settings()

	/**
	 * An inbound contract: the issue is the origin, the case the target.
	 *
	 * @param string $reference The issue reference.
	 * @param string $caseUuid  The case uuid.
	 *
	 * @return void
	 */
	private function inbound(string $reference, string $caseUuid): void {
		$this->contracts[] = ['synchronizationId' => 'github-issues', 'originId' => $reference, 'targetId' => $caseUuid, 'originKey' => 'example-org/example-repo#7'];
	}//end inbound()

	/**
	 * A publish contract: the case is the origin, the issue the target.
	 *
	 * @param string $caseUuid  The case uuid.
	 * @param string $reference The issue reference.
	 *
	 * @return void
	 */
	private function published(string $caseUuid, string $reference): void {
		$this->contracts[] = ['synchronizationId' => 'github-issues', 'originId' => $caseUuid, 'targetId' => $reference];
	}//end published()

	/**
	 * An issue of the repository in scope.
	 *
	 * @param array<string, mixed> $extra Fields over the defaults.
	 *
	 * @return array<string, mixed>
	 */
	private static function issue(array $extra = []): array {
		return $extra + [
			'number'         => 7,
			'title'          => 'Fix the login',
			'body'           => 'It breaks.',
			'state'          => 'open',
			'html_url'       => 'https://github.com/Example-Org/example-repo/issues/7',
			'repository_url' => 'https://api.github.com/repos/Example-Org/example-repo',
			'labels'         => [],
			'assignees'      => [],
		];
	}//end issue()

	/**
	 * An inbound case holds no GitHub reference, repository, number or address, and loses the ones it held.
	 *
	 * @return void
	 */
	public function testAnInboundCaseHoldsNoGitHubIds(): void {
		$stored = ['uuid' => self::CASE_UUID, 'properties' => [
			['name' => 'externeSleutel', 'value' => self::REFERENCE],
			['name' => 'issueNummer', 'value' => '7'],
			['name' => 'eigen', 'value' => 'own value'],
		]];
		$item          = ['issue' => self::issue(), 'stored' => $stored, 'settings' => $this->settings()];
		$item['facts'] = $this->map(slug: 'github-issue-facts', item: $item);
		$case          = $this->map(slug: 'github-issue-to-case', item: $item);

		$this->assertArrayNotHasKey('externalReference', $case);
		$names = array_column($case['properties'], 'name');
		foreach (['externeSleutel', 'repository', 'issueNummer', 'issueUrl'] as $moved) {
			$this->assertNotContains($moved, $names);
		}

		$this->assertContains('eigen', $names);
		$this->assertContains('trackerStatus', $names);
		$this->assertSame('Example-Org/example-repo#7', $item['facts']['key']);
		$this->assertSame('https://github.com/Example-Org/example-repo/issues/7', $item['facts']['url']);
	}//end testAnInboundCaseHoldsNoGitHubIds()

	/**
	 * The inbound flow finds the case through either contract and writes it by uuid; without one it looks up a uuid no case has.
	 *
	 * @return void
	 */
	public function testTheInboundFlowFindsTheCaseThroughItsContract(): void {
		$facts = fn (): array => $this->map(slug: 'github-issue-facts', item: ['issue' => self::issue(), 'settings' => $this->settings()]);

		$none = $facts()['caseLookup'];
		$this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $none);
		$this->assertNotSame(self::CASE_UUID, $none);

		$this->published(caseUuid: self::CASE_UUID, reference: self::REFERENCE);
		$this->assertSame(self::CASE_UUID, $facts()['caseLookup'], 'a case published from dossiq is found');

		$this->contracts = [];
		$this->inbound(reference: self::REFERENCE, caseUuid: self::CASE_UUID);
		$this->assertSame(self::CASE_UUID, $facts()['caseLookup']);

		$flow = self::flow('github-issue-inbound');
		$this->assertSame(['id' => '{{facts.caseLookup}}'], self::node($flow, 'linked-read')['config']['filters']);
		$this->assertSame([['property' => '@self.uuid', 'value' => '{{storedUuid}}']], self::node($flow, 'write')['config']['match']);
		$this->assertSame('facts.key', self::node($flow, 'commit')['config']['originKeyPosition']);
	}//end testTheInboundFlowFindsTheCaseThroughItsContract()

	/**
	 * A story's parent case is the case its parent issue's contract links.
	 *
	 * @return void
	 */
	public function testAStoryFindsItsParentThroughTheContract(): void {
		$this->inbound(reference: 'github:example-org/example-repo#3', caseUuid: 'epic-case-uuid');
		$item          = ['issue' => self::issue(['parent_issue_url' => 'https://api.github.com/repos/Example-Org/example-repo/issues/3']), 'settings' => $this->settings()];
		$item['facts'] = $this->map(slug: 'github-issue-facts', item: $item);
		$this->assertSame('epic-case-uuid', $item['facts']['parentUuid']);

		$item['case']       = ['tags' => ['story'], 'properties' => [], 'description' => ''];
		$item['parentList'] = [];
		$this->assertSame('epic-case-uuid', $this->map(slug: 'github-story-to-case', item: $item)['parentCase']);
	}//end testAStoryFindsItsParentThroughTheContract()

	/**
	 * The patch and the comment find their issue on the contract, inbound or published; a case written before the move works from its field.
	 *
	 * @return void
	 */
	public function testOutboundFindsTheIssueOnTheContract(): void {
		$target = ['repository' => 'example-org/example-repo', 'number' => 7, 'reference' => self::REFERENCE];
		$patch  = fn (array $case): ?array => $this->map(
			slug: 'case-to-github-issue-patch',
			item: ['changed' => ['title' => 'New'], 'case' => $case, 'settings' => $this->settings()]
		)['target'];
		$comment = fn (array $case): ?array => $this->map(
			slug: 'note-to-github-comment',
			item: ['note' => ['message' => 'hello'], 'case' => $case, 'settings' => $this->settings()]
		)['target'];

		$this->assertNull($patch(['uuid' => self::CASE_UUID]));
		$this->assertSame($target, $patch(['uuid' => self::CASE_UUID, 'externalReference' => self::REFERENCE]), 'the old field until migrated');

		$this->inbound(reference: self::REFERENCE, caseUuid: self::CASE_UUID);
		$this->assertSame($target, $patch(['uuid' => self::CASE_UUID]));
		$this->assertSame($target, $comment(['uuid' => self::CASE_UUID]));
		$this->assertSame($target, $patch(['uuid' => self::CASE_UUID, 'externalReference' => 'github:example-org/example-repo#99']), 'the contract wins');

		$this->contracts = [];
		$this->published(caseUuid: self::CASE_UUID, reference: self::REFERENCE);
		$this->assertSame($target, $patch(['uuid' => self::CASE_UUID]), 'a published case');

		$this->assertSame('out.target.reference', self::node(self::flow('github-case-outbound'), 'contract')['config']['idPosition']);
		$this->assertSame('comment.target.reference', self::node(self::flow('github-note-outbound'), 'contract')['config']['idPosition']);
		$labels = self::node(self::flow('github-case-outbound'), 'labels-write')['config'];
		$this->assertSame([['property' => '@self.uuid', 'value' => '{{case.uuid}}']], $labels['match']);
	}//end testOutboundFindsTheIssueOnTheContract()

	/**
	 * A case the contract already links to an issue is not published again, and a publish writes no GitHub id on the case.
	 *
	 * @return void
	 */
	public function testPublishReadsAndLeavesTheContract(): void {
		$settings = $this->settings();
		$case     = ['uuid' => self::CASE_UUID, 'title' => 'T', 'tags' => [], 'properties' => [
			['name' => 'publishTarget', 'value' => 'example-org/example-repo'],
			['name' => 'publicatieStatus', 'value' => $settings['publication']['ready']],
		]];
		$skip = fn (): string => $this->map(slug: 'case-to-github-issue', item: ['case' => $case, 'notes' => [], 'settings' => $settings])['skipReason'];

		$this->assertSame('', $skip());
		$this->inbound(reference: self::REFERENCE, caseUuid: self::CASE_UUID);
		$this->assertSame('already linked', $skip());

		$outcome = ['outcome' => 'published', 'reference' => self::REFERENCE, 'repository' => 'example-org/example-repo', 'number' => 7, 'url' => 'https://github.com/example-org/example-repo/issues/7'];
		$fields  = $this->map(slug: 'github-publish-outcome', item: ['case' => $case, 'outcome' => $outcome, 'settings' => $settings]);
		$this->assertArrayNotHasKey('externalReference', $fields);
		$names = array_column($fields['properties'], 'name');
		foreach (['repository', 'issueNummer', 'issueUrl'] as $moved) {
			$this->assertNotContains($moved, $names);
		}

		$commit = self::node(self::flow('github-case-publish'), 'commit')['config'];
		$this->assertSame('outcome.reference', $commit['targetIdPosition'], 'the published case is the origin of its contract');
	}//end testPublishReadsAndLeavesTheContract()
}//end class

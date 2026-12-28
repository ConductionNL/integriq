<?php

/**
 * Unit tests for SynchronizationFlowGenerator (flow-native-synchronization 3.1).
 *
 * The assertion that makes the generator trustworthy is not the shape of the
 * document — a golden file would pin that and still ship a config key a node
 * rejects. It is {@see testGeneratedConfigPassesEveryNodesOwnValidateConfig()}:
 * the five page-level nodes are CONSTRUCTED and handed the config the generator
 * produced for them, so a key that drifts out of a node's vocabulary fails here
 * rather than at flow-save time on someone's instance.
 *
 * The rest of the file is the refusal surface. A migration that quietly drops a
 * rule is worse than one that refuses, so every refusal branch has a test that
 * shows it CAN fire — and the happy-path fixture proves the same inputs without
 * that feature do NOT fire it.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Exception\SynchronizationNotMigratableException;
use OCA\Integriq\Flow\ApplyMappingNode;
use OCA\Integriq\Flow\ContractCommitNode;
use OCA\Integriq\Flow\ContractMatchNode;
use OCA\Integriq\Flow\ContractSweepNode;
use OCA\Integriq\Flow\FetchFileNode;
use OCA\Integriq\Flow\FlowOwner;
use OCA\Integriq\Flow\SourcePaginateNode;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\SynchronizationActionRules;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Service\SynchronizationFlowGenerator;
use OCA\Integriq\Service\SynchronizationSemanticRefusals;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Tests\Support\FunctionShadow;
use OCA\OpenRegister\Db\Mapping as OrMapping;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests for the Synchronization → flow migration generator.
 */
class SynchronizationFlowGeneratorTest extends TestCase {

	/**
	 * The synchronization reader double.
	 *
	 * @var SynchronizationService&MockObject
	 */
	private $synchronizationService;

	/**
	 * The mapping reader double.
	 *
	 * @var MappingService&MockObject
	 */
	private $mappingService;

	/**
	 * Translations, rendered so message assertions read the real sentence.
	 *
	 * @var IL10N&MockObject
	 */
	private $l10n;

	/**
	 * The generator under test.
	 *
	 * @var SynchronizationFlowGenerator
	 */
	private SynchronizationFlowGenerator $generator;

	/**
	 * Build the generator over doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->synchronizationService = $this->createMock(SynchronizationService::class);
		$this->mappingService = $this->createMock(MappingService::class);
		$this->l10n = $this->translations();

		$this->mappingService->method('getMapping')->willReturnCallback(
			fn (): OrMapping => $this->mappingDouble()
		);

		$this->generator = new SynchronizationFlowGenerator(
			synchronizationService: $this->synchronizationService,
			mappingService: $this->mappingService,
			l10n: $this->l10n,
			// The REAL collaborator, not a double: these tests assert the refusal
			// sentences themselves, and a stub would only test the stub. It
			// fronts the semantic refusals, which are real for the same reason.
			actionRules: new SynchronizationActionRules(
				synchronizations: $this->synchronizationService,
				l10n: $this->l10n,
				semantic: new SynchronizationSemanticRefusals(l10n: $this->l10n)
			)
		);

	}//end setUp()

	/**
	 * A translation double that renders its parameters.
	 *
	 * @return IL10N&MockObject The translations double.
	 */
	private function translations() {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static function (string $text, $parameters = []): string {
				if (is_array($parameters) === false || $parameters === []) {
					return $text;
				}

				return vsprintf($text, $parameters);
			}
		);

		return $l10n;
	}//end translations()

	/**
	 * A mapping whose output keys become the written fields.
	 *
	 * @param array $overrides Values replacing the default mapping record.
	 *
	 * @return OrMapping The hydrated mapping.
	 */
	private function mappingDouble(array $overrides = []): OrMapping {
		$mapping = new OrMapping();
		$mapping->hydrate(
			array_merge(
				[
					'name' => 'tender mapping',
					'mapping' => [
						'title' => '{{ title }}',
						'summary' => '{{ description }}',
						// A dotted key builds a nested value under `publication`,
						// so `publication` is the property that gets written.
						'publication.date' => '{{ published }}',
						'publication.source' => '{{ origin }}',
						'draft' => '{{ draft }}',
						// An empty key is not a property and is skipped.
						'' => '{{ nothing }}',
					],
					// A bare key removes the property; a dotted one removes only a
					// sub-key, so `publication` survives it.
					'unset' => ['draft', 'publication.source'],
					'passThrough' => false,
				],
				$overrides
			)
		);

		return $mapping;
	}//end mappingDouble()

	/**
	 * A synchronization the decomposed flow can express.
	 *
	 * @param array $overrides Values replacing the migratable defaults.
	 *
	 * @return array The synchronization record.
	 */
	private function synchronization(array $overrides = []): array {
		return array_merge(
			[
				'uuid' => 'e5f2b0d0-0000-4000-8000-000000000001',
				'name' => 'TenderNed datasets',
				'sourceType' => 'api',
				'sourceTargetMapping' => 'tenderned-to-tender',
				'sourceConfig' => ['idPosition' => 'publicatieId'],
				'targetType' => 'register/schema',
				'targetId' => 'spectr/tender',
				'syncMode' => 'full',
			],
			$overrides
		);

	}//end synchronization()

	/**
	 * The generated node whose id is asked for.
	 *
	 * @param array $flow The flow document.
	 * @param string $id The node id.
	 *
	 * @return array The node.
	 */
	private function node(array $flow, string $id): array {
		foreach ($flow['nodes'] as $node) {
			if ($node['id'] === $id) {
				return $node;
			}
		}

		$this->fail(sprintf('The generated flow has no node "%s".', $id));

	}//end node()

	/**
	 * A generated flow is disabled, manual, named and traceable to its source.
	 *
	 * @return void
	 */
	public function testGeneratedFlowIsDisabledNamedAndTraceable(): void {
		$flow = $this->generator->generateFrom(synchronization: $this->synchronization());

		$this->assertFalse($flow['enabled'], 'A generated flow is never enabled.');
		$this->assertSame('manual', $flow['trigger']);
		$this->assertStringContainsString('TenderNed datasets', $flow['name']);
		$this->assertStringContainsString(
			'e5f2b0d0-0000-4000-8000-000000000001',
			$flow['description'],
			'The source synchronization must be traceable from the flow.'
		);

	}//end testGeneratedFlowIsDisabledNamedAndTraceable()

	/**
	 * The pipeline is the decomposed one, chained end to end.
	 *
	 * @return void
	 */
	public function testPipelineIsTheDecomposedChain(): void {
		$flow = $this->generator->generateFrom(synchronization: $this->synchronization());

		$this->assertSame(
			[
				'openregister.trigger-manual',
				SourcePaginateNode::NODE_ID,
				'openregister.explode',
				ApplyMappingNode::NODE_ID,
				ContractMatchNode::NODE_ID,
				'openregister.set-fields',
				'openregister.object-write',
				'openregister.set-fields',
				ContractCommitNode::NODE_ID,
				ContractSweepNode::NODE_ID,
			],
			array_column($flow['nodes'], 'type')
		);

		$this->assertCount((count($flow['nodes']) - 1), $flow['edges']);
		foreach ($flow['edges'] as $index => $edge) {
			$this->assertSame($flow['nodes'][$index]['id'], $edge['from']);
			$this->assertSame($flow['nodes'][($index + 1)]['id'], $edge['to']);
		}

	}//end testPipelineIsTheDecomposedChain()

	/**
	 * A `fetch_file` / `after` rule becomes a STEP, not a refusal.
	 *
	 * This is the case that unblocks the migration. Measured on the dev
	 * instance, every one of the 74 synchronizations refused for `actions`
	 * references exactly one rule and all 74 are fetch_file/after.
	 *
	 * @return void
	 */
	public function testAFetchFileRuleBecomesAStepInsteadOfARefusal(): void {
		$this->synchronizationService->method('findRule')->willReturn(
			['id' => 'grab-docs', 'type' => 'fetch_file', 'timing' => 'after', 'order' => 0]
		);

		$synchronization = $this->synchronization(overrides: ['actions' => ['grab-docs']]);

		$this->assertSame(
			[],
			$this->generator->refusalsFor(synchronization: $synchronization),
			'A fetch-file rule has an equivalent step, so it is no longer a reason to refuse.'
		);

		$flow = $this->generator->generateFrom(synchronization: $synchronization);
		$types = array_column($flow['nodes'], 'type');

		$this->assertContains(FetchFileNode::NODE_ID, $types);

		// AFTER the synced-id step and BEFORE the commit. The rule attaches
		// files to the object that was just written, so it needs that id —
		// which the set-fields step immediately before it puts on the record.
		$position = array_search(FetchFileNode::NODE_ID, $types, true);
		$this->assertSame('openregister.set-fields', $types[($position - 1)]);
		$this->assertSame(ContractCommitNode::NODE_ID, $types[($position + 1)]);

		$config = $flow['nodes'][$position]['config'];
		$this->assertSame('grab-docs', $config['rule']);
		$this->assertSame('syncedId', $config['objectIdPath']);

		// The chain must still close over the inserted step rather than
		// leaving an edge pointing at what used to follow.
		$this->assertCount((count($flow['nodes']) - 1), $flow['edges']);
		foreach ($flow['edges'] as $index => $edge) {
			$this->assertSame($flow['nodes'][$index]['id'], $edge['from']);
			$this->assertSame($flow['nodes'][($index + 1)]['id'], $edge['to']);
		}

	}//end testAFetchFileRuleBecomesAStepInsteadOfARefusal()

	/**
	 * Any OTHER rule type is still refused, by name.
	 *
	 * The negative control for the test above. Dropping an unsupported rule
	 * silently would leave the generated flow doing less than the
	 * synchronization it replaced, while reporting success.
	 *
	 * @return void
	 */
	public function testAnUnsupportedRuleTypeIsStillRefusedByName(): void {
		$this->synchronizationService->method('findRule')->willReturn(
			['id' => 'sign-it', 'type' => 'authentication', 'timing' => 'before', 'order' => 0]
		);

		$synchronization = $this->synchronization(overrides: ['actions' => ['sign-it']]);

		$reasons = $this->generator->refusalsFor(synchronization: $synchronization);

		$this->assertCount(1, $reasons);
		$this->assertStringContainsString('sign-it', $reasons[0]);
		$this->assertStringContainsString('authentication', $reasons[0]);

	}//end testAnUnsupportedRuleTypeIsStillRefusedByName()

	/**
	 * A `before`-timed fetch-file rule is refused, and the reason says why.
	 *
	 * Not a placement detail: a `before` rule runs ahead of the write, and the
	 * object its files attach to does not exist yet. There is nothing to
	 * attach them to, so there is no step that would be equivalent.
	 *
	 * @return void
	 */
	public function testAFetchFileRuleTimedBeforeTheWriteIsRefused(): void {
		$this->synchronizationService->method('findRule')->willReturn(
			['id' => 'too-early', 'type' => 'fetch_file', 'timing' => 'before', 'order' => 0]
		);

		$synchronization = $this->synchronization(overrides: ['actions' => ['too-early']]);

		$reasons = $this->generator->refusalsFor(synchronization: $synchronization);

		$this->assertCount(1, $reasons);
		$this->assertStringContainsString('too-early', $reasons[0]);
		$this->assertStringContainsString('before', $reasons[0]);

	}//end testAFetchFileRuleTimedBeforeTheWriteIsRefused()

	/**
	 * Every generated config is accepted by the node that will run it.
	 *
	 * The assertion the whole generator rests on: a golden document would not
	 * catch a key a node rejects, so the nodes are built and asked themselves.
	 *
	 * @return void
	 */
	public function testGeneratedConfigPassesEveryNodesOwnValidateConfig(): void {
		$flow = $this->generator->generateFrom(synchronization: $this->synchronization());

		foreach ($this->nodesUnderTest() as $nodeId => $node) {
			$config = $this->node(flow: $flow, id: $this->stepIdFor(nodeId: $nodeId))['config'];

			$node->validateConfig(config: $config);

			$this->assertSame(
				[],
				array_diff(array_keys($config), $node->configKeys()),
				sprintf('The generated config for "%s" uses a key the node does not declare.', $nodeId)
			);
		}

	}//end testGeneratedConfigPassesEveryNodesOwnValidateConfig()

	/**
	 * The Integriq page nodes, constructed over doubles.
	 *
	 * @return array<string, object> Node id => node.
	 */
	private function nodesUnderTest(): array {
		$flowOwner = new FlowOwner(
			userManager: $this->createMock(IUserManager::class),
			userSession: $this->createMock(IUserSession::class),
			l10n: $this->l10n
		);
		$urls = $this->createMock(IURLGenerator::class);
		$logger = $this->createMock(LoggerInterface::class);
		$sync = $this->createMock(SynchronizationService::class);
		$contracts = $this->createMock(SynchronizationContractService::class);

		return [
			SourcePaginateNode::NODE_ID => new SourcePaginateNode(
				synchronizationService: $sync,
				flowOwner: $flowOwner,
				l10n: $this->l10n,
				urlGenerator: $urls,
				logger: $logger,
				cursorLedger: $this->createMock(\OCA\Integriq\Service\Synchronization\IncrementalCursorLedger::class)
			),
			ApplyMappingNode::NODE_ID => new ApplyMappingNode(
				mappingService: $this->createMock(MappingService::class),
				flowOwner: $flowOwner,
				l10n: $this->l10n,
				urlGenerator: $urls,
				logger: $logger
			),
			ContractMatchNode::NODE_ID => new ContractMatchNode(
				synchronizationContractService: $contracts,
				flowOwner: $flowOwner,
				l10n: $this->l10n,
				urlGenerator: $urls,
				logger: $logger
			),
			ContractCommitNode::NODE_ID => new ContractCommitNode(
				synchronizationContractService: $contracts,
				flowOwner: $flowOwner,
				l10n: $this->l10n,
				urlGenerator: $urls,
				logger: $logger
			),
			ContractSweepNode::NODE_ID => new ContractSweepNode(
				synchronizationService: $sync,
				flowOwner: $flowOwner,
				l10n: $this->l10n,
				urlGenerator: $urls,
				logger: $logger
			),
		];

	}//end nodesUnderTest()

	/**
	 * The generated step id carrying the given node type.
	 *
	 * @param string $nodeId The node type id.
	 *
	 * @return string The step id.
	 */
	private function stepIdFor(string $nodeId): string {
		return [
			SourcePaginateNode::NODE_ID => 'fetch',
			ApplyMappingNode::NODE_ID => 'map',
			ContractMatchNode::NODE_ID => 'contract',
			ContractCommitNode::NODE_ID => 'commit',
			ContractSweepNode::NODE_ID => 'sweep',
		][$nodeId];

	}//end stepIdFor()

	/**
	 * The write step names the target register and schema, and every mapped field.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-the-flow-steps-claim-the-contract-before-the-write
	 */
	public function testWriteStepEnumeratesTheMappingsOutputProperties(): void {
		$flow = $this->generator->generateFrom(synchronization: $this->synchronization());
		$config = $this->node(flow: $flow, id: 'write')['config'];

		$this->assertSame('spectr', $config['register']);
		$this->assertSame('tender', $config['schema']);
		$this->assertSame('upsert', $config['operation']);
		$this->assertTrue($config['replace']);
		$this->assertSame(
			[['property' => '@self.uuid', 'value' => '{{targetUuid}}']],
			$config['match'],
			'A create decision has no targetId, so the match must resolve to an empty uuid, not be absent.'
		);

		// `draft` was unset by the mapping; `publication.source` was a dotted
		// unset and removes only a sub-key, so `publication` survives.
		$this->assertSame(
			[
				'title' => '{{target.title}}',
				'summary' => '{{target.summary}}',
				'publication' => '{{target.publication}}',
			],
			$config['fields']
		);

	}//end testWriteStepEnumeratesTheMappingsOutputProperties()

	/**
	 * The always-resolvable uuid is computed, not templated.
	 *
	 * @return void
	 */
	public function testTargetUuidIsComputedWithAnEmptyDefault(): void {
		$flow = $this->generator->generateFrom(synchronization: $this->synchronization());

		$this->assertSame(
			['compute' => ['targetUuid' => ['var' => ['json.contract.targetId', '']]]],
			$this->node(flow: $flow, id: 'target-uuid')['config']
		);

	}//end testTargetUuidIsComputedWithAnEmptyDefault()

	/**
	 * The commit step hashes the MAPPED object, and the three keys agree.
	 *
	 * `map` writes its result under `target`, `write` reads `{{target.…}}`, and
	 * `commit` hashes `target`. If those ever disagree the flow still validates
	 * and still runs — it just writes empty objects, or hashes something that
	 * changes every pass — so the agreement is asserted here rather than left
	 * to a reader comparing three node configs by eye.
	 *
	 * `written` is asserted NOT to be the hash source on purpose: it carries
	 * server-assigned `@self` fields including `updated`, so hashing it would
	 * produce a fresh hash every run and `skip` would stay unreachable.
	 *
	 * @return void
	 */
	public function testCommitStepHashesTheMappedObjectNotTheWrittenOne(): void {
		$flow = $this->generator->generateFrom(synchronization: $this->synchronization());

		$mapOutput = $this->node(flow: $flow, id: 'map')['config']['output'];
		$commit = $this->node(flow: $flow, id: 'commit')['config'];

		$this->assertSame('target', $mapOutput);
		$this->assertSame($mapOutput, $commit['targetHashPosition']);
		$this->assertSame('written.uuid', $commit['targetIdPosition']);
		$this->assertNotSame('written', $commit['targetHashPosition']);

		foreach ($this->node(flow: $flow, id: 'write')['config']['fields'] as $template) {
			$this->assertStringStartsWith('{{' . $mapOutput . '.', (string)$template);
		}

	}//end testCommitStepHashesTheMappedObjectNotTheWrittenOne()

	/**
	 * The contract step reads the origin id where the legacy engine reads it.
	 *
	 * @return void
	 */
	public function testContractStepUsesTheConfiguredIdPosition(): void {
		$flow = $this->generator->generateFrom(synchronization: $this->synchronization());

		$this->assertSame(
			'source.publicatieId',
			$this->node(flow: $flow, id: 'contract')['config']['idPosition']
		);

	}//end testContractStepUsesTheConfiguredIdPosition()

	/**
	 * A synchronization with a hash mapping generates: the contract step runs
	 * the same mapping before the hash, as the legacy engine does, and the
	 * generated config passes the node's own validation.
	 *
	 * @return void
	 */
	public function testAHashMappingReachesTheContractStep(): void {
		$synchronization = $this->synchronization(overrides: ['sourceHashMapping' => 'tender-hash']);

		$this->assertSame([], $this->generator->refusalsFor(synchronization: $synchronization));

		$config = $this->node(
			flow: $this->generator->generateFrom(synchronization: $synchronization),
			id: 'contract'
		)['config'];

		$this->assertSame('tender-hash', $config['hashMapping']);
		$this->assertSame($synchronization['sourceTargetMapping'], $config['mapping']);
		$this->assertSame('source', $config['hashPosition']);
		$this->nodesUnderTest()[ContractMatchNode::NODE_ID]->validateConfig(config: $config);

	}//end testAHashMappingReachesTheContractStep()

	/**
	 * An unset `idPosition` falls back to the legacy default.
	 *
	 * @return void
	 */
	public function testIdPositionFallsBackToTheLegacyDefault(): void {
		$flow = $this->generator->generateFrom(
			synchronization: $this->synchronization(overrides: ['sourceConfig' => []])
		);

		$this->assertSame(
			'source.id',
			$this->node(flow: $flow, id: 'contract')['config']['idPosition']
		);

	}//end testIdPositionFallsBackToTheLegacyDefault()

	/**
	 * The sweep never forces, and gates on the fetch's own completeness verdict.
	 *
	 * @return void
	 */
	public function testSweepGatesOnFetchCompletenessAndNeverForces(): void {
		$flow = $this->generator->generateFrom(synchronization: $this->synchronization());
		$config = $this->node(flow: $flow, id: 'sweep')['config'];

		$this->assertSame('page.fetchInfo.complete', $config['fetchComplete']);
		$this->assertArrayNotHasKey('force', $config, 'A generator never overrides the deletion-ratio guard.');

	}//end testSweepGatesOnFetchCompletenessAndNeverForces()

	/**
	 * The refusal cases, one per unsupported feature.
	 *
	 * @return array<string, array{0: array, 1: string}> Overrides and the expected fragment.
	 */
	public static function refusalProvider(): array {
		return [
			'no reference at all' => [
				['uuid' => '', 'slug' => '', 'reference' => '', 'id' => ''],
				'no uuid, slug or reference',
			],
			'a non-scalar reference' => [
				['uuid' => ['not', 'a', 'reference'], 'slug' => '', 'reference' => '', 'id' => ''],
				'no uuid, slug or reference',
			],
			'a source kind with no fetch step' => [
				['sourceType' => 'nextcloud-table'],
				'sourceType "nextcloud-table"',
			],
			'a target kind the write step cannot write' => [
				['targetType' => 'api'],
				'targetType "api"',
			],
			'a targetId that is not a pair' => [
				['targetId' => 'spectr'],
				'is not a "register/schema" pair',
			],
			'a targetId with an empty half' => [
				['targetId' => 'spectr/'],
				'is not a "register/schema" pair',
			],
			'an incremental sync mode' => [
				['syncMode' => 'incremental'],
				'syncMode "incremental"',
			],
			// 'a hash computed through a mapping' is gone: the contract step runs
			// the hash mapping itself (`hashMapping`), see the test below.
			// 'a reverse mapping' is gone: targetSourceMapping is retired (#2172),
			// a synchronization runs one way and sending changes back is a flow.
			// Plain per-pass conditions are no refusal any more: they become a
			// drop gate (integriq#1968). What the gate cannot carry still is.
			'conditions reading the legacy flow token' => [
				['conditions' => [['==' => [['var' => 'flowToken.user'], 'x']]]],
				'"flowToken.user"',
			],
			'conditions rebinding var' => [
				['conditions' => ['some' => [['var' => 'lots'], ['==' => [['var' => 'open'], true]]]]],
				'some',
			],
			'conditions that are not an expression' => [
				['conditions' => ['open']],
				'not a JsonLogic expression',
			],
			'a source message schema' => [
				['sourceConfig' => ['validation' => ['messageSchema' => 'tender-message']]],
				'sourceConfig.validation',
			],
			'a dotted target message schema' => [
				['targetConfig' => ['validation.messageSchema' => 'tender-body']],
				'targetConfig.validation',
			],
			'conditions judging extra data fetched before them' => [
				['conditions' => ['==' => [['var' => 'status'], 'open']], 'sourceConfig' => ['fetchExtraDataBeforeConditions' => true]],
				'fetchExtraDataBeforeConditions',
			],
			// `actions` is no longer refused wholesale — a fetch_file/after
			// rule is a step now. What is still refused is a rule whose
			// meaning cannot be established, which is what this fixture's
			// unresolvable id exercises. The cases where a rule DOES resolve
			// have their own tests below.
			'a rule that cannot be resolved' => [
				['actions' => ['enrich-tender']],
				'actions',
			],
			'chained synchronizations' => [
				['followUps' => ['tender-documents']],
				'followUps',
			],
			'nested sub-objects' => [
				['sourceConfig' => ['subObjects' => ['lots' => []]]],
				'sourceConfig.subObjects',
			],
			'an approval gate' => [
				['sourceConfig' => ['requiresApproval' => true]],
				'sourceConfig.requiresApproval',
			],
			// Origin-id rewriting is a step now (#1968); only a shape the step
			// cannot read is still refused.
			'origin-id rewriting as a list' => [
				['sourceConfig' => ['originIdsToReplace' => ['parent']]],
				'sourceConfig.originIdsToReplace',
			],
			'target-id rewriting before rules as dotted keys' => [
				['sourceConfig' => ['idsToReplaceWithTargetIdsBeforeRules.parent' => 'true']],
				'sourceConfig.idsToReplaceWithTargetIdsBeforeRules',
			],
			// 'no mapping to enumerate' is DELIBERATELY GONE: object-write gained
			// `payloadFrom`, so an unmapped synchronization now generates rather than
			// refusing. Covered positively by the unmapped tests below, which assert
			// the shape it generates instead.
		];

	}//end refusalProvider()

	/**
	 * Every unsupported feature is refused by name, and nothing is generated.
	 *
	 * @param array $overrides The synchronization values under test.
	 * @param string $fragment The sentence fragment the refusal must name.
	 *
	 *
	 * @return void
	 */
	#[DataProvider('refusalProvider')]
	public function testUnsupportedFeaturesAreRefusedByName(array $overrides, string $fragment): void {
		$synchronization = $this->synchronization(overrides: $overrides);

		$reasons = $this->generator->refusalsFor(synchronization: $synchronization);
		$this->assertNotSame([], $reasons);
		$this->assertStringContainsString($fragment, implode("\n", $reasons));

		$this->expectException(SynchronizationNotMigratableException::class);
		$this->generator->generateFrom(synchronization: $synchronization);

	}//end testUnsupportedFeaturesAreRefusedByName()

	/**
	 * A migratable synchronization produces no refusals at all.
	 *
	 * The positive control for the whole refusal surface: without it, a guard
	 * that fired on everything would look exactly like one that works.
	 *
	 * @return void
	 */
	public function testAMigratableSynchronizationIsNotRefused(): void {
		$this->assertSame([], $this->generator->refusalsFor(synchronization: $this->synchronization()));

	}//end testAMigratableSynchronizationIsNotRefused()

	/**
	 * A mapping that passes unmapped fields through cannot be enumerated.
	 *
	 * @return void
	 */
	public function testAPassThroughMappingIsRefused(): void {
		$this->mappingService = $this->createMock(MappingService::class);
		$this->mappingService->method('getMapping')->willReturn(
			$this->mappingDouble(overrides: ['passThrough' => true])
		);
		$this->generator = new SynchronizationFlowGenerator(
			synchronizationService: $this->synchronizationService,
			mappingService: $this->mappingService,
			l10n: $this->l10n,
			// The REAL collaborator, not a double: these tests assert the refusal
			// sentences themselves, and a stub would only test the stub. It
			// fronts the semantic refusals, which are real for the same reason.
			actionRules: new SynchronizationActionRules(
				synchronizations: $this->synchronizationService,
				l10n: $this->l10n,
				semantic: new SynchronizationSemanticRefusals(l10n: $this->l10n)
			)
		);

		$reasons = $this->generator->refusalsFor(synchronization: $this->synchronization());

		$this->assertStringContainsString('passes unmapped fields through', implode("\n", $reasons));

	}//end testAPassThroughMappingIsRefused()

	/**
	 * A mapping whose every output key is unset leaves nothing to write.
	 *
	 * @return void
	 */
	public function testAMappingWithNoRemainingFieldsIsRefused(): void {
		$this->mappingService = $this->createMock(MappingService::class);
		$this->mappingService->method('getMapping')->willReturn(
			$this->mappingDouble(overrides: ['mapping' => ['title' => '{{ t }}'], 'unset' => ['title']])
		);
		$this->generator = new SynchronizationFlowGenerator(
			synchronizationService: $this->synchronizationService,
			mappingService: $this->mappingService,
			l10n: $this->l10n,
			// The REAL collaborator, not a double: these tests assert the refusal
			// sentences themselves, and a stub would only test the stub. It
			// fronts the semantic refusals, which are real for the same reason.
			actionRules: new SynchronizationActionRules(
				synchronizations: $this->synchronizationService,
				l10n: $this->l10n,
				semantic: new SynchronizationSemanticRefusals(l10n: $this->l10n)
			)
		);

		$reasons = $this->generator->refusalsFor(synchronization: $this->synchronization());

		$this->assertStringContainsString('no output field left to write', implode("\n", $reasons));

	}//end testAMappingWithNoRemainingFieldsIsRefused()

	/**
	 * A mapping that cannot be read is refused, naming the underlying failure.
	 *
	 * @return void
	 */
	public function testAnUnreadableMappingIsRefused(): void {
		$this->mappingService = $this->createMock(MappingService::class);
		$this->mappingService->method('getMapping')->willThrowException(
			new RuntimeException('mapping tenderned-to-tender does not exist')
		);
		$this->generator = new SynchronizationFlowGenerator(
			synchronizationService: $this->synchronizationService,
			mappingService: $this->mappingService,
			l10n: $this->l10n,
			// The REAL collaborator, not a double: these tests assert the refusal
			// sentences themselves, and a stub would only test the stub. It
			// fronts the semantic refusals, which are real for the same reason.
			actionRules: new SynchronizationActionRules(
				synchronizations: $this->synchronizationService,
				l10n: $this->l10n,
				semantic: new SynchronizationSemanticRefusals(l10n: $this->l10n)
			)
		);

		$reasons = $this->generator->refusalsFor(synchronization: $this->synchronization());

		$this->assertStringContainsString('does not exist', implode("\n", $reasons));

	}//end testAnUnreadableMappingIsRefused()

	/**
	 * The refusal carries its reasons as data, not only in the sentence.
	 *
	 * @return void
	 */
	public function testTheRefusalCarriesItsReasons(): void {
		try {
			$this->generator->generateFrom(
				synchronization: $this->synchronization(overrides: ['sourceType' => 'database'])
			);
			$this->fail('An unsupported source type must be refused.');
		} catch (SynchronizationNotMigratableException $refusal) {
			$this->assertNotSame([], $refusal->getReasons());
			$this->assertStringContainsString('1 unsupported feature', $refusal->getMessage());
		}

	}//end testTheRefusalCarriesItsReasons()

	/**
	 * A synchronization without a name is still labelled, by its reference.
	 *
	 * @return void
	 */
	public function testAnUnnamedSynchronizationIsLabelledByItsReference(): void {
		$flow = $this->generator->generateFrom(
			synchronization: $this->synchronization(overrides: ['name' => ''])
		);

		$this->assertStringContainsString('e5f2b0d0-0000-4000-8000-000000000001', $flow['name']);

	}//end testAnUnnamedSynchronizationIsLabelledByItsReference()

	/**
	 * Naming a synchronization by reference reads it and generates its flow.
	 *
	 * @return void
	 */
	public function testGenerateForReadsTheSynchronization(): void {
		$entity = new ObjectEntity();
		$entity->setUuid('e5f2b0d0-0000-4000-8000-000000000001');
		$entity->setObject($this->synchronization());

		$this->synchronizationService->expects($this->once())
			->method('getSynchronization')
			->with('tenderned-datasets')
			->willReturn($entity);

		$flow = $this->generator->generateFor(reference: ' tenderned-datasets ');

		$this->assertFalse($flow['enabled']);

	}//end testGenerateForReadsTheSynchronization()

	/**
	 * An empty reference is refused before anything is read.
	 *
	 * @return void
	 */
	public function testAnEmptyReferenceIsRefused(): void {
		$this->synchronizationService->expects($this->never())->method('getSynchronization');

		$this->expectException(SynchronizationNotMigratableException::class);
		$this->expectExceptionMessage('A synchronization reference is required.');

		$this->generator->generateFor(reference: '   ');

	}//end testAnEmptyReferenceIsRefused()

	/**
	 * A synchronization that cannot be read is refused, not guessed at.
	 *
	 * @return void
	 */
	public function testAnUnreadableSynchronizationIsRefused(): void {
		$this->synchronizationService->method('getSynchronization')
			->willThrowException(new RuntimeException('no such synchronization'));

		try {
			$this->generator->generateFor(reference: 'ghost');
			$this->fail('An unreadable synchronization must be refused.');
		} catch (SynchronizationNotMigratableException $refusal) {
			$this->assertSame(['no such synchronization'], $refusal->getReasons());
			$this->assertInstanceOf(RuntimeException::class, $refusal->getPrevious());
		}

	}//end testAnUnreadableSynchronizationIsRefused()
	/**
	 * The write step is told which items are already current.
	 *
	 * @return void
	 */
	public function testTheWriteStepSkipsItemsTheContractCalledUnchanged(): void {
		$flow = $this->generator->generateFrom(synchronization: $this->synchronization());

		$write = null;
		foreach ($flow['nodes'] as $node) {
			if ($node['type'] === 'openregister.object-write') {
				$write = $node;
			}
		}

		$this->assertNotNull($write);
		$this->assertSame(
			SynchronizationFlowGenerator::KEY_CONTRACT . '.outcome',
			$write['config']['skipWhen'] ?? null,
			'without skipWhen the re-run rewrites every object it just decided to skip'
		);
	}

	/**
	 * THE DELETION HAZARD. The sweep must not read its ids from the write
	 * output: a skipped item has no `written` block, so unchanged objects would
	 * fall out of the synced set and the sweep would delete them.
	 *
	 * @return void
	 */
	public function testTheSweepReadsAnIdThatSurvivesASkip(): void {
		$flow = $this->generator->generateFrom(synchronization: $this->synchronization());

		$sweep = null;
		foreach ($flow['nodes'] as $node) {
			if ($node['type'] === ContractSweepNode::NODE_ID) {
				$sweep = $node;
			}
		}

		$this->assertNotNull($sweep);
		$this->assertSame(
			SynchronizationFlowGenerator::KEY_SYNCED_ID,
			$sweep['config']['targetIdsPosition'] ?? null,
			'the sweep must read the unified synced id, never the write output alone'
		);
		$this->assertStringNotContainsString(
			SynchronizationFlowGenerator::KEY_WRITTEN,
			(string)($sweep['config']['targetIdsPosition'] ?? ''),
			'reading written.uuid drops every skipped object from the synced set'
		);
	}

	/**
	 * The unified id falls back to the contract's own target when nothing was
	 * written — precisely the skipped case.
	 *
	 * @return void
	 */
	public function testTheSyncedIdFallsBackToTheContractTarget(): void {
		$flow = $this->generator->generateFrom(synchronization: $this->synchronization());

		$compute = null;
		foreach ($flow['nodes'] as $node) {
			if (($node['id'] ?? '') === 'synced-id') {
				$compute = $node['config']['compute'][SynchronizationFlowGenerator::KEY_SYNCED_ID] ?? null;
			}
		}

		$this->assertIsArray($compute, 'the synced-id step must compute the unified field');
		$encoded = (string)json_encode($compute);
		$this->assertStringContainsString(SynchronizationFlowGenerator::KEY_WRITTEN, $encoded);
		$this->assertStringContainsString(SynchronizationFlowGenerator::KEY_TARGET_UUID, $encoded);
	}

	/**
	 * AN UNMAPPED SYNCHRONIZATION NOW GENERATES. This one refusal accounted for 98
	 * of the 99 refusals measured across 119 synchronizations on the dev instance,
	 * so it is the difference between the generator covering a sixth of the estate
	 * and covering most of it.
	 *
	 * @return void
	 */
	public function testAnUnmappedSynchronizationIsNoLongerRefused(): void {
		$reasons = $this->generator->refusalsFor(
			synchronization: $this->synchronization(overrides: ['sourceTargetMapping' => ''])
		);

		$this->assertSame([], $reasons, 'a missing mapping is no longer a blocker');
	}//end testAnUnmappedSynchronizationIsNoLongerRefused()

	/**
	 * With no mapping there is no `map` step, and `edgesFor()` chains in array
	 * order, so explode must hand straight to contract.
	 *
	 * @return void
	 */
	public function testAnUnmappedFlowHasNoMapStepAndChainsAroundIt(): void {
		$flow = $this->generator->generateFrom(
			synchronization: $this->synchronization(overrides: ['sourceTargetMapping' => ''])
		);

		$ids = array_column($flow['nodes'], 'id');
		$this->assertNotContains('map', $ids, 'nothing to map without a mapping');

		$edge = array_values(
			array_filter($flow['edges'], static fn (array $e): bool => ($e['from'] ?? null) === 'explode')
		);
		$this->assertSame('contract', $edge[0]['to'], 'explode chains straight to contract');
	}//end testAnUnmappedFlowHasNoMapStepAndChainsAroundIt()

	/**
	 * The write step writes the SOURCE object whole, and carries no `fields` — the
	 * two are alternatives and object-write refuses both together.
	 *
	 * @return void
	 */
	public function testAnUnmappedFlowWritesTheSourceObjectWhole(): void {
		$flow = $this->generator->generateFrom(
			synchronization: $this->synchronization(overrides: ['sourceTargetMapping' => ''])
		);

		$write = array_values(
			array_filter($flow['nodes'], static fn (array $n): bool => ($n['id'] ?? null) === 'write')
		)[0];

		$this->assertSame('source', $write['config']['payloadFrom']);
		$this->assertArrayNotHasKey('fields', $write['config'], 'fields and payloadFrom are alternatives');
	}//end testAnUnmappedFlowWritesTheSourceObjectWhole()

	/**
	 * The commit hashes what was WRITTEN. Hashing a `target` that never existed
	 * would leave targetHash empty and make the skip test unreachable — the exact
	 * defect task 2.3 had to fix once already.
	 *
	 * @return void
	 */
	public function testAnUnmappedFlowHashesTheSourceNotAMissingTarget(): void {
		$flow = $this->generator->generateFrom(
			synchronization: $this->synchronization(overrides: ['sourceTargetMapping' => ''])
		);

		$commit = array_values(
			array_filter($flow['nodes'], static fn (array $n): bool => ($n['id'] ?? null) === 'commit')
		)[0];

		$this->assertSame('source', $commit['config']['targetHashPosition']);
	}//end testAnUnmappedFlowHashesTheSourceNotAMissingTarget()

	/**
	 * A MAPPED synchronization is unchanged: it still maps, still enumerates
	 * fields, and still hashes the mapped target.
	 *
	 * @return void
	 */
	public function testAMappedSynchronizationIsUnchanged(): void {
		$flow = $this->generator->generateFrom(synchronization: $this->synchronization());

		$ids = array_column($flow['nodes'], 'id');
		$this->assertContains('map', $ids);

		$write = array_values(
			array_filter($flow['nodes'], static fn (array $n): bool => ($n['id'] ?? null) === 'write')
		)[0];
		$commit = array_values(
			array_filter($flow['nodes'], static fn (array $n): bool => ($n['id'] ?? null) === 'commit')
		)[0];

		$this->assertArrayHasKey('fields', $write['config']);
		$this->assertArrayNotHasKey('payloadFrom', $write['config']);
		$this->assertSame('target', $commit['config']['targetHashPosition']);
	}//end testAMappedSynchronizationIsUnchanged()

	/**
	 * Conditions become a drop gate on the first per-item step (integriq#1968).
	 *
	 * The legacy engine screens the bare source object before mapping and
	 * contract, and keeps an item unless the expression is strictly false; the
	 * gate reads the same object under `json.source` and says `!== false`.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-conditions-gate-the-map-step
	 */
	public function testConditionsBecomeADropGateOnTheFirstPerItemStep(): void {
		$synchronization = $this->synchronization(
			overrides: ['conditions' => [['==' => [['var' => 'status'], 'open']], ['var' => ['lot.0.id', null]]]]
		);

		$this->assertSame([], $this->generator->refusalsFor(synchronization: $synchronization));

		$flow = $this->generator->generateFrom(synchronization: $synchronization);
		$map  = $this->node(flow: $flow, id: 'map');

		$this->assertSame('drop', $map['conditionMode']);
		$this->assertSame(
			[
				'and' => [
					['!==' => [['==' => [['var' => 'json.source.status'], 'open']], false]],
					['!==' => [['var' => ['json.source.lot.0.id', null]], false]],
				],
			],
			$map['condition']
		);

		// Only that step is gated; the config the node reads is untouched.
		$this->assertArrayNotHasKey('condition', $map['config']);
		$this->assertArrayNotHasKey('condition', $this->node(flow: $flow, id: 'contract'));

	}//end testConditionsBecomeADropGateOnTheFirstPerItemStep()

	/**
	 * Without a map step the gate sits on the contract step, still before anything is matched.
	 *
	 * @return void
	 */
	public function testAnUnmappedSynchronizationGatesTheContractStep(): void {
		$synchronization = $this->synchronization(
			overrides: ['sourceTargetMapping' => '', 'conditions' => ['==' => [['var' => 'status'], 'open']]]
		);

		$contract = $this->node(flow: $this->generator->generateFrom(synchronization: $synchronization), id: 'contract');

		$this->assertSame('drop', $contract['conditionMode']);
		$this->assertSame(['!==' => [['==' => [['var' => 'json.source.status'], 'open']], false]], $contract['condition']);

	}//end testAnUnmappedSynchronizationGatesTheContractStep()

	/**
	 * A synchronization without conditions gates nothing.
	 *
	 * @return void
	 */
	public function testNoConditionsMeansNoGate(): void {
		foreach ($this->generator->generateFrom(synchronization: $this->synchronization())['nodes'] as $node) {
			$this->assertArrayNotHasKey('condition', $node);
			$this->assertArrayNotHasKey('conditionMode', $node);
		}

	}//end testNoConditionsMeansNoGate()

	/**
	 * The legacy `findContractByOriginIdOnly` reaches the contract step instead of being dropped (#1968).
	 *
	 * @return void
	 */
	public function testFindContractByOriginIdOnlyReachesTheContractStep(): void {
		$plain = $this->node(flow: $this->generator->generateFrom(synchronization: $this->synchronization()), id: 'contract');
		$this->assertArrayNotHasKey('matchByOriginIdOnly', $plain['config']);

		$synchronization = $this->synchronization(
			overrides: ['sourceConfig' => ['idPosition' => 'id', 'findContractByOriginIdOnly' => 'true']]
		);
		$contract = $this->node(flow: $this->generator->generateFrom(synchronization: $synchronization), id: 'contract');

		$this->assertTrue($contract['config']['matchByOriginIdOnly']);

	}//end testFindContractByOriginIdOnlyReachesTheContractStep()

	/**
	 * Origin-id rewriting becomes reference steps on the written object, in the
	 * legacy order, between the target uuid and the write (#1968).
	 *
	 * @return void
	 */
	public function testOriginIdRewritingBecomesReferenceStepsBeforeTheWrite(): void {
		$synchronization = $this->synchronization(
			overrides: ['sourceConfig' => [
				'idPosition' => 'id',
				'originIdsToReplace' => ['documents' => ['url' => 'true']],
				'idsToReplaceWithTargetIdsBeforeRules' => ['parent' => 'true'],
			]]
		);

		$this->assertSame([], $this->generator->refusalsFor(synchronization: $synchronization));

		$flow = $this->generator->generateFrom(synchronization: $synchronization);
		$ids  = array_column($flow['nodes'], 'id');
		$at   = array_search('target-uuid', $ids, true);

		$this->assertSame(['target-uuid', 'references-before-rules', 'references', 'write'], array_slice($ids, $at, 4));
		$this->assertSame(
			['position' => 'target', 'references' => ['parent' => 'true'], 'replaceId' => true],
			$this->node(flow: $flow, id: 'references-before-rules')['config']
		);
		$this->assertSame(
			['position' => 'target', 'references' => ['documents' => ['url' => 'true']], 'replaceId' => false],
			$this->node(flow: $flow, id: 'references')['config']
		);
		$this->assertSame('openconnector.resolve-references', $this->node(flow: $flow, id: 'references')['type']);

	}//end testOriginIdRewritingBecomesReferenceStepsBeforeTheWrite()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * On an OpenRegister without step conditions a synchronization with conditions is refused: the gate would be ignored.
	 *
	 * @return void
	 */
	public function testConditionsAreRefusedWhereTheEngineHasNoStepConditions(): void {
		$synchronization = $this->synchronization(overrides: ['conditions' => ['==' => [['var' => 'status'], 'open']]]);
		FunctionShadow::override(
			'class_exists',
			static fn (array $args, callable $real): bool => $args[0] === 'OCA\\OpenRegister\\Service\\Flow\\FlowStepCondition' ? false : $real(...$args)
		);

		$this->assertSame(
			['conditions: this OpenRegister does not apply step conditions yet, so the gate would be ignored.'],
			$this->generator->refusalsFor(synchronization: $synchronization)
		);

	}//end testConditionsAreRefusedWhereTheEngineHasNoStepConditions()
}//end class

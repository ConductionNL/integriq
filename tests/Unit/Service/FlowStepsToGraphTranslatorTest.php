<?php

/**
 * Unit tests for FlowStepsToGraphTranslator.
 *
 * The core semantics under test: step `order` becomes the node id verbatim so
 * branch targets survive translation; a duplicate `order` is refused exactly
 * as the retired step-list runner refused it, never silently collapsed; and
 * every legacy step type maps onto a node that actually exists.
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

use OCA\Integriq\Exception\EntityNotMigratableException;
use OCA\Integriq\Service\FlowStepsToGraphTranslator;
use OCA\Integriq\Tests\Support\FunctionShadow;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the pure steps-to-graph translation.
 */
class FlowStepsToGraphTranslatorTest extends TestCase {

	/**
	 * The translator under test.
	 *
	 * @var FlowStepsToGraphTranslator
	 */
	private FlowStepsToGraphTranslator $translator;

	/**
	 * Build the translator with a pass-through l10n double.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static function (string $text, $parameters = []): string {
				if (is_array($parameters) === false || $parameters === []) {
					return $text;
				}

				return vsprintf($text, $parameters);
			}
		);

		$this->translator = new FlowStepsToGraphTranslator(l10n: $l10n);

	}//end setUp()

	/**
	 * Index the produced nodes by id.
	 *
	 * @param array $graph The translation result.
	 *
	 * @return array<string, array> Nodes by id.
	 */
	private function nodesById(array $graph): array {
		$byId = [];
		foreach ($graph['nodes'] as $node) {
			$byId[(string)$node['id']] = $node;
		}

		return $byId;

	}//end nodesById()

	/**
	 * A step authored with `onError: dead_letter` reaches the engine node under that
	 * policy, distinct from `stop`, so the engine can mark the run dead_letter.
	 *
	 * @spec openspec/specs/flow-orchestration/spec.md#scenario-onerror-dead_letter-marks-the-run-distinctly-from-stop
	 *
	 * @return void
	 */
	public function testADeadLetterPolicyReachesTheEngineNodeDistinctFromStop(): void {
		$graph = $this->translator->translate(
			flow: [
				'name' => 'dead-letter',
				'steps' => [
					['order' => 10, 'type' => 'mapping', 'configRef' => 'map-1', 'onError' => 'stop'],
					['order' => 20, 'type' => 'mapping', 'configRef' => 'map-2', 'onError' => 'dead_letter'],
					['order' => 30, 'type' => 'mapping', 'configRef' => 'map-3', 'onError' => 'stop'],
				],
			]
		);

		$byId = $this->nodesById(graph: $graph);
		$this->assertSame(expected: 'stop', actual: $byId['step-10']['onError']);
		$this->assertSame(expected: 'dead_letter', actual: $byId['step-20']['onError']);
		$this->assertSame(expected: 'stop', actual: $byId['step-30']['onError']);

		$pairs = array_map(static fn (array $edge): string => $edge['from'] . '>' . $edge['to'], $graph['edges']);
		$this->assertSame(
			expected: ['trigger>step-10', 'step-10>step-20', 'step-20>step-30', 'step-30>end'],
			actual: $pairs
		);
	}//end testADeadLetterPolicyReachesTheEngineNodeDistinctFromStop()

	/**
	 * A linear flow chains trigger, one node per step in order, and end.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-orchestration/spec.md#scenario-steps-run-in-order-value-not-array-position
	 */
	public function testLinearFlowChainsInOrder(): void {
		$graph = $this->translator->translate(
			flow: [
				'name' => 'linear',
				'steps' => [
					['order' => 20, 'type' => 'mapping', 'configRef' => 'map-1', 'onError' => 'stop'],
					['order' => 10, 'type' => 'call', 'configRef' => 'src-1', 'config' => ['endpoint' => '/x', 'method' => 'POST'], 'onError' => 'continue'],
				],
			]
		);

		$byId = $this->nodesById(graph: $graph);
		$this->assertArrayHasKey(key: 'trigger', array: $byId);
		$this->assertArrayHasKey(key: 'step-10', array: $byId);
		$this->assertArrayHasKey(key: 'step-20', array: $byId);
		$this->assertArrayHasKey(key: 'end', array: $byId);

		$this->assertSame(expected: 'openconnector.source-call', actual: $byId['step-10']['type']);
		$this->assertSame(expected: 'src-1', actual: $byId['step-10']['config']['source']);
		$this->assertSame(expected: '/x', actual: $byId['step-10']['config']['endpoint']);
		$this->assertSame(expected: 'POST', actual: $byId['step-10']['config']['method']);
		$this->assertSame(expected: 'continue', actual: $byId['step-10']['onError']);

		$this->assertSame(expected: 'openconnector.apply-mapping', actual: $byId['step-20']['type']);
		$this->assertSame(expected: 'map-1', actual: $byId['step-20']['config']['mapping']);

		$pairs = array_map(static fn (array $edge): string => $edge['from'] . '>' . $edge['to'], $graph['edges']);
		$this->assertSame(
			expected: ['trigger>step-10', 'step-10>step-20', 'step-20>end'],
			actual: $pairs,
			message: 'Execution order is `order` ascending, not array position'
		);

	}//end testLinearFlowChainsInOrder()

	/**
	 * Branch targets survive translation: the switch declares one exit per
	 * conditioned branch and a `default` else, and its edges name those
	 * exits and point at the nodes whose ids are the referenced orders.
	 * OpenRegister's engine routes on declared exits only; conditions left
	 * on the edges sent the token down every branch at once.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-orchestration/spec.md#scenario-branch-targets-survive-translation
	 * @spec openspec/specs/flow-orchestration/spec.md#scenario-no-branch-matches-falls-back-to-defaultnextsteporder
	 * @spec openspec/specs/flow-orchestration/spec.md#scenario-a-condition-after-a-call-reads-the-nodes-response
	 */
	public function testBranchTargetsSurviveTranslation(): void {
		$condition = ['==' => [['var' => 'syncOutputAmended.statusCode'], 200]];

		$graph = $this->translator->translate(
			flow: [
				'name' => 'branched',
				'steps' => [
					['order' => 10, 'type' => 'call', 'configRef' => 'src-1', 'config' => ['endpoint' => '/x'], 'onError' => 'stop'],
					[
						'order' => 30,
						'type' => 'branch',
						'onError' => 'stop',
						'branches' => [
							['condition' => $condition, 'nextStepOrder' => 40],
						],
						'defaultNextStepOrder' => 50,
					],
					['order' => 40, 'type' => 'mapping', 'configRef' => 'map-1', 'onError' => 'stop'],
					['order' => 50, 'type' => 'event', 'config' => ['type' => 't', 'source' => 's'], 'onError' => 'stop'],
				],
			]
		);

		$byId = $this->nodesById(graph: $graph);
		$this->assertSame(expected: 'openregister.switch', actual: $byId['step-30']['type']);

		$fromBranch = array_values(
			array_filter($graph['edges'], static fn (array $edge): bool => $edge['from'] === 'step-30')
		);
		$this->assertCount(expectedCount: 2, haystack: $fromBranch);

		$this->assertSame(
			expected: [
				['id' => 'branch-0', 'condition' => ['==' => [['var' => 'json.response.status'], 200]]],
				['id' => 'default'],
			],
			actual: $byId['step-30']['exits'],
			message: 'The switch declares the condition on an exit, read off the call node\'s response, the else last'
		);

		foreach ($fromBranch as $edge) {
			$this->assertArrayNotHasKey(key: 'condition', array: $edge, message: 'No condition rides an edge: the engine does not read it there');
		}

		$byExit = array_column($fromBranch, 'to', 'fromExit');
		$this->assertSame(
			expected: 'step-40',
			actual: $byExit['branch-0'] ?? null,
			message: 'The conditioned exit points at the node whose id is order 40'
		);
		$this->assertSame(expected: 'step-50', actual: $byExit['default'] ?? null, message: 'The default exit points at the node whose id is order 50');

	}//end testBranchTargetsSurviveTranslation()

	/**
	 * A branch condition on a FlowToken slot the engine's item has no
	 * counterpart for refuses the flow, naming the path: copied verbatim it
	 * would be false on every run and the flow would always take the else.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-orchestration/spec.md#scenario-a-condition-the-engine-cannot-answer-is-refused
	 */
	public function testAConditionTheEngineCannotAnswerIsRefused(): void {
		try {
			$this->translator->translate(
				flow: [
					'name' => 'request-branch',
					'steps' => [
						['order' => 10, 'type' => 'mapping', 'configRef' => 'map-1'],
						[
							'order' => 20,
							'type' => 'branch',
							'branches' => [['condition' => ['==' => [['var' => 'requestOriginal.method'], 'POST']], 'nextStepOrder' => 30]],
						],
						['order' => 30, 'type' => 'mapping', 'configRef' => 'map-2'],
					],
				]
			);
			$this->fail(message: 'A condition on the request must be refused');
		} catch (EntityNotMigratableException $refusal) {
			$reasons = implode(' | ', $refusal->getReasons());
			$this->assertStringContainsString(needle: 'Step 20 (branch)', haystack: $reasons);
			$this->assertStringContainsString(needle: '`requestOriginal.method`', haystack: $reasons);
		}

	}//end testAConditionTheEngineCannotAnswerIsRefused()

	/**
	 * A condition after a mapping reads the item's record on the engine.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-orchestration/spec.md#scenario-a-condition-after-a-mapping-reads-the-record
	 */
	public function testAConditionAfterAMappingReadsTheRecord(): void {
		$graph = $this->translator->translate(
			flow: [
				'steps' => [
					['order' => 1, 'type' => 'mapping', 'configRef' => 'map-1'],
					['order' => 2, 'type' => 'branch', 'branches' => [['condition' => ['var' => 'syncInputAmended.urgent'], 'nextStepOrder' => 3]]],
					['order' => 3, 'type' => 'mapping', 'configRef' => 'map-2'],
				],
			]
		);

		$this->assertSame(
			expected: ['id' => 'branch-0', 'condition' => ['var' => 'json.urgent']],
			actual: $this->nodesById(graph: $graph)['step-2']['exits'][0]
		);

	}//end testAConditionAfterAMappingReadsTheRecord()

	/**
	 * A flow with duplicate step orders is refused, not silently collapsed
	 * into a graph missing one of the two nodes.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-orchestration/spec.md#scenario-a-flow-with-duplicate-step-orders-is-refused
	 */
	public function testDuplicateOrdersAreRefused(): void {
		try {
			$this->translator->translate(
				flow: [
					'name' => 'dupes',
					'steps' => [
						['order' => 20, 'type' => 'mapping', 'configRef' => 'a', 'onError' => 'stop'],
						['order' => 20, 'type' => 'mapping', 'configRef' => 'b', 'onError' => 'stop'],
					],
				]
			);
			$this->fail(message: 'Expected an EntityNotMigratableException');
		} catch (EntityNotMigratableException $refusal) {
			$this->assertSame(expected: 'flow', actual: $refusal->getSubject());
			$this->assertNotSame(expected: [], actual: $refusal->getReasons());
			$this->assertStringContainsString(needle: 'Duplicate step order 20', haystack: implode(' ', $refusal->getReasons()));
		}

	}//end testDuplicateOrdersAreRefused()

	/**
	 * A branch targeting a step order that does not exist is refused.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-orchestration/spec.md#scenario-an-unresolvable-branch-target-fails-the-run
	 */
	public function testDanglingBranchTargetIsRefused(): void {
		$this->expectException(exception: EntityNotMigratableException::class);

		$this->translator->translate(
			flow: [
				'name' => 'dangling',
				'steps' => [
					[
						'order' => 10,
						'type' => 'branch',
						'onError' => 'stop',
						'branches' => [
							['condition' => ['var' => 'x'], 'nextStepOrder' => 99],
						],
					],
				],
			]
		);

	}//end testDanglingBranchTargetIsRefused()

	/**
	 * The features the graph cannot express faithfully are refused with one
	 * sentence each: step-level conditions, raw requestConfig, isTest runs,
	 * audience-less approvals and unknown types.
	 *
	 * @return void
	 */
	public function testUnsupportedFeaturesAreRefusedWithReasons(): void {
		try {
			$this->translator->translate(
				flow: [
					'name' => 'unsupported',
					'steps' => [
						['order' => 10, 'type' => 'call', 'configRef' => 'src', 'config' => ['requestConfig' => ['verify' => false]], 'onError' => 'stop'],
						['order' => 20, 'type' => 'synchronization', 'configRef' => 'sync', 'config' => ['isTest' => true], 'onError' => 'stop'],
						['order' => 30, 'type' => 'approval', 'config' => [], 'onError' => 'stop'],
						// A run-if condition migrates now; one the skip gate cannot
						// carry (an operator that rebinds var) is still refused.
						['order' => 40, 'type' => 'mapping', 'configRef' => 'map', 'condition' => ['missing' => ['ok']], 'onError' => 'stop'],
						['order' => 50, 'type' => 'telegram', 'onError' => 'stop'],
					],
				]
			);
			$this->fail(message: 'Expected an EntityNotMigratableException');
		} catch (EntityNotMigratableException $refusal) {
			$joined = implode(' ', $refusal->getReasons());
			$this->assertStringContainsString(needle: 'requestConfig', haystack: $joined);
			$this->assertStringContainsString(needle: 'isTest', haystack: $joined);
			$this->assertStringContainsString(needle: 'approverGroup', haystack: $joined);
			$this->assertStringContainsString(needle: 'condition', haystack: $joined);
			$this->assertStringContainsString(needle: 'telegram', haystack: $joined);
			$this->assertCount(expectedCount: 5, haystack: $refusal->getReasons(), message: 'Every unsupported feature is named, not just the first');
		}

	}//end testUnsupportedFeaturesAreRefusedWithReasons()

	/**
	 * The approval step maps its runner-era config onto the
	 * approval-request node: onReject `skip` routes, anything else fails.
	 *
	 * @return void
	 */
	public function testApprovalConfigMapsOntoTheNode(): void {
		$graph = $this->translator->translate(
			flow: [
				'name' => 'approvals',
				'steps' => [
					[
						'order' => 10,
						'type' => 'approval',
						'config' => ['approverGroup' => 'stewards', 'onReject' => 'skip', 'ttlSeconds' => 3600],
						'onError' => 'stop',
					],
					[
						'order' => 20,
						'type' => 'approval',
						'config' => ['approverGroup' => 'stewards', 'question' => 'Ship it?'],
						'onError' => 'stop',
					],
				],
			]
		);

		$byId = $this->nodesById(graph: $graph);

		$this->assertSame(expected: 'openconnector.approval-request', actual: $byId['step-10']['type']);
		$this->assertFalse(condition: $byId['step-10']['config']['failOnReject'], message: 'onReject skip routes the rejection onward');
		$this->assertSame(expected: 3600, actual: $byId['step-10']['config']['ttlSeconds']);
		$this->assertNotSame(expected: '', actual: $byId['step-10']['config']['question'], message: 'A question is synthesised when the step has none');

		$this->assertTrue(condition: $byId['step-20']['config']['failOnReject'], message: 'The runner default (error) fails on rejection');
		$this->assertSame(expected: 'Ship it?', actual: $byId['step-20']['config']['question']);

	}//end testApprovalConfigMapsOntoTheNode()

	/**
	 * Every legacy step type resolves to a node type that exists, so a
	 * migrated flow has no undispatchable step.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-orchestration/spec.md#scenario-every-former-step-type-has-a-node
	 */
	public function testEveryLegacyTypeHasANode(): void {
		$graph = $this->translator->translate(
			flow: [
				'name' => 'all-types',
				'steps' => [
					['order' => 10, 'type' => 'call', 'configRef' => 'src', 'config' => ['endpoint' => '/x'], 'onError' => 'stop'],
					['order' => 20, 'type' => 'mapping', 'configRef' => 'map', 'onError' => 'stop'],
					['order' => 30, 'type' => 'synchronization', 'configRef' => 'sync', 'config' => ['force' => true], 'onError' => 'stop'],
					['order' => 40, 'type' => 'event', 'config' => ['type' => 't', 'source' => 's', 'subject' => 'subj'], 'onError' => 'stop'],
					['order' => 50, 'type' => 'approval', 'config' => ['approverGroup' => 'g'], 'onError' => 'stop'],
					['order' => 60, 'type' => 'branch', 'branches' => [], 'defaultNextStepOrder' => 10, 'onError' => 'stop'],
				],
			]
		);

		$types = array_map(static fn (array $node): string => (string)$node['type'], $this->nodesById(graph: $graph));

		$this->assertSame(expected: 'openconnector.source-call', actual: $types['step-10']);
		$this->assertSame(expected: 'openconnector.apply-mapping', actual: $types['step-20']);
		$this->assertSame(expected: 'openconnector.synchronization-run', actual: $types['step-30']);
		$this->assertSame(expected: 'openconnector.event-emit', actual: $types['step-40']);
		$this->assertSame(expected: 'openconnector.approval-request', actual: $types['step-50']);
		$this->assertSame(expected: 'openregister.switch', actual: $types['step-60']);

		$byId = $this->nodesById(graph: $graph);
		$this->assertTrue(condition: $byId['step-30']['config']['force']);
		$this->assertSame(expected: 'subj', actual: $byId['step-40']['config']['subject']);

	}//end testEveryLegacyTypeHasANode()

	/**
	 * A run-if `condition` becomes the step's own skip gate, its paths read off
	 * the result that reaches the step, as the retired runner skipped the step
	 * and went on (openregister#14528).
	 *
	 * @return void
	 */
	public function testARunIfConditionBecomesASkipGate(): void {
		$graph = $this->translator->translate(
			flow: [
				'name' => 'run-if',
				'steps' => [
					['order' => 10, 'type' => 'call', 'configRef' => 'src-1', 'config' => ['endpoint' => '/x'], 'onError' => 'stop'],
					[
						'order' => 20,
						'type' => 'mapping',
						'configRef' => 'map-1',
						'condition' => ['==' => [['var' => 'syncOutputAmended.statusCode'], 200]],
						'onError' => 'stop',
					],
				],
			]
		);

		$byId = $this->nodesById(graph: $graph);
		$this->assertSame(expected: 'skip', actual: $byId['step-20']['conditionMode']);
		$this->assertSame(
			expected: ['==' => [['var' => 'json.response.status'], 200]],
			actual: $byId['step-20']['condition'],
			message: 'The condition reads the call node\'s response, as a branch after that call would'
		);
		$this->assertArrayNotHasKey(key: 'condition', array: $byId['step-20']['config']);
		$this->assertArrayNotHasKey(key: 'condition', array: $byId['step-10']);

	}//end testARunIfConditionBecomesASkipGate()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * The run-if refusals of a one-mapping flow whose step carries this condition.
	 *
	 * @param mixed $condition The step's run-if condition.
	 *
	 * @return array<int, string>
	 */
	private function runIfRefusals(mixed $condition): array {
		try {
			$this->translator->translate(
				flow: [
					'name' => 'run-if',
					'steps' => [
						['order' => 10, 'type' => 'mapping', 'configRef' => 'map', 'condition' => $condition, 'onError' => 'stop'],
					],
				]
			);
		} catch (EntityNotMigratableException $refusal) {
			return $refusal->getReasons();
		}

		return [];

	}//end runIfRefusals()

	/**
	 * On an OpenRegister without step conditions, any run-if condition is refused, naming the step.
	 *
	 * @return void
	 */
	public function testARunIfConditionIsRefusedWhereTheEngineHasNoStepConditions(): void {
		$this->assertSame([], $this->runIfRefusals(condition: ['var' => 'ok']));
		FunctionShadow::override(
			'class_exists',
			static fn (array $args, callable $real): bool => $args[0] === 'OCA\\OpenRegister\\Service\\Flow\\FlowStepCondition' ? false : $real(...$args)
		);

		$this->assertSame(
			['Step 10 carries a run-if `condition`, and this OpenRegister does not apply step conditions yet.'],
			$this->runIfRefusals(condition: ['var' => 'ok'])
		);

	}//end testARunIfConditionIsRefusedWhereTheEngineHasNoStepConditions()

	/**
	 * A run-if condition that is not an expression is refused, naming the step.
	 *
	 * @return void
	 */
	public function testARunIfConditionThatIsNotAnExpressionIsRefused(): void {
		$this->assertSame(
			['Step 10 carries a run-if `condition` that is not an expression.'],
			$this->runIfRefusals(condition: 'ok === true')
		);

	}//end testARunIfConditionThatIsNotAnExpressionIsRefused()
}//end class

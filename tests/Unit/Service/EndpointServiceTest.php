<?php

/**
 * Unit tests for EndpointService.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Rule\AvgBsnPolicyRule;
use OCA\Integriq\Rule\CompositeFanoutRule;
use OCA\Integriq\Rule\ReferenceNumberRule;
use OCA\Integriq\Service\Consumer\OpenRegisterCredentialBridge;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\EndpointRuleDispatch;
use OCA\Integriq\Service\EndpointService;
use OCA\Integriq\Service\EngineFlowRunnerInterface;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\RuleService;
use OCA\Integriq\Service\StorageService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IRequestId;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use OCA\Integriq\Tests\Support\LegacyObjectArgs;

/**
 * Tests for the endpoint request handling service (OR cutover — no deleted Db types).
 */
#[CoversClass(\OCA\Integriq\Service\EndpointService::class)]
class EndpointServiceTest extends TestCase {

	/**
	 * @var EndpointService
	 */
	private EndpointService $service;

	/**
	 * @var ORObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $orObjectService;

	/**
	 * @var ObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $objectService;

	/**
	 * @var IURLGenerator|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $urlGenerator;

	/**
	 * @var ContainerInterface|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $container;

	/**
	 * @var \OCA\Integriq\Service\ApprovalService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $approvalService;

	/**
	 * @var EngineFlowRunnerInterface|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $engineFlowRunner;

	/**
	 * The credential bridge: names the consumer an endpoint's authentication resolved.
	 *
	 * @var OpenRegisterCredentialBridge|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $authService;

	/**
	 * @var \OCA\Integriq\Service\ConsumerScopeService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $consumerScopeService;

	/**
	 * The OpenRegister schema mapper the subject under test actually holds.
	 *
	 * Kept as a property because ADR-083 rule 1 made this a CONSTRUCTOR
	 * dependency: the subject no longer resolves it through the PSR container,
	 * so configuring a container double reaches nothing and the injected mapper
	 * answers `null` from its unconfigured default. Any test that needs a schema
	 * back from `find()` must configure THIS instance.
	 *
	 * @var \OCA\OpenRegister\Db\SchemaMapper|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $schemaMapper;

	/**
	 * The call engine double.
	 *
	 * @var CallService&\PHPUnit\Framework\MockObject\MockObject
	 */
	private $callService;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->orObjectService = ObjectServiceMockBuilder::make($this);

		$this->objectService = $this->createMock(ObjectService::class);
		$callService = $this->createMock(CallService::class);
		$this->callService = $callService;
		$logger = $this->createMock(LoggerInterface::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->urlGenerator->method('getBaseUrl')->willReturn('https://example.org');
		$urlGenerator = $this->urlGenerator;
		$mappingService = $this->createMock(MappingService::class);
		$config = $this->createMock(IConfig::class);
		$appConfig = $this->createMock(IAppConfig::class);
		$storageService = $this->createMock(StorageService::class);
		$authService = $this->createMock(OpenRegisterCredentialBridge::class);
		$this->authService = $authService;
		$this->container = $this->createMock(ContainerInterface::class);
		$container = $this->container;
		$syncService = $this->createMock(SynchronizationService::class);
		$ruleService = $this->createMock(RuleService::class);
		$signatureService = new \OCA\Integriq\Service\WebhookSignatureService($logger);
		$rateLimitService = $this->createMock(\OCA\Integriq\Service\RateLimit\InboundRateLimitService::class);
		$compositeFanoutRule = new CompositeFanoutRule($this->orObjectService, $logger);
		$referenceNumberRule = new ReferenceNumberRule();
		$avgBsnPolicyRule = new AvgBsnPolicyRule();
		$this->approvalService = $this->createMock(\OCA\Integriq\Service\ApprovalService::class);
		$approvalService = $this->approvalService;
		$this->engineFlowRunner = $this->createMock(EngineFlowRunnerInterface::class);
		$engineFlowRunner = $this->engineFlowRunner;

		// Source-scope enforcement (REQ-CON-SCOPE-001) is exercised by
		// ConsumerScopeServiceTest + EndpointServiceConsumerScopeTest. Here it
		// defaults to "allowed" so these tests keep asserting the behaviour they
		// were written for; a bare mock would return false and 403 everything.
		$this->consumerScopeService = $this->createMock(\OCA\Integriq\Service\ConsumerScopeService::class);
		$this->consumerScopeService->method('isAllowed')->willReturn(true);

		// EndpointService constructor signature (20 args, no $appConfig):
		//   objectService, callService, logger, urlGenerator, mappingService,
		//   orObjectService, config, storageService, authorizationService,
		//   container, synchronizationService, ruleService, webhookSignatureService,
		//   rateLimitService, compositeFanoutRule, referentienummerRule, avgBsnPolicyRule,
		//   approvalService (hitl-approval-rule-action), requestId
		//   (flow-workflowengine-integration — triggerFromFlow()'s synthetic request),
		//   engineFlowRunner (visual-flow-orchestration: the `flow` rule action type).
		// The previous version slipped $appConfig into position 8 which made
		// $storageService land on $authService — a pre-existing test bug
		// surfaced once #1015 unblocked the suite from crashing in setUp.
		unset($appConfig);
		$requestId = $this->createMock(IRequestId::class);
		// ADR-083 rule 1: the OpenRegister schema mapper and file service are
		// constructor-injected rather than pulled from the PSR container, so they
		// are explicit here too.
		$this->schemaMapper = $this->createMock(\OCA\OpenRegister\Db\SchemaMapper::class);
		$orFileService = $this->createMock(\OCA\OpenRegister\Service\FileService::class);
		$this->service = new EndpointService(
			$this->objectService,
			$callService,
			$logger,
			$urlGenerator,
			$mappingService,
			$this->orObjectService,
			$config,
			$storageService,
			$authService,
			$container,
			$syncService,
			$ruleService,
			$signatureService,
			$rateLimitService,
			$compositeFanoutRule,
			$referenceNumberRule,
			$avgBsnPolicyRule,
			$approvalService,
			$requestId,
			$engineFlowRunner,
			$this->consumerScopeService,
			$this->schemaMapper,
			$orFileService,
		);
	}//end setUp()

	/**
	 * Test that the constructor instantiates EndpointService without errors.
	 *
	 * @return void
	 */
	public function testConstructorWiresDependencies(): void {
		$this->assertInstanceOf(EndpointService::class, $this->service);
	}//end testConstructorWiresDependencies()

	/**
	 * Test that handleRequest returns a Response instead of throwing when the target object is missing.
	 *
	 * This is the regression guard for #1015: with the OR service returning
	 * null from find(), the request must still come back as a Response rather
	 * than escaping as an exception.
	 *
	 * It deliberately does NOT assert a status code. The previous name claimed
	 * a 404, and handleRequest() has no path that produces one here — the only
	 * 404s in EndpointService are raised inside getObjects() when find() throws
	 * DoesNotExistException, which a null return never reaches. A name that
	 * asserts a status the body never checks is the shape that makes a suite
	 * read greener than it is; the 404 branches of getObjects() are genuinely
	 * unit-uncovered and are not covered by this test under either name.
	 *
	 * @return void
	 */
	public function testHandleRequestReturnsAResponseWhenTheTargetObjectIsMissing(): void {
		// Arrange
		$this->orObjectService->method('find')->willReturn(null);

		$endpointEntity = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'method' => 'GET',
				'path' => '/test/path',
				'targetType' => 'register',
			],
			'endpoint-uuid-1'
		);

		$request = $this->createMock(\OCP\IRequest::class);
		$request->method('getMethod')->willReturn('GET');
		$request->method('getParams')->willReturn([]);
		$request->method('getHeader')->willReturn('');

		// Act
		$response = $this->service->handleRequest($endpointEntity, $request, '/test/path');

		// Assert — should return a response, not throw
		$this->assertInstanceOf(\OCP\AppFramework\Http\Response::class, $response);
	}//end testHandleRequestReturnsAResponseWhenTheTargetObjectIsMissing()

	/**
	 * Test handleRequest returns a response for an endpoint with proxy targetType.
	 *
	 * @return void
	 */
	public function testHandleRequestWithProxyTargetTypeReturnsResponse(): void {
		// Arrange — source found by OR, but callService is mocked
		$sourceEntity = ObjectServiceMockBuilder::objectEntity(
			$this,
			['isEnabled' => false, 'location' => 'https://example.com'],
			'source-uuid-1'
		);

		$this->orObjectService->method('find')->willReturn($sourceEntity);

		$endpointEntity = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'method' => 'GET',
				'path' => '/api/proxy',
				'targetType' => 'api',
				'sourceId' => 'source-uuid-1',
			],
			'endpoint-uuid-2'
		);

		$request = $this->createMock(\OCP\IRequest::class);
		$request->method('getMethod')->willReturn('GET');
		$request->method('getParams')->willReturn([]);
		$request->method('getHeader')->willReturn('');

		// Act
		$response = $this->service->handleRequest($endpointEntity, $request, '/api/proxy');

		// Assert
		$this->assertInstanceOf(\OCP\AppFramework\Http\Response::class, $response);
	}//end testHandleRequestWithProxyTargetTypeReturnsResponse()

	/**
	 * An endpoint with targets is routed: when its only target's breaker is open
	 * it answers 503 naming the group, and the call engine is never called.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-gateway-upstream-routing/specs/endpoint-runtime/spec.md#requirement-a-target-that-is-down-is-skipped-req-uprt-002
	 */
	public function testAnEndpointWithTargetsIsRoutedAndAnswers503WhenNoneIsHealthy(): void {
		$down = ObjectServiceMockBuilder::objectEntity(
			$this,
			['location' => 'https://example.com', 'circuitBreakerState' => 'open', 'circuitBreakerOpenedAt' => time()],
			'source-down'
		);
		$this->orObjectService->method('find')->willReturn($down);
		$this->callService->expects($this->never())->method('call');

		$endpointEntity = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'method' => 'GET',
				'path' => '/api/routed',
				'targetType' => 'api',
				'targets' => [['source' => 'source-down', 'weight' => 1]],
			],
			'endpoint-routed'
		);

		$request = $this->createMock(\OCP\IRequest::class);
		$request->method('getMethod')->willReturn('GET');
		$request->method('getParams')->willReturn([]);
		$request->method('getHeader')->willReturn('');

		$response = $this->service->handleRequest($endpointEntity, $request, '/api/routed');

		$this->assertSame(503, $response->getStatus());
		$this->assertSame('', $response->getData()['group']);
	}//end testAnEndpointWithTargetsIsRoutedAndAnswers503WhenNoneIsHealthy()

	/**
	 * Test that generateEndpointUrl returns a string (does not throw) for a valid schema mapper mock.
	 *
	 * @return void
	 */
	public function testGenerateEndpointUrlReturnsString(): void {
		// Arrange — supply register+schema directly to skip the
		// ObjectService::getOpenRegisters()->getMapper(...) lookup path.
		// That path requires a deeper mock graph than the test originally
		// provided and was crashing once #1015 unblocked the suite.
		$schemaMapper = $this->createMock(\OCA\OpenRegister\Db\SchemaMapper::class);

		// Act
		$url = $this->service->generateEndpointUrl(
			id: 'endpoint-id-1',
			schemaMapper: $schemaMapper,
			register: 1,
			schema: 1,
		);

		// Assert
		$this->assertIsString($url);
	}//end testGenerateEndpointUrlReturnsString()

	/**
	 * A rule pipeline run over the given rule, as dispatchEndpointRule() hands it to a rule processor.
	 *
	 * @param \OCA\OpenRegister\Db\ObjectEntity           $rule      The rule.
	 * @param string|null                                $objectId  The object id.
	 * @param \OCA\OpenRegister\Db\ObjectEntity|null      $endpoint  The endpoint.
	 * @param \OCA\Integriq\Service\Helper\FlowToken|null $flowToken The flow token.
	 * @param string                                     $timing    The timing.
	 *
	 * @return EndpointRuleDispatch
	 */
	private function ruleRun(
		\OCA\OpenRegister\Db\ObjectEntity $rule,
		?string $objectId = null,
		?\OCA\OpenRegister\Db\ObjectEntity $endpoint = null,
		?\OCA\Integriq\Service\Helper\FlowToken $flowToken = null,
		string $timing = 'before',
	): EndpointRuleDispatch {
		$run = new EndpointRuleDispatch();
		$run->rule = $rule;
		$run->objectId = $objectId;
		$run->endpoint = ($endpoint ?? ObjectServiceMockBuilder::objectEntity($this, [], 'endpoint-1'));
		$run->flowToken = $flowToken;
		$run->timing = $timing;
		return $run;
	}//end ruleRun()

	/**
	 * Test that locking rules keep the OpenRegister lock payload shape.
	 *
	 * @return void
	 */
	public function testProcessLockingRuleReturnsLockPayloadArray(): void {
		$openRegisters = ObjectServiceMockBuilder::make($this);
		$openRegisters->method('lockObject')->willReturn(['locked' => true, 'process' => 'test-process']);
		$this->objectService->method('getOpenRegisters')->willReturn($openRegisters);

		$rule = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['locking' => ['action' => 'lock', 'duration' => 60]]],
			'rule-lock'
		);

		$method = new \ReflectionMethod(EndpointService::class, 'processLockingRule');
		$method->setAccessible(true);

		$result = $method->invoke($this->service, $this->ruleRun(rule: $rule, objectId: 'object-uuid'), ['body' => []]);

		$this->assertSame(['locked' => true, 'process' => 'test-process'], $result['body']);
	}//end testProcessLockingRuleReturnsLockPayloadArray()

	/**
	 * Test that unlock boolean results are normalised to an object-shaped body.
	 *
	 * @return void
	 */
	public function testProcessLockingRuleNormalisesUnlockBoolean(): void {
		$openRegisters = ObjectServiceMockBuilder::make($this);
		$openRegisters->method('unlockObject')->willReturn(true);
		$this->objectService->method('getOpenRegisters')->willReturn($openRegisters);

		$rule = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['locking' => ['action' => 'unlock']]],
			'rule-unlock'
		);

		$method = new \ReflectionMethod(EndpointService::class, 'processLockingRule');
		$method->setAccessible(true);

		$result = $method->invoke($this->service, $this->ruleRun(rule: $rule, objectId: 'object-uuid'), ['body' => []]);

		$this->assertSame(['unlocked' => true], $result['body']);
	}//end testProcessLockingRuleNormalisesUnlockBoolean()

	/**
	 * A `before`-timing approval rule suspends the pipeline via
	 * ApprovalService::suspend() and returns a 202 JSONResponse carrying the
	 * approval_request id + status URL — rule-pipeline REQ-RULE-008 / TC-1.
	 *
	 * @return void
	 */
	public function testProcessApprovalRuleBeforeSuspendsWith202(): void {
		$created = ObjectServiceMockBuilder::objectEntity($this, ['status' => 'pending'], 'approval-created');
		$this->approvalService->expects($this->once())->method('suspend')->willReturn($created);
		$this->urlGenerator->method('linkToRouteAbsolute')->willReturn('https://example.org/apps/integriq/api/approvals/approval-created');

		$endpoint = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'WOO Publish'], 'endpoint-1');
		$rule = ObjectServiceMockBuilder::objectEntity($this, ['order' => 20, 'configuration' => ['approval' => ['approverGroup' => 'woo-approvers']]], 'rule-1');
		$flowToken = new \OCA\Integriq\Service\Helper\FlowToken();

		$method = new \ReflectionMethod(EndpointService::class, 'processApprovalRule');
		$method->setAccessible(true);

		$result = $method->invoke($this->service, $this->ruleRun(rule: $rule, endpoint: $endpoint, flowToken: $flowToken, timing: 'before'));

		$this->assertInstanceOf(\OCP\AppFramework\Http\JSONResponse::class, $result);
		$this->assertSame(202, $result->getStatus());
		$data = $result->getData();
		$this->assertSame('pending_approval', $data['status']);
		$this->assertSame('approval-created', $data['approvalRequestId']);
	}//end testProcessApprovalRuleBeforeSuspendsWith202()

	/**
	 * An approval rule reaching the dispatch during an `after` phase is
	 * rejected as invalid configuration (no suspension attempted) —
	 * rule-pipeline REQ-RULE-008 / approval-workflow REQ-001 / TC-3.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#scenario-an-approval-rule-configured-for-the-after-phase-never-dispatches
	 *
	 * @return void
	 */
	public function testProcessApprovalRuleAfterThrows(): void {
		$this->approvalService->expects($this->never())->method('suspend');

		$endpoint = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'WOO Publish'], 'endpoint-1');
		$rule = ObjectServiceMockBuilder::objectEntity($this, ['order' => 20, 'timing' => 'after', 'configuration' => ['approval' => []]], 'rule-1');
		$flowToken = new \OCA\Integriq\Service\Helper\FlowToken();

		$method = new \ReflectionMethod(EndpointService::class, 'processApprovalRule');
		$method->setAccessible(true);

		$this->expectException(\Exception::class);
		$method->invoke($this->service, $this->ruleRun(rule: $rule, endpoint: $endpoint, flowToken: $flowToken, timing: 'after'));
	}//end testProcessApprovalRuleAfterThrows()

	/**
	 * Run the private processFlowRule() on a rule naming flow-1.
	 *
	 * @param array $data          The pipeline data.
	 * @param bool  $authenticated Whether the endpoint's authentication resolved a consumer.
	 *
	 * @return array|\OCP\AppFramework\Http\JSONResponse
	 */
	private function processFlowRule(array $data, bool $authenticated=true): array|\OCP\AppFramework\Http\JSONResponse {
		$consumer = null;
		if ($authenticated === true) {
			$consumer = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'Planning'], 'consumer-1');
		}

		$this->authService->method('getResolvedConsumer')->willReturn($consumer);
		$rule = ObjectServiceMockBuilder::objectEntity($this, ['order' => 20, 'configuration' => ['flow' => 'flow-1']], 'rule-1');

		$method = new \ReflectionMethod(EndpointService::class, 'processFlowRule');
		$method->setAccessible(true);

		return $method->invoke($this->service, $rule, $data);
	}//end processFlowRule()

	/**
	 * A `flow` rule runs the flow on OpenRegister's engine as the session user
	 * (the authenticated consumer), with the pipeline's $data as the subject,
	 * and returns $data unmodified when the run answers 200 (rule-pipeline
	 * REQ-RULE-009 / TC-16; retire-integriq-flow-schema 3.2).
	 *
	 * @spec openspec/changes/archive/2026-12-07-retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 *
	 * @return void
	 */
	public function testProcessFlowRuleRunsAndReturnsDataUnmodified(): void {
		$this->engineFlowRunner->expects($this->once())
			->method('run')
			->with('flow-1', 'endpoint', [], ['foo' => 'bar'])
			->willReturn(['status' => 200, 'data' => ['status' => 'completed']]);

		$this->assertSame(expected: ['foo' => 'bar'], actual: $this->processFlowRule(data: ['foo' => 'bar']));
	}//end testProcessFlowRuleRunsAndReturnsDataUnmodified()

	/**
	 * A `flow` rule whose condition is false for this request never asks the
	 * engine, and the pipeline goes on to the next rule, which does run.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#scenario-a-flow-rules-conditions-gate-whether-the-flow-runs
	 *
	 * @return void
	 */
	public function testAFlowRulesConditionsGateWhetherTheFlowRuns(): void {
		$consumer = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'Planning'], 'consumer-1');
		$this->authService->method('getResolvedConsumer')->willReturn($consumer);

		$gated = ObjectServiceMockBuilder::objectEntity(
			$this,
			['order' => 20, 'name' => 'Gated flow', 'type' => 'flow', 'timing' => 'before', 'conditions' => ['==' => [1, 2]], 'configuration' => ['flow' => 'flow-gated']],
			'rule-gated'
		);
		$next = ObjectServiceMockBuilder::objectEntity(
			$this,
			['order' => 30, 'name' => 'Next flow', 'type' => 'flow', 'timing' => 'before', 'configuration' => ['flow' => 'flow-next']],
			'rule-next'
		);
		$this->orObjectService->method('find')->willReturnCallback(
			static function (string $id, ...$rest) use ($gated, $next) {
				unset($rest);
				return match ($id) {
					'rule-gated' => $gated,
					'rule-next' => $next,
					default => null,
				};
			}
		);

		$ran = [];
		$this->engineFlowRunner->method('run')->willReturnCallback(
			function (string $flowId) use (&$ran): array {
				$ran[] = $flowId;
				return ['status' => 200, 'data' => ['status' => 'completed']];
			}
		);

		$endpoint = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'ep', 'rules' => ['rule-gated', 'rule-next']], 'endpoint-flow-gate');
		$method = new \ReflectionMethod(EndpointService::class, 'processRules');
		$method->setAccessible(true);
		$rulesRun = \OCA\Integriq\Service\EndpointRuleDispatch::forRun(endpoint: $endpoint, request: $this->createMock(\OCP\IRequest::class), timing: 'before');
		$rulesRun->flowToken = new \OCA\Integriq\Service\Helper\FlowToken();
		$method->invoke($this->service, $rulesRun, ['parameters' => [], 'headers' => [], 'path' => '/x', 'method' => 'POST', 'body' => []]);

		$this->assertSame(['flow-next'], $ran, 'The gated flow never runs; the next rule still does.');

	}//end testAFlowRulesConditionsGateWhetherTheFlowRuns()

	/**
	 * A `flow` rule whose conditions pass triggers its flow mid-pipeline, and the
	 * rules before and after it still run in their order (rule-pipeline REQ-RULE-009).
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#scenario-a-flow-rule-triggers-a-flow-run-mid-pipeline
	 *
	 * @return void
	 */
	public function testAFlowRuleTriggersItsFlowMidPipelineInOrder(): void {
		$consumer = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'Planning'], 'consumer-1');
		$this->authService->method('getResolvedConsumer')->willReturn($consumer);

		$rules = [
			'rule-first' => ObjectServiceMockBuilder::objectEntity(
				$this,
				['order' => 10, 'name' => 'First flow', 'type' => 'flow', 'timing' => 'before', 'configuration' => ['flow' => 'flow-first']],
				'rule-first'
			),
			'rule-middle' => ObjectServiceMockBuilder::objectEntity(
				$this,
				['order' => 20, 'name' => 'Middle flow', 'type' => 'flow', 'timing' => 'before', 'conditions' => ['==' => [1, 1]], 'configuration' => ['flow' => 'flow-middle']],
				'rule-middle'
			),
			'rule-last' => ObjectServiceMockBuilder::objectEntity(
				$this,
				['order' => 30, 'name' => 'Last flow', 'type' => 'flow', 'timing' => 'before', 'configuration' => ['flow' => 'flow-last']],
				'rule-last'
			),
		];
		$this->orObjectService->method('find')->willReturnCallback(
			static function (string $id, ...$rest) use ($rules) {
				unset($rest);
				return $rules[$id] ?? null;
			}
		);

		$ran = [];
		$this->engineFlowRunner->method('run')->willReturnCallback(
			function (string $flowId) use (&$ran): array {
				$ran[] = $flowId;
				return ['status' => 200, 'data' => ['status' => 'completed']];
			}
		);

		$endpoint = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'ep', 'rules' => ['rule-last', 'rule-first', 'rule-middle']], 'endpoint-flow-mid');
		$method = new \ReflectionMethod(EndpointService::class, 'processRules');
		$method->setAccessible(true);
		$rulesRun = \OCA\Integriq\Service\EndpointRuleDispatch::forRun(endpoint: $endpoint, request: $this->createMock(\OCP\IRequest::class), timing: 'before');
		$rulesRun->flowToken = new \OCA\Integriq\Service\Helper\FlowToken();
		$method->invoke($this->service, $rulesRun, ['parameters' => [], 'headers' => [], 'path' => '/x', 'method' => 'POST', 'body' => []]);

		$this->assertSame(['flow-first', 'flow-middle', 'flow-last'], $ran, 'The passing flow rule runs its flow between its neighbours, in rule order.');
	}//end testAFlowRuleTriggersItsFlowMidPipelineInOrder()

	/**
	 * An anonymous call to an endpoint with a `flow` rule is refused with a 401
	 * and the engine is never asked, so no run starts (rule-pipeline REQ-RULE-009;
	 * buildiq REQ-BQTR-003 'a call without the key does nothing').
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-flow-rule-action-type-triggers-a-flow-run-req-rule-009
	 * @spec openspec/specs/rule-pipeline/spec.md#scenario-an-anonymous-call-starts-no-flow-run
	 *
	 * @return void
	 */
	public function testProcessFlowRuleRefusesAnAnonymousCallWithoutRunning(): void {
		$this->engineFlowRunner->expects($this->never())->method('run');
		$this->container->method('get')->willThrowException(new \RuntimeException('no session'));

		$result = $this->processFlowRule(data: ['foo' => 'bar'], authenticated: false);

		$this->assertInstanceOf(expected: \OCP\AppFramework\Http\JSONResponse::class, actual: $result);
		$this->assertSame(expected: 401, actual: $result->getStatus());
		$this->assertSame(expected: 'unauthorized', actual: $result->getData()['error']);
	}//end testProcessFlowRuleRefusesAnAnonymousCallWithoutRunning()

	/**
	 * A call carrying a consumer's key in its Authorization header resolves
	 * that consumer, so the flow runs without a separate authentication rule.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-flow-rule-action-type-triggers-a-flow-run-req-rule-009
	 * @spec openspec/specs/rule-pipeline/spec.md#scenario-a-consumers-key-in-the-call-runs-the-flow-as-that-consumer
	 *
	 * @return void
	 */
	public function testProcessFlowRuleResolvesTheConsumerFromItsKey(): void {
		$this->container->method('get')->willThrowException(new \RuntimeException('no session'));
		$this->authService->expects($this->once())->method('authorizeApiKey')->with('key-123', []);
		$this->engineFlowRunner->expects($this->once())
			->method('run')
			->willReturn(['status' => 200, 'data' => ['status' => 'completed']]);

		$data = ['headers' => ['Authorization' => ['key-123']]];
		$this->assertSame(expected: $data, actual: $this->processFlowRule(data: $data, authenticated: false));
	}//end testProcessFlowRuleResolvesTheConsumerFromItsKey()

	/**
	 * A key no consumer holds is refused with a 401 and no run starts.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-flow-rule-action-type-triggers-a-flow-run-req-rule-009
	 * @spec openspec/specs/rule-pipeline/spec.md#scenario-a-consumers-key-in-the-call-runs-the-flow-as-that-consumer
	 *
	 * @return void
	 */
	public function testProcessFlowRuleRefusesAnUnknownKeyWithoutRunning(): void {
		$this->container->method('get')->willThrowException(new \RuntimeException('no session'));
		$this->authService->method('authorizeApiKey')
			->willThrowException(new \OCA\Integriq\Exception\AuthenticationException(message: 'Invalid API key', details: []));
		$this->engineFlowRunner->expects($this->never())->method('run');

		$result = $this->processFlowRule(data: ['headers' => ['authorization' => 'wrong']], authenticated: false);

		$this->assertSame(expected: 401, actual: $result->getStatus());
		$this->assertSame(expected: 'Invalid API key', actual: $result->getData()['error']);
	}//end testProcessFlowRuleRefusesAnUnknownKeyWithoutRunning()

	/**
	 * A signed-in session user without a resolved consumer may still run the
	 * flow: the engine decides whether it is theirs to run.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-flow-rule-action-type-triggers-a-flow-run-req-rule-009
	 *
	 * @return void
	 */
	public function testProcessFlowRuleRunsForASessionUser(): void {
		$user = $this->createMock(\OCP\IUser::class);
		$session = $this->createMock(\OCP\IUserSession::class);
		$session->method('getUser')->willReturn($user);
		// The only container lookup on this path is the user session.
		$this->container->method('get')->willReturn($session);
		$this->engineFlowRunner->expects($this->once())
			->method('run')
			->willReturn(['status' => 200, 'data' => ['status' => 'completed']]);

		$this->assertSame(expected: ['foo' => 'bar'], actual: $this->processFlowRule(data: ['foo' => 'bar'], authenticated: false));
	}//end testProcessFlowRuleRunsForASessionUser()

	/**
	 * An endpoint without a target whose `flow` rule ran answers 200 with the
	 * run's outcome instead of the no-target error; without a run the error
	 * stands (endpoint-runtime, buildiq REQ-BQTR-003 'a webhook starts the flow').
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-an-endpoint-that-only-starts-a-flow-answers-the-run
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-endpoint-with-no-target-raises-an-error
	 *
	 * @return void
	 */
	public function testAnEndpointThatOnlyStartsAFlowAnswersTheRun(): void {
		$endpoint = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'Webhook', 'rules' => ['rule-1']], 'endpoint-1');
		$request = $this->createMock(\OCP\IRequest::class);
		$method = new \ReflectionMethod(EndpointService::class, 'dispatchAfterBeforeRules');
		$ran = new \ReflectionProperty(EndpointService::class, 'flowRuleRan');
		$ruleResult = ['body' => ['_parameters' => [], '_method' => 'POST', '_headers' => []]];

		$ran->setValue($this->service, false);
		try {
			$method->invoke($this->service, $endpoint, $request, '', new \OCA\Integriq\Service\Helper\FlowToken(), new \OCA\Integriq\Service\Endpoint\RuleOutcome(ruleResult: $ruleResult, enforceRateLimit: false));
			$this->fail(message: 'An endpoint without a target and without a flow run must still be refused');
		} catch (\Exception $exception) {
			$this->assertSame(expected: 'Endpoint must specify either a schema or source connection', actual: $exception->getMessage());
		}

		$ran->setValue($this->service, true);
		$response = $method->invoke($this->service, $endpoint, $request, '', new \OCA\Integriq\Service\Helper\FlowToken(), new \OCA\Integriq\Service\Endpoint\RuleOutcome(ruleResult: $ruleResult, enforceRateLimit: false));

		$this->assertSame(expected: 200, actual: $response->getStatus());
		$this->assertSame(expected: ['status' => 'completed'], actual: $response->getData());
	}//end testAnEndpointThatOnlyStartsAFlowAnswersTheRun()

	/**
	 * A `flow` rule whose run ends `stopped`/`dead_letter`/`failed` surfaces
	 * as a rule-pipeline failure (an Exception) naming the status;
	 * see rule-pipeline REQ-RULE-009.
	 *
	 * @return void
	 */
	public function testProcessFlowRuleThrowsWhenFlowRunFails(): void {
		$this->engineFlowRunner->method('run')->willReturn(['status' => 500, 'data' => ['uuid' => 'run-1', 'status' => 'stopped']]);

		$this->expectException(exception: \Exception::class);
		$this->expectExceptionMessage(message: 'flow run ended with status "stopped"');
		$this->processFlowRule(data: ['foo' => 'bar']);
	}//end testProcessFlowRuleThrowsWhenFlowRunFails()

	/**
	 * The engine's refusal (no authenticated consumer to run as, not theirs to
	 * run) is a rule failure carrying the engine's reason; no system context.
	 *
	 * @spec openspec/changes/archive/2026-12-07-retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 *
	 * @return void
	 */
	public function testProcessFlowRuleThrowsWhenTheEngineRefuses(): void {
		$this->engineFlowRunner->method('run')
			->willReturn(['status' => 422, 'data' => ['error' => 'Nobody to run as'], 'reason' => 'Nobody to run as']);

		$this->expectException(exception: \Exception::class);
		$this->expectExceptionMessage(message: 'flow rule: flow run refused: Nobody to run as');
		$this->processFlowRule(data: []);
	}//end testProcessFlowRuleThrowsWhenTheEngineRefuses()

	/**
	 * A flow neither the engine nor the legacy store has is a configuration error naming it.
	 *
	 * @return void
	 */
	public function testProcessFlowRuleThrowsWhenTheFlowIsUnknown(): void {
		$this->engineFlowRunner->method('run')->willReturn(['status' => 404, 'data' => ['error' => 'Flow not found']]);

		$this->expectException(exception: \Exception::class);
		$this->expectExceptionMessage(message: 'referenced flow not found: flow-1');
		$this->processFlowRule(data: []);
	}//end testProcessFlowRuleThrowsWhenTheFlowIsUnknown()

	/**
	 * A `flow` rule with no `configuration.flow` is a configuration error —
	 * throws before ever calling the flow engine.
	 *
	 * @return void
	 */
	public function testProcessFlowRuleThrowsWithoutConfiguredFlow(): void {
		$this->engineFlowRunner->expects($this->never())->method('run');

		$rule = ObjectServiceMockBuilder::objectEntity($this, ['order' => 20, 'configuration' => []], 'rule-1');

		$method = new \ReflectionMethod(EndpointService::class, 'processFlowRule');
		$method->setAccessible(true);

		$this->expectException(\Exception::class);
		$method->invoke($this->service, $rule, ['foo' => 'bar']);
	}//end testProcessFlowRuleThrowsWithoutConfiguredFlow()

	/**
	 * A `javascript` rule that still exists fails when it runs, saying integriq
	 * runs no scripts. It used to return its input unchanged, a rule that
	 * silently did nothing (gateway-endpoint-transform-and-plugins REQ-GTP-003).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-a-javascript-rule-is-refused-req-gtp-003
	 */
	public function testAJavaScriptRuleIsRefusedWhenItRuns(): void {
		$rule = ObjectServiceMockBuilder::objectEntity(
			$this,
			['name' => 'Oud script', 'type' => 'javascript', 'configuration' => ['javascript' => 'return data;']],
			'rule-js'
		);

		$method = new \ReflectionMethod(EndpointService::class, 'processJavaScriptRule');
		$method->setAccessible(true);

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Integriq runs no scripts');
		$method->invoke($this->service, $rule, ['body' => ['a' => 1]]);
	}//end testAJavaScriptRuleIsRefusedWhenItRuns()

	/**
	 * renderSelfUrlAndHal stamps an absolute `url` self-link built from the endpoint's own path.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-emitted-resource-carries-an-absolute-self-url
	 *
	 * @return void
	 */
	public function testRenderSelfUrlAndHalStampsAbsoluteSelfLink(): void {
		$endpoint = ObjectServiceMockBuilder::objectEntity(
			$this,
			['endpoint' => 'klantinteracties/klantcontacten'],
			'endpoint-uuid'
		);

		$result = $this->service->renderSelfUrlAndHal(['id' => 'resource-1', 'onderwerp' => 'x'], $endpoint);

		$this->assertSame('https://example.org/apps/integriq/api/endpoint/klantinteracties/klantcontacten/resource-1', $result['url']);
		$this->assertSame($result['url'], $result['_links']['self']['href']);
	}//end testRenderSelfUrlAndHalStampsAbsoluteSelfLink()

	/**
	 * renderSelfUrlAndHal links a related object embedded in the resource to its own absolute URL.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-hal-links-reflect-the-resource-and-its-relations
	 *
	 * @return void
	 */
	public function testRenderSelfUrlAndHalLinksEmbeddedRelationsToAbsoluteUrls(): void {
		$endpoint = ObjectServiceMockBuilder::objectEntity(
			$this,
			['endpoint' => 'klantinteracties/klantcontacten'],
			'endpoint-uuid'
		);

		$result = $this->service->renderSelfUrlAndHal(
			['id' => 'resource-1', 'actor' => ['uuid' => 'actor-9', 'naam' => 'Jan'], 'onderwerp' => 'x'],
			$endpoint
		);

		$base = 'https://example.org/apps/integriq/api/endpoint/klantinteracties/klantcontacten';
		$this->assertSame($base . '/resource-1', $result['_links']['self']['href']);
		$this->assertSame($base . '/actor-9', $result['_links']['actor']['href']);
		$this->assertArrayNotHasKey('onderwerp', $result['_links']);
	}//end testRenderSelfUrlAndHalLinksEmbeddedRelationsToAbsoluteUrls()

	/**
	 * renderSelfUrlAndHal renders each host's own base URL (no hard-coded host).
	 *
	 * Constructs a second EndpointService bound to a different IURLGenerator
	 * mock — `urlGenerator` is a constructor-promoted `private readonly`
	 * property, so it cannot be swapped on an already-built instance.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-self-url-is-stable-across-environments
	 *
	 * @return void
	 */
	public function testRenderSelfUrlAndHalReflectsItsOwnHost(): void {
		$endpoint = ObjectServiceMockBuilder::objectEntity($this, ['endpoint' => 'klantinteracties/partijen'], 'endpoint-uuid-2');

		$resultA = $this->service->renderSelfUrlAndHal(['id' => '1'], $endpoint);

		$otherUrlGenerator = $this->createMock(IURLGenerator::class);
		$otherUrlGenerator->method('getBaseUrl')->willReturn('https://other-host.example');

		$logger = $this->createMock(LoggerInterface::class);
		$otherService = new EndpointService(
			$this->objectService,
			$this->createMock(CallService::class),
			$logger,
			$otherUrlGenerator,
			$this->createMock(MappingService::class),
			$this->orObjectService,
			$this->createMock(IConfig::class),
			$this->createMock(StorageService::class),
			$this->createMock(OpenRegisterCredentialBridge::class),
			$this->container,
			$this->createMock(SynchronizationService::class),
			$this->createMock(RuleService::class),
			new \OCA\Integriq\Service\WebhookSignatureService($logger),
			$this->createMock(\OCA\Integriq\Service\RateLimit\InboundRateLimitService::class),
			new CompositeFanoutRule($this->orObjectService, $logger),
			new ReferenceNumberRule(),
			new AvgBsnPolicyRule(),
			$this->createMock(\OCA\Integriq\Service\ApprovalService::class),
			$this->createMock(IRequestId::class),
			$this->createMock(EngineFlowRunnerInterface::class),
			$this->createMock(\OCA\Integriq\Service\ConsumerScopeService::class),
			$this->createMock(\OCA\OpenRegister\Db\SchemaMapper::class),
			$this->createMock(\OCA\OpenRegister\Service\FileService::class),
		);

		$resultB = $otherService->renderSelfUrlAndHal(['id' => '1'], $endpoint);

		$this->assertNotSame($resultA['url'], $resultB['url']);
		$this->assertStringStartsWith('https://other-host.example', $resultB['url']);
	}//end testRenderSelfUrlAndHalReflectsItsOwnHost()

	/**
	 * An OpenRegister ObjectService mock whose getSchema() answers the given id.
	 *
	 * Newer OpenRegister declares getSchema() on ObjectService, older releases
	 * reach it through __call; PHPUnit refuses addMethods() for a declared method
	 * and onlyMethods() for an undeclared one, so pick by what the class has.
	 *
	 * @param integer $schemaId The schema id getSchema() returns.
	 *
	 * @return ORObjectService
	 */
	private function objectServiceWithSchema(int $schemaId): ORObjectService {
		$mapper = $this->getMockBuilder(\OCA\Integriq\Tests\Helpers\MockableWith::type(ORObjectService::class, ['getSchema']))
			->disableOriginalConstructor()
			->onlyMethods(['getSchema'])
			->getMock();
		$mapper->method('getSchema')->willReturn($schemaId);
		return $mapper;
	}//end objectServiceWithSchema()

	/**
	 * checkPutMandatoryFields returns the schema's required fields absent from the PUT body.
	 *
	 * @return void
	 */
	public function testCheckPutMandatoryFieldsReturnsMissingFields(): void {
		$mapper = $this->objectServiceWithSchema(schemaId: 42);

		$schema = new \OCA\OpenRegister\Db\Schema();
		$schema->setRequired(['name', 'email']);
		// Configure the INJECTED mapper, not a container lookup: ADR-083 rule 1
		// moved SchemaMapper into the constructor, so `$this->container` is never
		// consulted here any more and a container stub would leave the subject
		// holding an unconfigured mapper whose find() returns null.
		$this->schemaMapper->method('find')->willReturn($schema);

		$missing = $this->service->checkPutMandatoryFields(['name' => 'x'], $mapper);

		$this->assertSame(['email'], $missing);
	}//end testCheckPutMandatoryFieldsReturnsMissingFields()

	/**
	 * A PUT body that misses a mandatory field is refused with a 400 naming the field,
	 * on an endpoint with PUT/PATCH semantics; an endpoint without them lets the PUT go ahead.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-put-without-a-mandatory-field-is-rejected
	 */
	public function testAPutWithoutAMandatoryFieldIsRejected(): void {
		$schema = new \OCA\OpenRegister\Db\Schema();
		$schema->setRequired(['name', 'email']);
		$this->schemaMapper->method('find')->willReturn($schema);

		$refused = new \OCA\Integriq\Service\EndpointSchemaRequest(
			endpointData: ['putPatchSemantics' => true],
			request: ['parameters' => ['name' => 'x']]
		);
		$refused->mapper = $this->objectServiceWithSchema(schemaId: 42);
		$method = new \ReflectionMethod(EndpointService::class, 'missingPutFieldsResponse');

		$response = $method->invoke($this->service, $refused);

		$this->assertSame(expected: 400, actual: $response->getStatus());
		$this->assertSame(expected: ['error' => 'PUT requires all mandatory fields', 'fields' => ['email']], actual: $response->getData());

		$optedOut = new \OCA\Integriq\Service\EndpointSchemaRequest(
			endpointData: [],
			request: ['parameters' => ['name' => 'x']]
		);
		$optedOut->mapper = $refused->mapper;
		$this->assertNull(actual: $method->invoke($this->service, $optedOut));
	}//end testAPutWithoutAMandatoryFieldIsRejected()

	/**
	 * checkPutMandatoryFields returns an empty list when every required field is present.
	 *
	 * @return void
	 */
	public function testCheckPutMandatoryFieldsReturnsEmptyWhenComplete(): void {
		$mapper = $this->objectServiceWithSchema(schemaId: 42);

		$schema = new \OCA\OpenRegister\Db\Schema();
		$schema->setRequired(['name']);
		// See the sibling test: the subject holds the constructor-injected mapper,
		// so this must configure $this->schemaMapper rather than the container.
		$this->schemaMapper->method('find')->willReturn($schema);

		$missing = $this->service->checkPutMandatoryFields(['name' => 'x'], $mapper);

		$this->assertSame([], $missing);
	}//end testCheckPutMandatoryFieldsReturnsEmptyWhenComplete()

	/**
	 * triggerFromFlow() (flow-workflowengine-integration TC-6) synthesizes a GET
	 * request carrying the given parameters and delegates to the existing
	 * handleRequest() without duplicating any routing/proxy logic — verified via
	 * a partial mock so only handleRequest() is intercepted, real construction of
	 * the synthetic OC\AppFramework\Http\Request stub still runs.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-workflowengine-operations/spec.md#requirement-the-call-endpoint-operations-onevent-must-dispatch-to-endpointservicetriggerfromflow-req-003
	 */
	public function testTriggerFromFlowSynthesizesRequestAndDelegatesToHandleRequest(): void {
		$endpoint = ObjectServiceMockBuilder::objectEntity($this, ['endpoint' => 'test/trigger'], 'endpoint-uuid-flow-1');

		$requestId = $this->createMock(IRequestId::class);
		$requestId->method('getId')->willReturn('req-flow-1');

		$expectedResponse = new \OCP\AppFramework\Http\JSONResponse(['ok' => true]);

		$service = $this->getMockBuilder(EndpointService::class)
			->setConstructorArgs(
				[
					$this->objectService,
					$this->createMock(CallService::class),
					$this->createMock(LoggerInterface::class),
					$this->urlGenerator,
					$this->createMock(MappingService::class),
					$this->orObjectService,
					$this->createMock(IConfig::class),
					$this->createMock(StorageService::class),
					$this->createMock(OpenRegisterCredentialBridge::class),
					$this->container,
					$this->createMock(SynchronizationService::class),
					$this->createMock(RuleService::class),
					new \OCA\Integriq\Service\WebhookSignatureService($this->createMock(LoggerInterface::class)),
					$this->createMock(\OCA\Integriq\Service\RateLimit\InboundRateLimitService::class),
					new CompositeFanoutRule($this->orObjectService, $this->createMock(LoggerInterface::class)),
					new ReferenceNumberRule(),
					new AvgBsnPolicyRule(),
					$this->createMock(\OCA\Integriq\Service\ApprovalService::class),
					$requestId,
					$this->createMock(EngineFlowRunnerInterface::class),
					$this->consumerScopeService,
					// ADR-083 rule 1 additions. This is a setConstructorArgs()
					// ARRAY, not a `new EndpointService(` call, so a sweep for the
					// constructor call site does not reach it — it has to be
					// updated by hand alongside every real construction site.
					$this->createMock(\OCA\OpenRegister\Db\SchemaMapper::class),
					$this->createMock(\OCA\OpenRegister\Service\FileService::class),
				]
			)
			->onlyMethods(['handleRequest'])
			->getMock();

		$service->expects($this->once())
			->method('handleRequest')
			->with(
				$this->identicalTo($endpoint),
				$this->callback(
					static function (\OCP\IRequest $request): bool {
						return $request->getMethod() === 'GET' && $request->getParam('foo') === 'bar';
					}
				),
				''
			)
			->willReturn($expectedResponse);

		$result = $service->triggerFromFlow($endpoint, ['foo' => 'bar']);

		$this->assertSame($expectedResponse, $result);
	}//end testTriggerFromFlowSynthesizesRequestAndDelegatesToHandleRequest()

	/**
	 * When the synthetic request cannot be built, triggerFromFlow() logs it and
	 * answers a 500 problem document instead of throwing, and never reaches
	 * handleRequest().
	 *
	 * @return void
	 */
	public function testTriggerFromFlowAnswersAProblemWhenNoRequestCanBeBuilt(): void {
		if (property_exists(\OC\AppFramework\Http\Request::class, 'failNextConstruction') === false) {
			$this->markTestSkipped('Only the Request stub can be made to fail construction.');
		}

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'WorkflowEngine "Call endpoint" operation could not synthesize a request: constructor changed',
			$this->callback(static fn (array $context): bool => $context['exception'] instanceof \RuntimeException)
		);
		$service = $this->getMockBuilder(EndpointService::class)
			->setConstructorArgs(
				[
					$this->objectService,
					$this->createMock(CallService::class),
					$logger,
					$this->urlGenerator,
					$this->createMock(MappingService::class),
					$this->orObjectService,
					$this->createMock(IConfig::class),
					$this->createMock(StorageService::class),
					$this->createMock(OpenRegisterCredentialBridge::class),
					$this->container,
					$this->createMock(SynchronizationService::class),
					$this->createMock(RuleService::class),
					new \OCA\Integriq\Service\WebhookSignatureService($this->createMock(LoggerInterface::class)),
					$this->createMock(\OCA\Integriq\Service\RateLimit\InboundRateLimitService::class),
					new CompositeFanoutRule($this->orObjectService, $this->createMock(LoggerInterface::class)),
					new ReferenceNumberRule(),
					new AvgBsnPolicyRule(),
					$this->createMock(\OCA\Integriq\Service\ApprovalService::class),
					$this->createMock(IRequestId::class),
					$this->createMock(EngineFlowRunnerInterface::class),
					$this->consumerScopeService,
					$this->createMock(\OCA\OpenRegister\Db\SchemaMapper::class),
					$this->createMock(\OCA\OpenRegister\Service\FileService::class),
				]
			)
			->onlyMethods(['handleRequest'])
			->getMock();
		$service->expects($this->never())->method('handleRequest');
		$endpoint = ObjectServiceMockBuilder::objectEntity($this, ['endpoint' => 'test/trigger'], 'endpoint-uuid-flow-2');

		\OC\AppFramework\Http\Request::$failNextConstruction = new \RuntimeException('constructor changed');
		try {
			$result = $service->triggerFromFlow($endpoint, ['foo' => 'bar']);
		} finally {
			\OC\AppFramework\Http\Request::$failNextConstruction = null;
		}

		$this->assertSame(500, $result->getStatus());
		$this->assertStringContainsString('Unable to synthesize a request for this endpoint trigger', (string)json_encode($result->getData()));
	}//end testTriggerFromFlowAnswersAProblemWhenNoRequestCanBeBuilt()

	/**
	 * Build a dedicated EndpointService instance for the trace-propagation
	 * tests below, with a caller-supplied RuleService mock (so `custom` rule
	 * dispatch is assertable) and container mock (so `save_object`'s OR
	 * write is assertable never-called under dry-run).
	 *
	 * @param \PHPUnit\Framework\MockObject\MockObject $ruleService RuleService mock.
	 * @param \PHPUnit\Framework\MockObject\MockObject $container ContainerInterface mock.
	 * @param \PHPUnit\Framework\MockObject\MockObject|null $mappingService Optional MappingService mock
	 *                                                                      (the `mapping` rule's collaborator).
	 * @param \PHPUnit\Framework\MockObject\MockObject|null $syncService Optional SynchronizationService mock
	 *                                                                   (the `synchronization` rule's collaborator).
	 *
	 * @return EndpointService
	 */
	private function buildServiceForTraceTests($ruleService, $container, $mappingService = null, $syncService = null, $logger = null): EndpointService {
		if ($logger === null) {
			$logger = $this->createMock(LoggerInterface::class);
		}

		if ($mappingService === null) {
			$mappingService = $this->createMock(MappingService::class);
		}

		if ($syncService === null) {
			$syncService = $this->createMock(SynchronizationService::class);
		}

		return new EndpointService(
			$this->objectService,
			$this->createMock(CallService::class),
			$logger,
			$this->urlGenerator,
			$mappingService,
			$this->orObjectService,
			$this->createMock(IConfig::class),
			$this->createMock(StorageService::class),
			$this->createMock(OpenRegisterCredentialBridge::class),
			$container,
			$syncService,
			$ruleService,
			new \OCA\Integriq\Service\WebhookSignatureService($logger),
			$this->createMock(\OCA\Integriq\Service\RateLimit\InboundRateLimitService::class),
			new CompositeFanoutRule($this->orObjectService, $logger),
			new ReferenceNumberRule(),
			new AvgBsnPolicyRule(),
			$this->approvalService,
			$this->createMock(IRequestId::class),
			$this->createMock(EngineFlowRunnerInterface::class),
			$this->consumerScopeService,
			$this->createMock(\OCA\OpenRegister\Db\SchemaMapper::class),
			$this->createMock(\OCA\OpenRegister\Service\FileService::class),
		);
	}//end buildServiceForTraceTests()

	/**
	 * A traced pipeline records one step per evaluated rule, in order,
	 * including a `skipped` status for a rule whose conditions fail —
	 * execution-trace REQ-002, rule-pipeline REQ-RULE-010.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/execution-trace/spec.md#scenario-a-skipped-rule-still-produces-a-step
	 */
	public function testProcessRulesEmitsOrderedStepsIncludingSkipped(): void {
		$ruleService = $this->createMock(RuleService::class);
		// Only the custom rule runs: the skipped rule touches no data.
		$ruleService->expects($this->once())->method('processCustomRule')->willReturn(['body' => ['ok' => true]]);
		$container = $this->createMock(ContainerInterface::class);

		$service = $this->buildServiceForTraceTests($ruleService, $container);

		$endpoint = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'ep', 'rules' => ['rule-skip', 'rule-custom']], 'endpoint-trace-1');

		$skippedRule = ObjectServiceMockBuilder::objectEntity(
			$this,
			['order' => 10, 'name' => 'Skipped rule', 'type' => 'custom', 'timing' => 'before', 'conditions' => ['==' => [1, 2]]],
			'rule-skip'
		);
		$customRule = ObjectServiceMockBuilder::objectEntity(
			$this,
			['order' => 20, 'name' => 'Custom rule', 'type' => 'custom', 'timing' => 'before'],
			'rule-custom'
		);

		$this->orObjectService->method('find')->willReturnCallback(
			static function (string $id, ...$rest) use ($skippedRule, $customRule) {
				$rest = array_slice(LegacyObjectArgs::positional(method: 'find', args: [$id, ...$rest]), 1);
				unset($rest);
				return match ($id) {
					'rule-skip' => $skippedRule,
					'rule-custom' => $customRule,
					default => null,
				};
			}
		);

		$flowToken = new \OCA\Integriq\Service\Helper\FlowToken();
		$trace = new \OCA\Integriq\Service\Helper\ExecutionTraceContext(entryPoint: 'endpoint', entryPointId: 'endpoint-trace-1');

		$method = new \ReflectionMethod(EndpointService::class, 'processRules');
		$method->setAccessible(true);

		$rulesRun = \OCA\Integriq\Service\EndpointRuleDispatch::forRun(endpoint: $endpoint, request: $this->createMock(\OCP\IRequest::class), timing: 'before');
		$rulesRun->flowToken = $flowToken;
		$rulesRun->trace = $trace;
		$method->invoke($service, $rulesRun, ['parameters' => [], 'headers' => [], 'path' => '/x', 'method' => 'GET', 'body' => []]);

		$steps = $trace->getSteps();
		$this->assertCount(2, $steps);
		$this->assertSame(1, $steps[0]['order']);
		$this->assertSame('skipped', $steps[0]['status']);
		$this->assertSame(2, $steps[1]['order']);
		$this->assertSame('success', $steps[1]['status']);
	}//end testProcessRulesEmitsOrderedStepsIncludingSkipped()

	/**
	 * When no ExecutionTraceContext is supplied, processRules() behaves
	 * identically to its pre-existing, untraced behaviour — no step
	 * buffering occurs (there is nothing to assert on since no trace object
	 * exists), and the rule chain still runs to completion — rule-pipeline
	 * REQ-RULE-010 Notes.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#scenario-an-untraced-pipeline-is-unaffected
	 */
	public function testProcessRulesWithoutTraceRunsUnaffected(): void {
		$ruleService = $this->createMock(RuleService::class);
		$ruleService->method('processCustomRule')->willReturn(['body' => ['ok' => true]]);
		$container = $this->createMock(ContainerInterface::class);

		$service = $this->buildServiceForTraceTests($ruleService, $container);

		$endpoint = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'ep', 'rules' => ['rule-custom']], 'endpoint-trace-2');
		$customRule = ObjectServiceMockBuilder::objectEntity(
			$this,
			['order' => 10, 'name' => 'Custom rule', 'type' => 'custom', 'timing' => 'before'],
			'rule-custom'
		);
		$this->orObjectService->method('find')->willReturn($customRule);

		$flowToken = new \OCA\Integriq\Service\Helper\FlowToken();

		$method = new \ReflectionMethod(EndpointService::class, 'processRules');
		$method->setAccessible(true);

		$rulesRun = \OCA\Integriq\Service\EndpointRuleDispatch::forRun(endpoint: $endpoint, request: $this->createMock(\OCP\IRequest::class), timing: 'before');
		$rulesRun->flowToken = $flowToken;
		$result = $method->invoke($service, $rulesRun, ['parameters' => [], 'headers' => [], 'path' => '/x', 'method' => 'GET', 'body' => []]);

		$this->assertIsArray($result);
		$this->assertSame(['ok' => true], $result['body']);
	}//end testProcessRulesWithoutTraceRunsUnaffected()

	/**
	 * A rule that leaves an object (not an array) as the body, as save_object does,
	 * must not make the pipeline throw while it drops the extended input.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function testProcessRulesKeepsObjectBodyWhenLastRuleReplacesIt(): void {
		$savedBody = new \stdClass();
		$ruleService = $this->createMock(RuleService::class);
		$ruleService->method('processCustomRule')->willReturn(['body' => $savedBody]);
		$container = $this->createMock(ContainerInterface::class);

		$service = $this->buildServiceForTraceTests($ruleService, $container);

		$endpoint = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'ep', 'rules' => ['rule-custom']], 'endpoint-trace-2b');
		$customRule = ObjectServiceMockBuilder::objectEntity(
			$this,
			['order' => 10, 'name' => 'Custom rule', 'type' => 'custom', 'timing' => 'before'],
			'rule-custom'
		);
		$this->orObjectService->method('find')->willReturn($customRule);

		$method = new \ReflectionMethod(EndpointService::class, 'processRules');
		$method->setAccessible(true);

		$rulesRun = \OCA\Integriq\Service\EndpointRuleDispatch::forRun(endpoint: $endpoint, request: $this->createMock(\OCP\IRequest::class), timing: 'before');
		$rulesRun->flowToken = new \OCA\Integriq\Service\Helper\FlowToken();
		$result = $method->invoke($service, $rulesRun, ['parameters' => [], 'headers' => [], 'path' => '/x', 'method' => 'GET', 'body' => []]);

		$this->assertIsArray($result);
		$this->assertSame($savedBody, $result['body']);
	}//end testProcessRulesKeepsObjectBodyWhenLastRuleReplacesIt()

	/**
	 * Under a dry-run replay, a `save_object` rule does NOT perform its
	 * write — the OpenRegister ObjectService is never resolved from the
	 * container — and the recorded step carries `status: 'skipped_dry_run'`
	 * — rule-pipeline REQ-RULE-011.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/execution-trace/spec.md#scenario-a-dry-run-replay-of-an-endpoint-entrypoint-trace-skips-write-rules
	 * @spec openspec/specs/rule-pipeline/spec.md#scenario-dryrun-suppresses-a-save-object-rule-s-write
	 */
	public function testProcessRulesDryRunSuppressesSaveObjectWrite(): void {
		$ruleService = $this->createMock(RuleService::class);
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->never())->method('get');

		$service = $this->buildServiceForTraceTests($ruleService, $container);

		$endpoint = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'ep', 'rules' => ['rule-save']], 'endpoint-trace-3');
		$saveRule = ObjectServiceMockBuilder::objectEntity(
			$this,
			['order' => 10, 'name' => 'Save object', 'type' => 'save_object', 'timing' => 'before', 'configuration' => ['save_object' => ['register' => 'integriq', 'schema' => 'x']]],
			'rule-save'
		);
		$this->orObjectService->method('find')->willReturn($saveRule);

		$flowToken = new \OCA\Integriq\Service\Helper\FlowToken();
		$trace = new \OCA\Integriq\Service\Helper\ExecutionTraceContext(entryPoint: 'endpoint', entryPointId: 'endpoint-trace-3');

		$method = new \ReflectionMethod(EndpointService::class, 'processRules');
		$method->setAccessible(true);

		$rulesRun = \OCA\Integriq\Service\EndpointRuleDispatch::forRun(endpoint: $endpoint, request: $this->createMock(\OCP\IRequest::class), timing: 'before');
		$rulesRun->flowToken = $flowToken;
		$rulesRun->trace = $trace;
		$rulesRun->dryRun = true;
		$method->invoke($service, $rulesRun, ['parameters' => [], 'headers' => [], 'path' => '/x', 'method' => 'GET', 'body' => []]);

		$steps = $trace->getSteps();
		$this->assertCount(1, $steps);
		$this->assertSame('skipped_dry_run', $steps[0]['status']);
	}//end testProcessRulesDryRunSuppressesSaveObjectWrite()

	/**
	 * Under a dry-run replay, a `mapping` rule (no external side-effect) is
	 * NOT suppressed — the mapping is applied for real and the step carries a
	 * normal `status: 'success'` — rule-pipeline REQ-RULE-011's
	 * "dryRun does not suppress a mapping rule" scenario.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/execution-trace/spec.md#scenario-a-dry-run-replay-of-an-endpoint-entrypoint-trace-skips-write-rules
	 * @spec openspec/specs/rule-pipeline/spec.md#scenario-dryrun-does-not-suppress-a-mapping-rule
	 */
	public function testProcessRulesDryRunDoesNotSuppressMappingRule(): void {
		$mappingService = $this->createMock(MappingService::class);
		$mappingService->method('getMapping')->willReturn($this->createMock(\OCA\OpenRegister\Db\Mapping::class));
		// The mapping MUST actually execute under dryRun — this expectation is
		// the assertion that REQ-RULE-011 does not over-suppress.
		$mappingService->expects($this->once())
			->method('executeMapping')
			->willReturn(['mapped' => true]);

		$service = $this->buildServiceForTraceTests(
			$this->createMock(RuleService::class),
			$this->createMock(ContainerInterface::class),
			$mappingService
		);

		$endpoint = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'ep', 'rules' => ['rule-map']], 'endpoint-trace-4');
		$mappingRule = ObjectServiceMockBuilder::objectEntity(
			$this,
			['order' => 10, 'name' => 'Map it', 'type' => 'mapping', 'timing' => 'before', 'configuration' => ['mapping' => 'mapping-1']],
			'rule-map'
		);
		$this->orObjectService->method('find')->willReturn($mappingRule);

		$flowToken = new \OCA\Integriq\Service\Helper\FlowToken();
		$trace = new \OCA\Integriq\Service\Helper\ExecutionTraceContext(entryPoint: 'endpoint', entryPointId: 'endpoint-trace-4');

		$method = new \ReflectionMethod(EndpointService::class, 'processRules');
		$method->setAccessible(true);

		$rulesRun = \OCA\Integriq\Service\EndpointRuleDispatch::forRun(endpoint: $endpoint, request: $this->createMock(\OCP\IRequest::class), timing: 'before');
		$rulesRun->flowToken = $flowToken;
		$rulesRun->trace = $trace;
		$rulesRun->dryRun = true;
		$method->invoke($service, $rulesRun, ['parameters' => [], 'headers' => [], 'path' => '/x', 'method' => 'GET', 'body' => []]);

		$steps = $trace->getSteps();
		$this->assertCount(1, $steps);
		$this->assertSame('success', $steps[0]['status']);
		$this->assertNotSame('skipped_dry_run', $steps[0]['status']);
	}//end testProcessRulesDryRunDoesNotSuppressMappingRule()

	/**
	 * Under a dry-run replay, a `synchronization` rule is a deliberate partial
	 * exception: it is NOT blanket-skipped but forwards `isTest: true` into
	 * SynchronizationService::synchronize(), reusing synchronization-engine
	 * REQ-011's existing no-write guarantee — rule-pipeline REQ-RULE-011's
	 * "dryRun forwards isTest to a synchronization rule" scenario.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#scenario-dryrun-forwards-istest-to-a-synchronization-rule
	 */
	public function testProcessRulesDryRunForwardsIsTestToSynchronizationRule(): void {
		$synchronizationEntity = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'sync-1'], 'sync-uuid-dry');
		// processSyncRule()'s debug line reads the entity's own `name` column
		// (not the object body) via the Entity __call getter.
		$synchronizationEntity->setName('sync-1');

		$syncService = $this->createMock(SynchronizationService::class);
		$syncService->method('getSynchronization')->willReturn($synchronizationEntity);
		$syncService->expects($this->once())
			->method('synchronize')
			->with(
				$this->anything(),
				// isTest MUST be true under dryRun.
				true,
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->isInstanceOf(\OCA\Integriq\Service\Helper\ExecutionTraceContext::class)
			)
			->willReturn(['result' => []]);

		$service = $this->buildServiceForTraceTests(
			$this->createMock(RuleService::class),
			$this->createMock(ContainerInterface::class),
			null,
			$syncService
		);

		$endpoint = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'ep', 'rules' => ['rule-sync']], 'endpoint-trace-5');
		$syncRule = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'order' => 10,
				'name' => 'Sync it',
				'type' => 'synchronization',
				'timing' => 'before',
				'configuration' => ['synchronization' => 'sync-uuid-dry'],
			],
			'rule-sync'
		);
		$this->orObjectService->method('find')->willReturn($syncRule);

		$flowToken = new \OCA\Integriq\Service\Helper\FlowToken();
		$trace = new \OCA\Integriq\Service\Helper\ExecutionTraceContext(entryPoint: 'endpoint', entryPointId: 'endpoint-trace-5');

		$method = new \ReflectionMethod(EndpointService::class, 'processRules');
		$method->setAccessible(true);

		$rulesRun = \OCA\Integriq\Service\EndpointRuleDispatch::forRun(endpoint: $endpoint, request: $this->createMock(\OCP\IRequest::class), timing: 'before');
		$rulesRun->flowToken = $flowToken;
		$rulesRun->trace = $trace;
		$rulesRun->dryRun = true;
		$method->invoke($service, $rulesRun, ['parameters' => [], 'headers' => [], 'path' => '/x', 'method' => 'GET', 'body' => []]);

		// Not blanket-skipped — the rule ran (for real, in test mode).
		$steps = $trace->getSteps();
		$this->assertCount(1, $steps);
		$this->assertNotSame('skipped_dry_run', $steps[0]['status']);
		// Guards the regression this test surfaced: processSyncRule() used to
		// throw BadFunctionCallException on getSourceConfig(), which
		// processRules() swallowed into a generic 500 + an `error` step.
		$this->assertSame('success', $steps[0]['status']);
	}//end testProcessRulesDryRunForwardsIsTestToSynchronizationRule()
	/**
	 * A single-object GET through an endpoint's handler, with its mapper answering one object.
	 *
	 * @param array<string, mixed> $endpointData The endpoint configuration.
	 * @param array<string, mixed> $object       The object the mapper finds.
	 * @param string               $path         The requested path.
	 * @param array<string, mixed> $parameters   The caller's query parameters.
	 *
	 * @return \OCP\AppFramework\Http\JSONResponse The response.
	 */
	private function singleObjectGet(array $endpointData, array $object, string $path, array $parameters = []): \OCP\AppFramework\Http\JSONResponse {
		$mapper = $this->createMock(\OCA\OpenRegister\Service\ObjectServiceMapperAdapter::class);
		$mapper->method('find')->willReturn(ObjectServiceMockBuilder::objectEntity($this, $object, 'obj-1'));
		$this->objectService->method('getMapper')->willReturn($mapper);

		// A double, because a real FlowToken serialises the response through
		// Response::getHeaders(), which needs a booted Nextcloud.
		$flowToken = $this->createMock(\OCA\Integriq\Service\Helper\FlowToken::class);
		$flowToken->method('getRequestAmended')->willReturn(['method' => 'GET', 'parameters' => $parameters, 'headers' => []]);

		$handle = new \ReflectionMethod(EndpointService::class, 'handleSchemaRequest');

		return $handle->invokeArgs(
			$this->service,
			[ObjectServiceMockBuilder::objectEntity($this, $endpointData, 'endpoint-1'), &$flowToken, $path]
		);
	}//end singleObjectGet()

	/**
	 * REQ-EP-010: an object of the wrong type answers 404 on a single-object GET.
	 *
	 * Red before the guard: the id branch fetched by id with no filter, so
	 * /motions/{id} answered an amendment to anyone who knew its uuid.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ori-public-serving/spec.md#scenario-fetching-an-amendment-via-the-motions-path-404s
	 */
	public function testASingleObjectFailingTheEndpointsFixedFiltersAnswersNotFound(): void {
		$response = $this->singleObjectGet(
			endpointData: [
				'targetId' => '1/2',
				'endpointArray' => ['motions', '{{id}}'],
				'fixedFilters' => ['decisionType' => 'motion', 'lifecycle' => 'published'],
			],
			object: ['decisionType' => 'amendment', 'lifecycle' => 'published'],
			path: 'motions/obj-1'
		);

		$this->assertSame(404, $response->getStatus());
		$this->assertSame('not found', $response->getData()['error']);
		$this->assertStringNotContainsString('amendment', (string)json_encode($response->getData()), 'The 404 must not disclose what the object is.');
	}//end testASingleObjectFailingTheEndpointsFixedFiltersAnswersNotFound()

	/**
	 * REQ-EP-010: a draft answers 404 on a published-only endpoint, the same 404 as a missing object.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ori-public-serving/spec.md#scenario-fetching-a-draft-meeting-by-id-404s
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-a-fetched-object-failing-the-fixed-filter-set-404s-instead-of-returning
	 */
	public function testADraftAnswersTheSameNotFoundAsAMissingObject(): void {
		$response = $this->singleObjectGet(
			endpointData: [
				'targetId' => '1/2',
				'endpointArray' => ['meetings', '{{id}}'],
				'fixedFilters' => ['lifecycle' => 'published'],
			],
			object: ['lifecycle' => 'draft'],
			path: 'meetings/obj-1'
		);

		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['error' => 'not found', 'message' => 'the object with id obj-1 does not exist'], $response->getData());
	}//end testADraftAnswersTheSameNotFoundAsAMissingObject()

	/**
	 * REQ-EP-010: the guard reads the object's own field; a request parameter naming the right value changes nothing.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-the-guard-checks-the-objects-own-field-not-a-request-parameter
	 *
	 * @return void
	 */
	public function testTheGuardIgnoresTheCallersOwnDiscriminator(): void {
		$response = $this->singleObjectGet(
			endpointData: [
				'targetId' => '1/2',
				'endpointArray' => ['motions', '{{id}}'],
				'fixedFilters' => ['decisionType' => 'motion'],
			],
			object: ['decisionType' => 'amendment'],
			path: 'motions/obj-1',
			parameters: ['decisionType' => 'motion']
		);

		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['error' => 'not found', 'message' => 'the object with id obj-1 does not exist'], $response->getData());
	}//end testTheGuardIgnoresTheCallersOwnDiscriminator()

	/**
	 * REQ-EP-012: a sub-resource path reads through its main object, and a
	 * main object the endpoint's fixed filters refuse answers the same 404.
	 *
	 * Red before: /motions/{id}/{property} fetched the main object by id with
	 * no guard, so an amendment's sub-objects were read through /motions.
	 *
	 * @return void
	 */
	public function testASubResourceOfAnObjectFailingTheFixedFiltersAnswersNotFound(): void {
		$response = $this->singleObjectGet(
			endpointData: [
				'targetId' => '1/2',
				'endpointArray' => ['motions', '{{id}}', '{{property}}'],
				'fixedFilters' => ['decisionType' => 'motion'],
			],
			object: ['decisionType' => 'amendment', 'votes' => []],
			path: 'motions/obj-1/votes'
		);

		$this->assertSame(expected: 404, actual: $response->getStatus());
		$this->assertSame(expected: ['error' => 'not found', 'message' => 'the object with id obj-1 does not exist'], actual: $response->getData());
	}//end testASubResourceOfAnObjectFailingTheFixedFiltersAnswersNotFound()

	/**
	 * REQ-EP-012: a sub-resource of an object the fixed filters admit is read as before.
	 *
	 * @return void
	 */
	public function testASubResourceOfAnAdmittedObjectIsRead(): void {
		$response = $this->singleObjectGet(
			endpointData: [
				'targetId' => '1/2',
				'endpointArray' => ['motions', '{{id}}', '{{property}}'],
				'fixedFilters' => ['decisionType' => 'motion'],
			],
			object: ['decisionType' => 'motion', 'votes' => []],
			path: 'motions/obj-1/votes'
		);

		$this->assertSame(expected: 200, actual: $response->getStatus());
		$this->assertSame(expected: ['count' => 0, 'results' => []], actual: $response->getData());
	}//end testASubResourceOfAnAdmittedObjectIsRead()
	/**
	 * Run processRules() over the given rules with a custom-rule service.
	 *
	 * @param array      $rules            Rule bodies by uuid, in endpoint order.
	 * @param RuleService $ruleService     The rule service the custom rules call.
	 * @param array      $options          `resumeAfterOrder`, `trace`, the request `body`, the `timing` phase and a `logger`.
	 *
	 * @return mixed The pipeline result.
	 */
	private function runRulePipeline(array $rules, RuleService $ruleService, array $options = []): mixed {
		$service = $this->buildServiceForTraceTests($ruleService, $this->createMock(ContainerInterface::class), null, null, ($options['logger'] ?? null));
		$endpoint = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'ep', 'rules' => array_keys($rules)], 'endpoint-pipeline');
		$this->orObjectService->method('find')->willReturnCallback(
			fn (...$args) => ObjectServiceMockBuilder::objectEntity($this, $rules[($args['id'] ?? $args[0])], ($args['id'] ?? $args[0]))
		);

		$method = new \ReflectionMethod(EndpointService::class, 'processRules');
		$method->setAccessible(true);

		$rulesRun = \OCA\Integriq\Service\EndpointRuleDispatch::forRun(endpoint: $endpoint, request: $this->createMock(\OCP\IRequest::class), timing: ($options['timing'] ?? 'before'));
		$rulesRun->flowToken = new \OCA\Integriq\Service\Helper\FlowToken();
		$rulesRun->resumeAfterOrder = ($options['resumeAfterOrder'] ?? null);
		$rulesRun->trace = ($options['trace'] ?? null);
		return $method->invoke($service, $rulesRun, ['parameters' => [], 'headers' => ($options['headers'] ?? []), 'path' => '/x', 'method' => 'GET', 'body' => ($options['body'] ?? [])]);
	}//end runRulePipeline()

	/**
	 * A resumed pipeline skips the rules up to the suspended order.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/approval-workflow/spec.md#scenario-approval-resumes-the-pipeline-with-the-original-context-and-completes
	 */
	public function testProcessRulesResumeSkipsRulesThatAlreadyRan(): void {
		$seen = [];
		$ruleService = $this->createMock(RuleService::class);
		$ruleService->method('processCustomRule')->willReturnCallback(
			function (...$args) use (&$seen) {
				$seen[] = ($args['rule'] ?? $args[0])->getUuid();
				return ($args['data'] ?? $args[1]);
			}
		);

		$this->runRulePipeline(
			[
				'r-5' => ['order' => 5, 'name' => 'first', 'type' => 'custom', 'timing' => 'before'],
				'r-10' => ['order' => 10, 'name' => 'second', 'type' => 'custom', 'timing' => 'before'],
			],
			$ruleService,
			['resumeAfterOrder' => 5]
		);

		$this->assertSame(['r-10'], $seen);
	}//end testProcessRulesResumeSkipsRulesThatAlreadyRan()

	/**
	 * A JSON string from the rule conditions reaches the rule decoded, and `_extendedInput` is dropped from the result.
	 *
	 * @return void
	 */
	public function testProcessRulesDecodesLogicResultAndDropsExtendedInput(): void {
		$received = null;
		$ruleService = $this->createMock(RuleService::class);
		$ruleService->method('processCustomRule')->willReturnCallback(
			function (...$args) use (&$received) {
				$received = ($args['data'] ?? $args[1]);
				return ['body' => ['ok' => true, '_extendedInput' => ['x' => 1]]];
			}
		);

		$result = $this->runRulePipeline(
			['r-1' => ['order' => 1, 'name' => 'json', 'type' => 'custom', 'timing' => 'before', 'conditions' => ['cat' => ['{"a":', '1}']]]],
			$ruleService
		);

		$this->assertSame(['a' => 1], $received['logicResult']);
		$this->assertArrayNotHasKey('flowToken', $received);
		$this->assertSame(['ok' => true], $result['body']);
	}//end testProcessRulesDecodesLogicResultAndDropsExtendedInput()

	/**
	 * A failing rule ends the pipeline with a 500 and an `error` step naming the rule type.
	 *
	 * @return void
	 */
	public function testProcessRulesFailingRuleRecordsAnErrorStep(): void {
		$ruleService = $this->createMock(RuleService::class);
		$ruleService->method('processCustomRule')->willThrowException(new \Exception('boom'));
		$trace = new \OCA\Integriq\Service\Helper\ExecutionTraceContext(entryPoint: 'endpoint', entryPointId: 'endpoint-pipeline');

		$result = $this->runRulePipeline(
			['r-1' => ['order' => 1, 'name' => 'fails', 'type' => 'custom', 'timing' => 'before']],
			$ruleService,
			['trace' => $trace]
		);

		$this->assertInstanceOf(\OCP\AppFramework\Http\JSONResponse::class, $result);
		$this->assertSame(500, $result->getStatus());
		$steps = $trace->getSteps();
		$this->assertCount(1, $steps);
		$this->assertSame('error', $steps[0]['status']);
		$this->assertSame('fails', $steps[0]['name']);
		$this->assertSame('custom', $steps[0]['output']['ruleType']);
		$this->assertSame('boom', $steps[0]['output']['message']);
	}//end testProcessRulesFailingRuleRecordsAnErrorStep()

	/**
	 * An unsupported rule type ends the pipeline with a 500.
	 *
	 * @return void
	 */
	public function testProcessRulesUnsupportedTypeFails(): void {
		$result = $this->runRulePipeline(
			['r-1' => ['order' => 1, 'name' => 'odd', 'type' => 'no_such_type', 'timing' => 'before']],
			$this->createMock(RuleService::class)
		);

		$this->assertInstanceOf(\OCP\AppFramework\Http\JSONResponse::class, $result);
		$this->assertSame(500, $result->getStatus());
	}//end testProcessRulesUnsupportedTypeFails()
	/**
	 * A successful rule's step carries its input and output with secrets redacted.
	 *
	 * @return void
	 */
	public function testProcessRulesSuccessStepIsRedacted(): void {
		$ruleService = $this->createMock(RuleService::class);
		$ruleService->method('processCustomRule')->willReturn(['body' => ['password' => 'out-secret']]);
		$trace = new \OCA\Integriq\Service\Helper\ExecutionTraceContext(entryPoint: 'endpoint', entryPointId: 'endpoint-pipeline');

		$this->runRulePipeline(
			['r-1' => ['order' => 1, 'name' => 'ok', 'type' => 'custom', 'timing' => 'before']],
			$ruleService,
			['trace' => $trace, 'body' => ['password' => 'in-secret']]
		);

		$step = $trace->getSteps()[0];
		$this->assertSame('success', $step['status']);
		$this->assertNotSame('in-secret', $step['input']['body']['password']);
		$this->assertNotSame('out-secret', $step['output']['body']['password']);
	}//end testProcessRulesSuccessStepIsRedacted()

	/**
	 * An authentication rule's step is recorded with the Authorization header of the request it
	 * saw replaced by the redaction marker, never the credential itself.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/execution-trace/spec.md#scenario-a-redacted-rule-step-snapshot-never-contains-a-plaintext-secret
	 */
	public function testAnAuthenticationRuleStepRecordsTheAuthorizationHeaderRedacted(): void {
		$trace = new \OCA\Integriq\Service\Helper\ExecutionTraceContext(entryPoint: 'endpoint', entryPointId: 'endpoint-pipeline');

		$this->runRulePipeline(
			['r-1' => ['order' => 1, 'name' => 'auth', 'type' => 'authentication', 'timing' => 'before', 'configuration' => []]],
			$this->createMock(RuleService::class),
			['trace' => $trace, 'headers' => ['authorization' => 'Bearer plain-s3cret-token']]
		);

		$steps = $trace->getSteps();
		$this->assertCount(1, $steps);
		$this->assertSame('authentication', $steps[0]['output']['ruleType']);
		$this->assertSame('***REDACTED***', $steps[0]['input']['headers']['authorization']);
		$this->assertStringNotContainsString('plain-s3cret-token', (string)json_encode($steps));
	}//end testAnAuthenticationRuleStepRecordsTheAuthorizationHeaderRedacted()

	/**
	 * A custom-rule service that records the uuid of every rule it runs and returns the data unchanged.
	 *
	 * @param array $seen The list the rule uuids are appended to.
	 *
	 * @return RuleService The recording rule service.
	 */
	private function recordingRuleService(array &$seen): RuleService {
		$ruleService = $this->createMock(RuleService::class);
		$ruleService->method('processCustomRule')->willReturnCallback(
			function (...$args) use (&$seen) {
				$seen[] = ($args['rule'] ?? $args[0])->getUuid();
				return ($args['data'] ?? $args[1]);
			}
		);

		return $ruleService;
	}//end recordingRuleService()

	/**
	 * Rules run by their `order`, not by their position on the endpoint.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#scenario-rules-execute-in-ascending-order
	 *
	 * @return void
	 */
	public function testProcessRulesRunsTheRulesInAscendingOrder(): void {
		$seen = [];
		$this->runRulePipeline(
			[
				'r-30' => ['order' => 30, 'name' => 'thirty', 'type' => 'custom', 'timing' => 'before'],
				'r-10' => ['order' => 10, 'name' => 'ten', 'type' => 'custom', 'timing' => 'before'],
				'r-20' => ['order' => 20, 'name' => 'twenty', 'type' => 'custom', 'timing' => 'before'],
			],
			$this->recordingRuleService($seen)
		);

		$this->assertSame(['r-10', 'r-20', 'r-30'], $seen);
	}//end testProcessRulesRunsTheRulesInAscendingOrder()

	/**
	 * A rule whose conditions are false is skipped, an info line records the skip, and the body is unchanged.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#scenario-failing-conditions-skip-the-rule
	 *
	 * @return void
	 */
	public function testProcessRulesSkipsARuleWhoseConditionsFail(): void {
		$seen = [];
		$infos = [];
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('info')->willReturnCallback(
			function (...$args) use (&$infos) {
				$infos[] = (string) ($args['message'] ?? $args[0]);
			}
		);

		$result = $this->runRulePipeline(
			['r-1' => ['order' => 1, 'name' => 'never', 'type' => 'custom', 'timing' => 'before', 'conditions' => ['==' => [1, 2]]]],
			$this->recordingRuleService($seen),
			['body' => ['keep' => 'me'], 'logger' => $logger]
		);

		$this->assertSame([], $seen);
		$this->assertSame(['keep' => 'me'], $result['body']);
		$skipLines = array_filter($infos, static fn (string $line): bool => str_contains($line, 'Rule condition check failed') && str_contains($line, 'never'));
		$this->assertCount(1, $skipLines);
	}//end testProcessRulesSkipsARuleWhoseConditionsFail()

	/**
	 * An `after` rule does not run in the `before` phase, and does run in the `after` phase.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#scenario-timing-mismatch-skips-the-rule
	 *
	 * @return void
	 */
	public function testProcessRulesSkipsAnAfterRuleDuringTheBeforePhase(): void {
		$seen = [];
		$ruleService = $this->recordingRuleService($seen);
		$rules = [
			'r-before' => ['order' => 1, 'name' => 'before', 'type' => 'custom', 'timing' => 'before'],
			'r-after' => ['order' => 2, 'name' => 'after', 'type' => 'custom', 'timing' => 'after'],
		];

		$this->runRulePipeline($rules, $ruleService, ['timing' => 'before']);
		$this->assertSame(['r-before'], $seen);

		$seen = [];
		$this->runRulePipeline($rules, $ruleService, ['timing' => 'after']);
		$this->assertSame(['r-after'], $seen);
	}//end testProcessRulesSkipsAnAfterRuleDuringTheBeforePhase()

	/**
	 * A rule that returns a JSONResponse ends the pipeline with that response; later rules do not run.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#scenario-returned-response-short-circuits-the-pipeline
	 *
	 * @return void
	 */
	public function testProcessRulesReturnsARulesResponseAndStops(): void {
		$seen = [];
		$response = new \OCP\AppFramework\Http\JSONResponse(['error' => 'stop here'], 409);
		$ruleService = $this->createMock(RuleService::class);
		$ruleService->method('processCustomRule')->willReturnCallback(
			function (...$args) use (&$seen, $response) {
				$uuid = ($args['rule'] ?? $args[0])->getUuid();
				$seen[] = $uuid;
				if ($uuid === 'r-10') {
					return $response;
				}

				return ($args['data'] ?? $args[1]);
			}
		);

		$result = $this->runRulePipeline(
			[
				'r-10' => ['order' => 10, 'name' => 'stops', 'type' => 'custom', 'timing' => 'before'],
				'r-20' => ['order' => 20, 'name' => 'later', 'type' => 'custom', 'timing' => 'before'],
			],
			$ruleService
		);

		$this->assertSame($response, $result);
		$this->assertSame(['r-10'], $seen);
	}//end testProcessRulesReturnsARulesResponseAndStops()

	/**
	 * An approval rule at order 20 suspends the pipeline: order 10 ran, the answer is 202, order 30 does not run.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#scenario-approval-rule-short-circuits-the-before-phase-pipeline
	 *
	 * @return void
	 */
	public function testProcessRulesApprovalRuleSuspendsTheRestOfThePipeline(): void {
		$seen = [];
		$created = ObjectServiceMockBuilder::objectEntity($this, ['status' => 'pending'], 'approval-created');
		$this->approvalService->expects($this->once())->method('suspend')->willReturn($created);
		$this->urlGenerator->method('linkToRouteAbsolute')->willReturn('https://example.org/apps/integriq/api/approvals/approval-created');

		$result = $this->runRulePipeline(
			[
				'r-10' => ['order' => 10, 'name' => 'first', 'type' => 'custom', 'timing' => 'before'],
				'r-20' => ['order' => 20, 'name' => 'approve', 'type' => 'approval', 'timing' => 'before', 'configuration' => ['approval' => ['approverGroup' => 'woo-approvers']]],
				'r-30' => ['order' => 30, 'name' => 'write', 'type' => 'custom', 'timing' => 'before'],
			],
			$this->recordingRuleService($seen)
		);

		$this->assertInstanceOf(\OCP\AppFramework\Http\JSONResponse::class, $result);
		$this->assertSame(202, $result->getStatus());
		$this->assertSame('pending_approval', $result->getData()['status']);
		$this->assertSame(['r-10'], $seen);
	}//end testProcessRulesApprovalRuleSuspendsTheRestOfThePipeline()

	/**
	 * A traced pipeline of three rules records three steps in order, the middle one skipped.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#scenario-a-traced-pipeline-records-a-step-per-evaluated-rule
	 *
	 * @return void
	 */
	public function testProcessRulesTracesThreeRulesWithTheMiddleOneSkipped(): void {
		$seen = [];
		$trace = new \OCA\Integriq\Service\Helper\ExecutionTraceContext(entryPoint: 'endpoint', entryPointId: 'endpoint-pipeline');

		$this->runRulePipeline(
			[
				'r-30' => ['order' => 30, 'name' => 'thirty', 'type' => 'custom', 'timing' => 'before'],
				'r-20' => ['order' => 20, 'name' => 'twenty', 'type' => 'custom', 'timing' => 'before', 'conditions' => ['==' => [1, 2]]],
				'r-10' => ['order' => 10, 'name' => 'ten', 'type' => 'custom', 'timing' => 'before'],
			],
			$this->recordingRuleService($seen),
			['trace' => $trace]
		);

		$steps = $trace->getSteps();
		$this->assertCount(3, $steps);
		$this->assertSame(['ten', 'twenty', 'thirty'], array_column($steps, 'name'));
		$this->assertSame([1, 2, 3], array_column($steps, 'order'));
		$this->assertSame(['success', 'skipped', 'success'], array_column($steps, 'status'));
		$this->assertSame(['r-10', 'r-30'], $seen);
	}//end testProcessRulesTracesThreeRulesWithTheMiddleOneSkipped()

	/**
	 * The raw request body is always a string: an unreadable php://input
	 * (or an empty one, as under the CLI) yields '' instead of false.
	 *
	 * @return void
	 */
	public function testRawContentIsAlwaysAString(): void {
		$service = (new \ReflectionClass(EndpointService::class))->newInstanceWithoutConstructor();
		$method = new \ReflectionMethod(EndpointService::class, 'getRawContent');
		$method->setAccessible(true);

		$this->assertSame(expected: '', actual: $method->invoke($service));
	}//end testRawContentIsAlwaysAString()
}//end class

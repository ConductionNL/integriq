<?php

/**
 * Unit tests for the bookkeeping of EndpointService: the execution-trace
 * status ladder, product resolution, best-effort call-log writes, the
 * response cache key, message checks, token challenges and rule delegations.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/endpoint-runtime/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use Exception;
use OCA\Integriq\Exception\AuthenticationException;
use OCA\Integriq\Rule\CompositeFanoutRuleInterface;
use OCA\Integriq\Rule\ReferenceNumberRuleInterface;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\Consumer\OpenRegisterCredentialBridge;
use OCA\Integriq\Service\EndpointProxiedAnswer;
use OCA\Integriq\Service\Endpoint\EndpointResponseCache;
use OCA\Integriq\Service\Endpoint\UpstreamPathTemplate;
use OCA\Integriq\Service\Endpoint\UpstreamRouter;
use OCA\Integriq\Service\EndpointRuleDispatch;
use OCA\Integriq\Service\EndpointService;
use OCA\Integriq\Service\EndpointTargetResolver;
use OCA\Integriq\Service\ExecutionTraceService;
use OCA\Integriq\Service\Helper\ExecutionTraceContext;
use OCA\Integriq\Service\Helper\TraceEnding;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Service\MessageValidation\EndpointMessageGate;
use OCA\Integriq\Service\MessageValidation\ValidationOutcome;
use OCA\OpenRegister\Service\ObjectServiceMapperAdapter;
use OCA\Integriq\Service\OAuth\ProtectedResourceMetadata;
use OCA\Integriq\Service\RateLimit\RateLimitDecision;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

/**
 * Best-effort writes, status ladders and small delegations of EndpointService.
 */
#[CoversClass(EndpointService::class)]
#[UsesClass(ExecutionTraceContext::class)]
#[UsesClass(RegisterSave::class)]
#[UsesClass(RateLimitDecision::class)]
#[UsesClass(EndpointRuleDispatch::class)]
#[UsesClass(AuthenticationException::class)]
#[UsesClass(ProtectedResourceMetadata::class)]
#[UsesClass(ValidationOutcome::class)]
#[UsesClass(UpstreamPathTemplate::class)]
#[UsesClass(UpstreamRouter::class)]
#[UsesClass(EndpointProxiedAnswer::class)]
class EndpointServiceBookkeepingTest extends TestCase {

	/**
	 * Build the subject with doubles for every required collaborator.
	 *
	 * @param array<string, mixed> $overrides Constructor arguments by name.
	 * @param string               $rawBody   What getRawContent() answers.
	 *
	 * @return EndpointService&MockObject
	 */
	private function service(array $overrides = [], string $rawBody = ''): EndpointService {
		$args = [];
		foreach ((new ReflectionMethod(EndpointService::class, '__construct'))->getParameters() as $parameter) {
			$name = $parameter->getName();
			if (array_key_exists($name, $overrides) === true) {
				$args[$name] = $overrides[$name];
				continue;
			}

			if ($parameter->isOptional() === true) {
				continue;
			}

			$args[$name] = $this->createMock((string)$parameter->getType());
		}

		$service = $this->getMockBuilder(EndpointService::class)
			->setConstructorArgs($args)
			->onlyMethods(['getRawContent'])
			->getMock();
		$service->method('getRawContent')->willReturn($rawBody);

		return $service;
	}//end service()

	/**
	 * Invoke a private method.
	 *
	 * @param EndpointService $service The subject.
	 * @param string          $name    The method.
	 * @param array           $args    Its arguments.
	 *
	 * @return mixed
	 */
	private function call(EndpointService $service, string $name, array $args): mixed {
		return (new ReflectionMethod(EndpointService::class, $name))->invokeArgs($service, $args);
	}//end call()

	/**
	 * A logger expecting exactly one warning that starts with the given text.
	 *
	 * @param string $prefix The start of the message.
	 *
	 * @return LoggerInterface&MockObject
	 */
	private function warnsOnce(string $prefix): LoggerInterface {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with($this->stringStartsWith($prefix));

		return $logger;
	}//end warnsOnce()

	/**
	 * An OR object service whose saveObject() always fails.
	 *
	 * @return ORObjectService&MockObject
	 */
	private function failingWrites(): ORObjectService {
		$objects = $this->createMock(ORObjectService::class);
		$objects->expects($this->once())->method('saveObject')->willThrowException(new RuntimeException('db down'));

		return $objects;
	}//end failingWrites()

	// ---------------------------------------------------------------------
	// finalizeTrace
	// ---------------------------------------------------------------------

	/**
	 * A 202 is running, a 3xx and no answer at all are short-circuited.
	 *
	 * @return void
	 */
	public function testTheTraceStatusFollowsTheAnswer(): void {
		$statuses = [];
		$traces = $this->createMock(ExecutionTraceService::class);
		$traces->expects($this->never())->method('persist');
		$traces->expects($this->exactly(3))->method('persistLater')->willReturnCallback(
			function (ExecutionTraceContext $trace, TraceEnding $ending) use (&$statuses): bool {
				$statuses[] = $ending->status;
				return true;
			}
		);
		$service = $this->service(['executionTraceService' => $traces]);
		$trace = new ExecutionTraceContext(entryPoint: 'endpoint', entryPointId: 'ep-1', triggeredBy: 'http');

		$this->call($service, 'finalizeTrace', [$trace, new Response(202)]);
		$this->call($service, 'finalizeTrace', [$trace, new Response(304)]);
		$this->call($service, 'finalizeTrace', [$trace, null]);

		$this->assertSame(['running', 'short_circuited', 'short_circuited'], $statuses);
	}//end testTheTraceStatusFollowsTheAnswer()

	/**
	 * A request answered 200 queues its trace once, as success, carrying
	 * every step the request recorded, and does not write it in the request.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/execution-trace/spec.md#scenario-a-successful-execution-persists-exactly-one-trace
	 */
	public function testASuccessfulAnswerPersistsOneSuccessTraceWithItsSteps(): void {
		$trace = new ExecutionTraceContext(entryPoint: 'endpoint', entryPointId: 'ep-1', triggeredBy: 'http');
		$trace->addStep(type: 'rule', name: 'map-in', status: 'success', detail: ['timing' => 'before']);
		$trace->addStep(type: 'mapping', name: 'zaak', status: 'success', detail: ['timing' => 'before']);
		$trace->addStep(type: 'call', name: 'POST /zaken', status: 'success', detail: ['timing' => null]);

		$traces = $this->createMock(ExecutionTraceService::class);
		$traces->expects($this->never())->method('persist');
		$traces->expects($this->once())->method('persistLater')
			->with(
				$this->callback(
					static fn (ExecutionTraceContext $persisted): bool => $persisted === $trace
						&& array_column($persisted->getSteps(), 'type') === ['rule', 'mapping', 'call']
				),
				$this->callback(static fn (TraceEnding $ending): bool => $ending->status === 'success' && $ending->isResume() === false)
			)
			->willReturn(true);

		$this->call($this->service(['executionTraceService' => $traces]), 'finalizeTrace', [$trace, new Response(200)]);
	}//end testASuccessfulAnswerPersistsOneSuccessTraceWithItsSteps()

	/**
	 * A rule that throws ends the request with a 500 its pipeline answered itself;
	 * the trace is still persisted as failed, with the error object of the rule's
	 * `error` step. A 500 without such a step, and a 4xx, carry no error.
	 *
	 * @spec openspec/specs/execution-trace/spec.md#scenario-an-uncaught-rule-exception-still-produces-a-completed-trace
	 *
	 * @return void
	 */
	public function testAThrowingRuleLeavesAFailedTraceWithItsError(): void {
		$persisted = [];
		$traces = $this->createMock(ExecutionTraceService::class);
		$traces->method('persistLater')->willReturnCallback(
			function (ExecutionTraceContext $trace, TraceEnding $ending) use (&$persisted): bool {
				$persisted[] = [$ending->status, $ending->error];
				return true;
			}
		);
		$service = $this->service(['executionTraceService' => $traces]);

		$trace = new ExecutionTraceContext(entryPoint: 'endpoint', entryPointId: 'ep-1', triggeredBy: 'http');
		$trace->addStep(type: 'rule', name: 'map-in', status: 'success', detail: ['timing' => 'before']);
		$trace->addStep(
			type: 'rule',
			name: 'broken',
			status: 'error',
			detail: [
				'timing' => 'before',
				'output' => ['endpoint' => 'zaken-intake', 'rule' => 'broken', 'ruleType' => 'bogus-type', 'message' => 'Unsupported rule type: bogus-type'],
			]
		);
		// A step recorded after the failure is skipped on the way back to the rule's error step.
		$trace->addStep(type: 'call', name: 'audit-log', status: 'success', detail: ['timing' => null]);
		$this->call($service, 'finalizeTrace', [$trace, new JSONResponse(['error' => 'Rule processing failed'], 500)]);

		$plain = new ExecutionTraceContext(entryPoint: 'endpoint', entryPointId: 'ep-1', triggeredBy: 'http');
		$this->call($service, 'finalizeTrace', [$plain, new JSONResponse(['error' => 'Rule processing failed'], 500)]);
		$this->call($service, 'finalizeTrace', [$trace, new JSONResponse(['error' => 'forbidden'], 403)]);

		$this->assertSame(
			[
				['failed', ['message' => 'Unsupported rule type: bogus-type', 'ruleType' => 'bogus-type', 'ruleName' => 'broken', 'endpoint' => 'zaken-intake']],
				['failed', null],
				['failed', null],
			],
			$persisted
		);
	}//end testAThrowingRuleLeavesAFailedTraceWithItsError()

	/**
	 * A trace that cannot be written is logged with its id and never breaks the request.
	 *
	 * @return void
	 */
	public function testATraceThatCannotBeWrittenIsLogged(): void {
		$trace = new ExecutionTraceContext(entryPoint: 'endpoint', entryPointId: 'ep-1', triggeredBy: 'http');
		$traces = $this->createMock(ExecutionTraceService::class);
		$traces->method('persistLater')->willThrowException(new RuntimeException('disk full'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'EndpointService: failed to persist execution_trace.',
			['traceId' => $trace->getTraceId(), 'exception' => 'disk full']
		);

		$this->call($this->service(['executionTraceService' => $traces, 'logger' => $logger]), 'finalizeTrace', [$trace, new Response(200)]);
	}//end testATraceThatCannotBeWrittenIsLogged()

	/**
	 * A resumed approval run appends its steps to the trace it was suspended
	 * with and persists that same trace once, as a resume, with its final status.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/execution-trace/spec.md#scenario-an-approval-suspended-executions-resume-appends-to-the-same-trace
	 */
	public function testAResumeAppendsToTheSuspendedTrace(): void {
		$trace = new ExecutionTraceContext(entryPoint: 'endpoint', entryPointId: 'ep-1', traceId: 'trace-suspended', triggeredBy: 'http');
		$trace->addStep(type: 'rule', name: 'approval', status: 'success', detail: ['timing' => 'before']);

		$rules = [
			'r-approval' => ['order' => 10, 'name' => 'approval', 'type' => 'custom', 'timing' => 'before'],
			'r-after' => ['order' => 20, 'name' => 'after-approval', 'type' => 'custom', 'timing' => 'before'],
		];
		$objects = ObjectServiceMockBuilder::make($this);
		$objects->method('find')->willReturnCallback(
			fn (...$args) => ObjectServiceMockBuilder::objectEntity($this, $rules[($args['id'] ?? $args[0])], ($args['id'] ?? $args[0]))
		);
		$ran = [];
		$ruleService = $this->createMock(\OCA\Integriq\Service\RuleService::class);
		$ruleService->method('processCustomRule')->willReturnCallback(
			function (...$args) use (&$ran) {
				$ran[] = ($args['rule'] ?? $args[0])->getUuid();
				return new JSONResponse(['id' => 'zaak-1'], 201);
			}
		);

		$persisted = [];
		$traces = $this->createMock(ExecutionTraceService::class);
		$traces->expects($this->once())->method('persistLater')->willReturnCallback(
			function (ExecutionTraceContext $trace, TraceEnding $ending) use (&$persisted): bool {
				$persisted = ['trace' => $trace, 'status' => $ending->status, 'resume' => $ending->isResume(), 'error' => $ending->error];
				return new ObjectEntity();
			}
		);
		$request = $this->createMock(IRequest::class);
		$request->method('getMethod')->willReturn('POST');
		$endpoint = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'zaken', 'method' => 'POST', 'rules' => array_keys($rules)], 'ep-1');

		$this->service(['executionTraceService' => $traces, 'orObjectService' => $objects, 'ruleService' => $ruleService])
			->resumeFromApproval(endpoint: $endpoint, request: $request, flowToken: new \OCA\Integriq\Service\Helper\FlowToken(requestOriginal: $request, path: 'zaken/1'), resumeAfterOrder: 10, path: 'zaken/1', trace: $trace);

		$this->assertSame(['r-after'], $ran);
		$this->assertSame($trace, $persisted['trace']);
		$this->assertTrue($persisted['resume']);
		$this->assertSame('success', $persisted['status']);
		$this->assertNull($persisted['error']);
		$this->assertSame('trace-suspended', $persisted['trace']->getTraceId());
		$this->assertSame(['approval', 'after-approval'], array_column($persisted['trace']->getSteps(), 'name'));
	}//end testAResumeAppendsToTheSuspendedTrace()

	// ---------------------------------------------------------------------
	// resolveProductForEndpoint and the inbound call log
	// ---------------------------------------------------------------------

	/**
	 * An endpoint without a uuid belongs to no product and nothing is looked up.
	 *
	 * @return void
	 */
	public function testAnEndpointWithoutAUuidHasNoProduct(): void {
		$objects = $this->createMock(ORObjectService::class);
		$objects->expects($this->never())->method('findAll');

		$this->assertNull($this->service(['orObjectService' => $objects])->resolveProductForEndpoint(ObjectServiceMockBuilder::objectEntity($this, [], '')));
	}//end testAnEndpointWithoutAUuidHasNoProduct()

	/**
	 * A failed product lookup is logged and answers no product.
	 *
	 * @return void
	 */
	public function testAFailedProductLookupAnswersNoProduct(): void {
		$objects = $this->createMock(ORObjectService::class);
		$objects->method('findAll')->willThrowException(new RuntimeException('index gone'));
		$service = $this->service(['orObjectService' => $objects, 'logger' => $this->warnsOnce('integriq: failed to resolve api_product for endpoint: index gone')]);

		$this->assertNull($service->resolveProductForEndpoint(ObjectServiceMockBuilder::objectEntity($this, [], 'ep-1')));
	}//end testAFailedProductLookupAnswersNoProduct()

	/**
	 * A lookup that answers no list answers no product.
	 *
	 * @return void
	 */
	public function testALookupWithoutAListAnswersNoProduct(): void {
		$objects = $this->createMock(ORObjectService::class);
		$objects->method('findAll')->willReturn(['results' => 'none']);

		$this->assertNull($this->service(['orObjectService' => $objects])->resolveProductForEndpoint(ObjectServiceMockBuilder::objectEntity($this, [], 'ep-1')));
	}//end testALookupWithoutAListAnswersNoProduct()

	/**
	 * The lookup asks OpenRegister only for the products that list the endpoint.
	 *
	 * @return void
	 */
	public function testTheLookupFiltersOnTheEndpointsList(): void {
		$product = ObjectServiceMockBuilder::objectEntity($this, ['endpoints' => ['ep-1']], 'product-1');
		$objects = $this->createMock(ORObjectService::class);
		$objects->expects($this->once())
			->method('findAll')
			->with(['filters' => ['register' => 'integriq', 'schema' => 'api_product', 'endpoints' => 'ep-1'], 'limit' => 500], false, false)
			->willReturn(['results' => [$product]]);

		$this->assertSame($product, $this->service(['orObjectService' => $objects])->resolveProductForEndpoint(ObjectServiceMockBuilder::objectEntity($this, [], 'ep-1')));
	}//end testTheLookupFiltersOnTheEndpointsList()

	/**
	 * A backend that refuses the array filter falls back to reading the products and matching in PHP.
	 *
	 * @return void
	 */
	public function testARefusedFilterFallsBackToTheFullRead(): void {
		$other = ObjectServiceMockBuilder::objectEntity($this, ['endpoints' => ['ep-2']], 'product-2');
		$product = ObjectServiceMockBuilder::objectEntity($this, ['endpoints' => ['ep-1']], 'product-1');
		$objects = $this->createMock(ORObjectService::class);
		$objects->expects($this->exactly(2))
			->method('findAll')
			->willReturnCallback(
				static function (array $config) use ($other, $product): array {
					if (array_key_exists('endpoints', $config['filters']) === true) {
						throw new RuntimeException('no such function: JSON_CONTAINS');
					}

					return ['results' => [$other, $product]];
				}
			);

		$this->assertSame($product, $this->service(['orObjectService' => $objects])->resolveProductForEndpoint(ObjectServiceMockBuilder::objectEntity($this, [], 'ep-1')));
	}//end testARefusedFilterFallsBackToTheFullRead()

	/**
	 * A backend that ignores the filter still gets the product that lists the endpoint, not the first row.
	 *
	 * @return void
	 */
	public function testAnIgnoredFilterIsCheckedAgainInPhp(): void {
		$other = ObjectServiceMockBuilder::objectEntity($this, ['endpoints' => ['ep-2']], 'product-2');
		$objects = $this->createMock(ORObjectService::class);
		$objects->method('findAll')->willReturn(['results' => [$other]]);

		$this->assertNull($this->service(['orObjectService' => $objects])->resolveProductForEndpoint(ObjectServiceMockBuilder::objectEntity($this, [], 'ep-1')));
	}//end testAnIgnoredFilterIsCheckedAgainInPhp()

	/**
	 * An endpoint's product is looked up once per request: a second ask for
	 * the same endpoint answers from memory, another endpoint looks up again.
	 *
	 * @return void
	 */
	public function testAProductIsLookedUpOncePerEndpoint(): void {
		$product = ObjectServiceMockBuilder::objectEntity($this, ['endpoints' => ['ep-1']], 'product-1');
		$objects = $this->createMock(ORObjectService::class);
		$objects->expects($this->exactly(2))->method('findAll')->willReturn(['results' => [$product]]);
		$service = $this->service(['orObjectService' => $objects]);

		$this->assertSame($product, $service->resolveProductForEndpoint(ObjectServiceMockBuilder::objectEntity($this, [], 'ep-1')));
		$this->assertSame($product, $service->resolveProductForEndpoint(ObjectServiceMockBuilder::objectEntity($this, [], 'ep-1')));
		$this->assertNull($service->resolveProductForEndpoint(ObjectServiceMockBuilder::objectEntity($this, [], 'ep-2')));
		$this->assertNull($service->resolveProductForEndpoint(ObjectServiceMockBuilder::objectEntity($this, [], 'ep-2')));
	}//end testAProductIsLookedUpOncePerEndpoint()

	/**
	 * A failed lookup (the filtered query and the full read both throw) is not remembered: the next ask tries again.
	 *
	 * @return void
	 */
	public function testAFailedProductLookupIsTriedAgain(): void {
		$product = ObjectServiceMockBuilder::objectEntity($this, ['endpoints' => ['ep-1']], 'product-1');
		$objects = $this->createMock(ORObjectService::class);
		$objects->expects($this->exactly(3))->method('findAll')->willReturnOnConsecutiveCalls(
			$this->throwException(new RuntimeException('index gone')),
			$this->throwException(new RuntimeException('index gone')),
			['results' => [$product]]
		);
		$service = $this->service(['orObjectService' => $objects]);

		$this->assertNull($service->resolveProductForEndpoint(ObjectServiceMockBuilder::objectEntity($this, [], 'ep-1')));
		$this->assertSame($product, $service->resolveProductForEndpoint(ObjectServiceMockBuilder::objectEntity($this, [], 'ep-1')));
	}//end testAFailedProductLookupIsTriedAgain()

	/**
	 * A resolved consumer without a uuid adds no consumer field to the inbound call log.
	 *
	 * @return void
	 */
	public function testAConsumerWithoutAUuidIsNotNamedOnTheCallLog(): void {
		$saved = null;
		$objects = $this->createMock(ORObjectService::class);
		$objects->expects($this->once())->method('saveObject')->willReturnCallback(
			function (array $object) use (&$saved): ObjectEntity {
				$saved = $object;
				return new ObjectEntity();
			}
		);
		$auth = $this->createMock(OpenRegisterCredentialBridge::class);
		$auth->method('getResolvedConsumer')->willReturn(ObjectServiceMockBuilder::objectEntity($this, ['name' => 'nameless'], ''));

		$this->service(['orObjectService' => $objects, 'authorizationService' => $auth])->recordInboundCallLog(
			ObjectServiceMockBuilder::objectEntity($this, [], 'ep-1'),
			ObjectServiceMockBuilder::objectEntity($this, [], 'prod-1'),
			200,
			12.4
		);

		$this->assertSame(200, $saved['statusCode']);
		$this->assertSame(12, $saved['responseTime']);
		$this->assertArrayNotHasKey('consumer', $saved);
	}//end testAConsumerWithoutAUuidIsNotNamedOnTheCallLog()

	// ---------------------------------------------------------------------
	// Best-effort call-log writes
	// ---------------------------------------------------------------------

	/**
	 * A throttle log that cannot be written is logged and swallowed.
	 *
	 * @return void
	 */
	public function testAThrottleLogThatCannotBeWrittenIsLogged(): void {
		$service = $this->service(
			['orObjectService' => $this->failingWrites(), 'logger' => $this->warnsOnce('integriq: failed to record inbound rate-limit call_log: db down')]
		);

		$this->call(
			$service,
			'recordInboundThrottle',
			[ObjectServiceMockBuilder::objectEntity($this, [], 'consumer-1'), new RateLimitDecision(allowed: false, reason: 'quota')]
		);
	}//end testAThrottleLogThatCannotBeWrittenIsLogged()

	/**
	 * A cache hit is answered even when its log cannot be written.
	 *
	 * @return void
	 */
	public function testACacheHitIsAnsweredWhenItsLogFails(): void {
		$service = $this->service(
			['orObjectService' => $this->failingWrites(), 'logger' => $this->warnsOnce('integriq: failed to record a response cache hit: db down')]
		);

		$response = $this->call(
			$service,
			'answerFromCache',
			[ObjectServiceMockBuilder::objectEntity($this, [], 'ep-1'), null, ['status' => 203, 'answer' => ['a' => 1]]]
		);

		$this->assertSame(203, $response->getStatus());
		$this->assertSame(['a' => 1], $response->getData());
		$headers = (new ReflectionProperty(Response::class, 'headers'))->getValue($response);
		$this->assertSame('HIT', $headers[EndpointResponseCache::HEADER]);
	}//end testACacheHitIsAnsweredWhenItsLogFails()

	/**
	 * A script run is not logged on a dry run, and a failed log write is swallowed.
	 *
	 * @return void
	 */
	public function testScriptRunLogsSkipDryRunsAndSwallowFailures(): void {
		$run = ['statusCode' => 200, 'message' => 'ran', 'durationMs' => 3, 'sourceHash' => 'abc', 'logs' => ['x']];

		$quiet = $this->createMock(ORObjectService::class);
		$quiet->expects($this->never())->method('saveObject');
		$dry = $this->dispatch();
		$dry->dryRun = true;
		$this->call($this->service(['orObjectService' => $quiet]), 'recordScriptRun', [$dry, 'rule', $run]);

		$service = $this->service(
			['orObjectService' => $this->failingWrites(), 'logger' => $this->warnsOnce('integriq: failed to record script rule call_log: db down')]
		);
		$this->call($service, 'recordScriptRun', [$this->dispatch(), 'rule', $run]);
	}//end testScriptRunLogsSkipDryRunsAndSwallowFailures()

	/**
	 * A rule dispatch for a script rule.
	 *
	 * @param array $configuration The rule's configuration.
	 *
	 * @return EndpointRuleDispatch
	 */
	private function dispatch(array $configuration = []): EndpointRuleDispatch {
		$dispatch = new EndpointRuleDispatch();
		$dispatch->endpoint = ObjectServiceMockBuilder::objectEntity($this, [], 'ep-1');
		$dispatch->request = $this->createMock(IRequest::class);
		$dispatch->rule = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'Stamp', 'configuration' => $configuration], 'rule-1');

		return $dispatch;
	}//end dispatch()

	/**
	 * A script rule without the runtime wired is refused by name, not skipped.
	 *
	 * @return void
	 */
	public function testAScriptRuleWithoutItsRuntimeIsRefused(): void {
		$this->expectException(Exception::class);
		$this->expectExceptionMessage("The script rule 'Stamp' was not run: the script runtime is not wired.");

		$this->call($this->service(), 'processScriptRule', [$this->dispatch(['source' => 'return request;']), []]);
	}//end testAScriptRuleWithoutItsRuntimeIsRefused()

	// ---------------------------------------------------------------------
	// Response cache key, message checks, targets
	// ---------------------------------------------------------------------

	/**
	 * The vary headers of the cache settings are part of the cached request, read from the request.
	 *
	 * @return void
	 */
	public function testTheVaryHeadersArePartOfTheCacheKey(): void {
		$settings = ['sharedAcrossConsumers' => true, 'varyHeaders' => ['Accept-Language', 'Accept']];
		$cache = $this->createMock(EndpointResponseCache::class);
		$cache->method('settings')->willReturn($settings);
		$cache->method('cachesMethod')->with($settings, 'GET')->willReturn(true);

		$request = $this->createMock(IRequest::class);
		$request->method('getMethod')->willReturn('GET');
		$request->method('getParams')->willReturn(['page' => 2]);
		$request->method('getHeader')->willReturnMap([['Accept-Language', 'nl'], ['Accept', 'application/json']]);

		$result = $this->call($this->service(['responseCache' => $cache]), 'responseCacheOf', [['cache' => []], $request, '/zaken']);

		$this->assertSame(
			['method' => 'GET', 'path' => '/zaken', 'query' => ['page' => 2], 'headers' => ['Accept-Language' => 'nl', 'Accept' => 'application/json'], 'consumer' => ''],
			$result['request']
		);
	}//end testTheVaryHeadersArePartOfTheCacheKey()

	/**
	 * In record mode a declared check without the validator logs an error and lets the message through.
	 *
	 * @return void
	 */
	public function testARecordModeCheckWithoutTheValidatorPassesAndIsLogged(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with($this->stringContains('nothing was checked'));

		$result = $this->call(
			$this->service(['logger' => $logger]),
			'validateMessage',
			[['validation' => ['mode' => 'record', 'request' => ['messageSchema' => 'ms-1']]], 'request', ['a' => 1], []]
		);

		$this->assertNull($result);
	}//end testARecordModeCheckWithoutTheValidatorPassesAndIsLogged()

	/**
	 * In record mode a failing proxied answer is kept as a finding on the call log, and the answer is served.
	 *
	 * @return void
	 */
	public function testAFailingAnswerInRecordModeIsRecordedNotRefused(): void {
		$callLog = ObjectServiceMockBuilder::objectEntity($this, ['statusCode' => 200, 'response' => ['statusCode' => 200, 'body' => '{"naam":"x"}']], 'call-1');
		$objects = $this->createMock(ORObjectService::class);
		$objects->method('find')->willReturn(ObjectServiceMockBuilder::objectEntity($this, ['location' => 'https://bron.example'], 'src-1'));
		$calls = $this->createMock(CallService::class);
		$calls->method('renderEndpointPath')->willReturn('/personen');
		$calls->expects($this->once())->method('call')->willReturn($callLog);

		$outcome = ValidationOutcome::failure('bsn is required', '/bsn');
		$finding = ['direction' => 'response', 'messageSchema' => 'ms-1'];
		$gate = $this->createMock(EndpointMessageGate::class);
		$gate->method('check')->willReturnCallback(
			static fn (array $endpointData, string $direction): ?ValidationOutcome => $direction === EndpointMessageGate::RESPONSE ? $outcome : null
		);
		$gate->method('refuses')->willReturn(false);
		$gate->method('finding')->willReturn($finding);
		$gate->expects($this->once())->method('record')->with($callLog, [$finding], 'ep-1');

		$service = $this->service(['orObjectService' => $objects, 'callService' => $calls, 'messageGate' => $gate]);
		$request = $this->createMock(IRequest::class);
		$request->method('getMethod')->willReturn('GET');
		$request->method('getParams')->willReturn([]);
		$request->method('getHeader')->willReturn('');

		$endpoint = ObjectServiceMockBuilder::objectEntity(
			$this,
			['targetType' => 'api', 'targetId' => 'src-1', 'endpoint' => '/personen', 'validation' => ['mode' => 'record', 'response' => ['messageSchema' => 'ms-1']]],
			'ep-1'
		);
		$response = $this->call($service, 'handleSourceRequest', [$endpoint, $request, '/personen']);

		$this->assertSame(200, $response->getStatus());
	}//end testAFailingAnswerInRecordModeIsRecordedNotRefused()

	/**
	 * A target of names, not numbers, is resolved by the target resolver.
	 *
	 * @return void
	 */
	public function testANamedTargetIsResolvedByTheResolver(): void {
		$resolver = $this->createMock(EndpointTargetResolver::class);
		$resolver->expects($this->once())->method('resolve')->with('meetings/motions')->willReturn([3, 4]);
		$service = $this->service(['targetResolver' => $resolver]);

		$this->assertSame([3, 4], $this->call($service, 'resolveTarget', ['meetings/motions']));
		// Numeric ids never reach the resolver.
		$this->assertSame([1, 2], $this->call($service, 'resolveTarget', ['1/2']));
	}//end testANamedTargetIsResolvedByTheResolver()

	/**
	 * A collection object that cannot be serialized fails the whole read.
	 *
	 * @return void
	 */
	public function testAnObjectThatCannotBeReadFailsTheCollection(): void {
		$broken = $this->createMock(ObjectEntity::class);
		$broken->method('jsonSerialize')->willThrowException(new RuntimeException('corrupt object'));

		$mapper = $this->createMock(ObjectServiceMapperAdapter::class);
		$mapper->method('getSchema')->willReturn(7);
		$mapper->method('findAllPaginated')->willReturn(['results' => [$broken], 'total' => 1, 'page' => 1, 'pages' => 1]);

		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willReturn(
			new class {
				/**
				 * @return array
				 */
				public function getProperties(): array {
					return [];
				}
			}
		);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('corrupt object');

		$status = 200;
		$this->call($this->service(['schemaMapper' => $schemaMapper]), 'getObjects', [$mapper, [], ['motions' => 'motions'], &$status]);
	}//end testAnObjectThatCannotBeReadFailsTheCollection()

	// ---------------------------------------------------------------------
	// Token challenges
	// ---------------------------------------------------------------------

	/**
	 * Resource metadata naming the challenge of a token-protected endpoint.
	 *
	 * @return ProtectedResourceMetadata&MockObject
	 */
	private function metadata(): ProtectedResourceMetadata {
		$metadata = $this->createMock(ProtectedResourceMetadata::class);
		$metadata->method('challenge')->with('/zaken')
			->willReturn('Bearer resource_metadata="https://nc/apps/integriq/.well-known/oauth-protected-resource/zaken"');

		return $metadata;
	}//end metadata()

	/**
	 * A token-protected endpoint called without a token is challenged with its metadata URL.
	 *
	 * @return void
	 */
	public function testAMissingTokenIsChallengedWithTheMetadataUrl(): void {
		$auth = $this->createMock(OpenRegisterCredentialBridge::class);
		$auth->expects($this->never())->method('authorizeJwt');
		$service = $this->service(['resourceMetadata' => $this->metadata(), 'authorizationService' => $auth]);

		$response = $this->call($service, 'authenticateOne', [['type' => 'jwt'], [], 'GET', '/zaken']);

		$this->assertSame(401, $response->getStatus());
		$headers = (new ReflectionProperty(Response::class, 'headers'))->getValue($response);
		$this->assertSame('Bearer resource_metadata="https://nc/apps/integriq/.well-known/oauth-protected-resource/zaken"', $headers['WWW-Authenticate']);
	}//end testAMissingTokenIsChallengedWithTheMetadataUrl()

	/**
	 * A refused token is answered 401 with the refusal and the challenge.
	 *
	 * @return void
	 */
	public function testARefusedTokenCarriesTheChallenge(): void {
		$auth = $this->createMock(OpenRegisterCredentialBridge::class);
		$auth->expects($this->once())->method('authorizeJwt')->with('Bearer a.b.c')
			->willThrowException(new AuthenticationException('Token expired', ['exp' => 1]));
		$service = $this->service(['resourceMetadata' => $this->metadata(), 'authorizationService' => $auth]);

		$response = $this->call($service, 'authenticateOne', [['type' => 'jwt'], ['authorization' => 'Bearer a.b.c'], 'GET', '/zaken']);

		$this->assertSame(401, $response->getStatus());
		$this->assertSame(['error' => 'Token expired', 'details' => ['exp' => 1]], $response->getData());
		$headers = (new ReflectionProperty(Response::class, 'headers'))->getValue($response);
		$this->assertSame('Bearer resource_metadata="https://nc/apps/integriq/.well-known/oauth-protected-resource/zaken"', $headers['WWW-Authenticate']);
	}//end testARefusedTokenCarriesTheChallenge()

	// ---------------------------------------------------------------------
	// Rule processors
	// ---------------------------------------------------------------------

	/**
	 * An error rule that includes the JSON-logic result answers it as its errors.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#scenario-error-rule-includes-the-json-logic-result
	 *
	 * @return void
	 */
	public function testAnErrorRuleCanIncludeTheLogicResult(): void {
		$rule = ObjectServiceMockBuilder::objectEntity(
			$this,
			['configuration' => ['error' => ['name' => 'invalid', 'message' => 'Bad input', 'code' => 422, 'includeJsonLogicResult' => true]]],
			'rule-err'
		);

		$response = $this->call($this->service(), 'processErrorRule', [$rule, ['logicResult' => ['bsn' => 'missing']]]);

		$this->assertSame(422, $response->getStatus());
		$this->assertSame(['error' => 'invalid', 'message' => 'Bad input', 'errors' => ['bsn' => 'missing']], $response->getData());
	}//end testAnErrorRuleCanIncludeTheLogicResult()

	/**
	 * The composite-fanout and reference-number rules hand their rule and data to their rule service.
	 *
	 * @return void
	 */
	public function testFanoutAndReferenceRulesDelegate(): void {
		$rule = ObjectServiceMockBuilder::objectEntity($this, [], 'rule-1');
		$fanout = $this->createMock(CompositeFanoutRuleInterface::class);
		$fanout->expects($this->once())->method('apply')->with($rule, ['body' => []])->willReturn(['body' => ['id' => 'p-1']]);
		$reference = $this->createMock(ReferenceNumberRuleInterface::class);
		$reference->expects($this->once())->method('apply')->with($rule, ['body' => []])->willReturn(['body' => ['ref' => 'R-1']]);
		$service = $this->service(['compositeFanoutRule' => $fanout, 'referenceNumberRule' => $reference]);

		$this->assertSame(['body' => ['id' => 'p-1']], $this->call($service, 'processCompositeFanoutRule', [$rule, ['body' => []]]));
		$this->assertSame(['body' => ['ref' => 'R-1']], $this->call($service, 'processReferenceNumberRule', [$rule, ['body' => []]]));
	}//end testFanoutAndReferenceRulesDelegate()
}//end class
